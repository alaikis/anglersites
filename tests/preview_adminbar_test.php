<?php
/**
 * 前台内嵌「分身分层条件测试面板」测试：php tests/preview_adminbar_test.php
 *
 * 覆盖：
 *   1) diagnose() 覆盖完整链路：Gate 决策 + Souls + entry/block/tag/field 变体（命中/生效/逐条件）
 *   2) adminbar() 仅预览态渲染：顶部工具条 + 默认收起诊断抽屉 + 上下文摘要（转义）
 *   3) 注入位置：PublicSite 预览态同时注入 adminbar（顶）与 banner（底）
 *   4) 条件切换：预设/自定义走带签名无状态 GET（urlFor）
 *   5) post 页编辑直达：/post/{slug} 命中条目给编辑链接
 *   6) 安全红线：不出现 is_bot / risk_score / 审核字段；输出经 Str::h 转义
 *
 * 沿用临时库副本，不碰开发库。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Souls', 'Variants', 'Auth', 'Access', 'Preview', 'Render', 'Blocks'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');

// 用临时库副本跑，不碰开发库
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$dbCopy = $tmpDir . '/preview_adminbar_test.sqlite';
$src = $root . '/data/app.sqlite';
if (!is_file($src)) {
    fwrite(STDERR, "缺少开发库 {$src}，先跑迁移\n");
    exit(1);
}
copy($src, $dbCopy);
Db::init($dbCopy);

$pass = 0;
$fail = 0;
$failures = [];

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        fwrite(STDOUT, "PASS  {$name}\n");
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? ' —— ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

/* ---------------- 夹具 ---------------- */

$ownerId = 'user_test_owner';
$site = Sites::create($ownerId, 'preview-adminbar-test-site');
$siteId = (string) $site['id'];
// 开启预览
Preview::setEnabled($siteId, true);

// Sites::create 已播种默认集合 posts/pages，直接取用，避免重复创建
$coll = Collections::get($siteId, 'posts');
$entry = Entries::create($siteId, $coll, ['title' => '<b>Hello</b> World', 'slug' => 'hello-world'], 'published');
$entryId = (string) $entry['id'];
$entrySlug = (string) $entry['slug'];

// 一个无条件生效的块变体（无条件 → conditional=false，effective=true）
Variants::create($siteId, [
    'name' => '无条件块', 'target' => 'block', 'target_ref' => 'hero',
    'status' => 'active', 'payload_json' => '{"html":"A"}',
]);
// 一个条件不命中的标签变体（country=ZZ，模拟上下文无此国 → matched=false）
Variants::create($siteId, [
    'name' => ' unreachable 标签', 'target' => 'tag', 'target_ref' => 'promo',
    'status' => 'active',
    'conditions_json' => json_encode(['all' => [['field' => 'country', 'op' => 'in', 'value' => ['ZZ']]]]),
    'payload_json' => '{"text":"promo"}',
]);
// 一个字段变体（无条件）
Variants::create($siteId, [
    'name' => '字段变体', 'target' => 'field', 'target_ref' => 'title',
    'status' => 'active', 'payload_json' => '{"value":"V"}',
]);
// 一个条目变体（挂在 entry 上）
Variants::create($siteId, [
    'name' => '条目变体', 'target' => 'entry', 'entry_id' => $entryId,
    'status' => 'active', 'payload_json' => '{"title":"EV"}',
]);
// 一个分身（无条件）
Souls::create($siteId, ['name' => '默认分身', 'status' => 'active']);

/** 激活预览态：写入签名 query 后 attach */
function activatePreview(array $site, array $overrides = []): void
{
    $sig = Preview::encode($overrides);
    $_GET['__pv'] = $sig['pv'];
    $_GET['__sig'] = $sig['sig'];
    Preview::attach($site);
}

/* ---------------- Task 1：diagnose 覆盖完整链路 ---------------- */

fwrite(STDOUT, "\n—— Task 1: diagnose 完整链路 ——\n");
activatePreview($site, []);
$ctx = Context::collect(['timezone' => '']);
$diag = Preview::diagnose($site, $ctx, '/');

ok('diagnose 含 gate 决策键', isset($diag['gate']['decision']), 'gate=' . json_encode($diag['gate'] ?? null));
ok('gate.decision 为合法值', in_array(($diag['gate']['decision'] ?? ''), ['allow', 'block', 'age_gate', 'notice'], true), 'decision=' . ($diag['gate']['decision'] ?? ''));
ok('diagnose 含 souls 分组且非空', !empty($diag['souls']), 'souls=' . count($diag['souls'] ?? []));
ok('souls 项含 conditional/matched/effective/detail', isset($diag['souls'][0]['conditional'], $diag['souls'][0]['matched'], $diag['souls'][0]['effective'], $diag['souls'][0]['detail']));
ok('无条件分身 effective=true', ($diag['souls'][0]['effective'] ?? false) === true);
ok('diagnose 含 block 分组', !empty($diag['block']), 'block=' . count($diag['block'] ?? []));
ok('无条件块变体 matched=true effective=true', ($diag['block'][0]['matched'] ?? false) === true && ($diag['block'][0]['effective'] ?? false) === true);
ok('diagnose 含 tag 分组', !empty($diag['tag']));
ok('不命中标签变体 matched=false effective=false', ($diag['tag'][0]['matched'] ?? true) === false && ($diag['tag'][0]['effective'] ?? true) === false);
ok('未命中项 detail 非空（逐条件原因）', !empty($diag['tag'][0]['detail']));
ok('diagnose 含 field 分组', !empty($diag['field']));
ok('diagnose 含 entry 分组', !empty($diag['entry']));
ok('diagnose.ctx 为访客可见维度（含 device/country/bucket）', isset($diag['ctx']['device'], $diag['ctx']['country'], $diag['ctx']['bucket']));
ok('diagnose.ctx 不含 is_bot', !array_key_exists('is_bot', $diag['ctx'] ?? []));

/* ---------------- Task 2：adminbar 渲染（工具条 + 默认收起抽屉） ---------------- */

fwrite(STDOUT, "\n—— Task 2: adminbar 渲染 ——\n");
activatePreview($site, ['device' => 'mobile', 'country' => 'CN']);
$bar = Preview::adminbar($site, '/');
ok('adminbar 非空（预览态）', $bar !== '');
ok('adminbar 含“预览模式”标识', str_contains($bar, '预览模式'));
ok('adminbar 含模拟上下文摘要（设备 mobile）', str_contains($bar, 'mobile'));
ok('adminbar 含地区摘要 CN', str_contains($bar, 'CN'));
ok('adminbar 含诊断抽屉（Gate 分层）', str_contains($bar, '分身') || str_contains($bar, 'Gate') || str_contains($bar, '诊断'));
ok('adminbar 诊断抽屉默认收起（hidden）', str_contains($bar, 'hidden'));
ok('adminbar 顶部固定定位', str_contains($bar, 'position:fixed') || str_contains($bar, 'position: fixed'));

// 非预览态：新进程语义下用未激活实例验证（此处用反射重置 $active 后再取）
$reset = Closure::bind(function () { self::$active = false; self::$overrides = []; }, null, Preview::class);
$reset();
ok('非预览态 adminbar 返回空串', Preview::adminbar($site, '/') === '');

/* ---------------- Task 3：注入位置（adminbar 顶 + banner 底） ---------------- */

fwrite(STDOUT, "\n—— Task 3: 注入位置 ——\n");
$html = '<!doctype html><html><head><title>t</title></head><body><p>content</p></body></html>';
activatePreview($site, ['device' => 'mobile']);
$injected = Preview::injectAll($html, $site, '/');
ok('injectAll 注入 adminbar（id=ac-adminbar）', str_contains($injected, 'id="ac-adminbar"'));
ok('injectAll 注入 banner（id=ac-preview-bar）', str_contains($injected, 'id="ac-preview-bar"'));
$adminbarPos = strpos($injected, 'id="ac-adminbar"');
$bodyPos = strpos($injected, '<body>');
ok('adminbar 注入在 <body> 之后', $adminbarPos !== false && $bodyPos !== false && $adminbarPos > $bodyPos);
// 非预览态不注入
$reset = Closure::bind(function () { self::$active = false; self::$overrides = []; }, null, Preview::class);
$reset();
$plain = Preview::injectAll($html, $site, '/');
ok('非预览态 injectAll 不注入 adminbar', !str_contains($plain, 'id="ac-adminbar"'));
ok('非预览态 injectAll 不注入 banner', !str_contains($plain, 'id="ac-preview-bar"'));

/* ---------------- Task 4：条件切换（预设/自定义，无状态 GET） ---------------- */

fwrite(STDOUT, "\n—— Task 4: 条件切换 ——\n");
$siteSlug = (string) $site['slug'];
activatePreview($site, []);
$bar4 = Preview::adminbar($site, '/post/hello-world');
ok('adminbar 含预设下拉', str_contains($bar4, 'ac-adminbar-preset'));
ok('预设 href 指向带签名预览 URL（__pv/__sig）', str_contains($bar4, '__pv=') && str_contains($bar4, '__sig='));
ok('预设 href 走 /preview/{slug} 通道', str_contains($bar4, '/preview/' . rawurlencode($siteSlug)));
ok('预设 href 保留当前 path（/post/hello-world）', str_contains($bar4, '/post/hello-world'));
ok('adminbar 含自定义条件入口（后台 preview 面板）', str_contains($bar4, '/admin/s/' . rawurlencode($siteSlug) . '/preview'));
ok('自定义条件入口带 path 参数', str_contains($bar4, 'path=%2Fpost%2Fhello-world') || str_contains($bar4, 'path='));

/* ---------------- Task 5：post 页编辑直达 ---------------- */

fwrite(STDOUT, "\n—— Task 5: post 编辑直达 ——\n");
activatePreview($site, []);
$barPost = Preview::adminbar($site, '/post/hello-world');
ok('post 页 adminbar 含“编辑此条目”', str_contains($barPost, '编辑此条目'));
ok('编辑链接指向该条目后台编辑页', str_contains($barPost, '/admin/s/' . rawurlencode($siteSlug) . '/entries/' . rawurlencode($entryId)));
$barHome = Preview::adminbar($site, '/');
ok('首页 adminbar 不含编辑链接', !str_contains($barHome, '编辑此条目'));
$bar404 = Preview::adminbar($site, '/post/no-such-entry');
ok('post 页条目不存在时不含编辑链接', !str_contains($bar404, '编辑此条目'));

/* ---------------- Task 6：安全红线 ---------------- */

fwrite(STDOUT, "\n—— Task 6: 安全红线 ——\n");
activatePreview($site, ['utm_source' => '"><script>alert(1)</script>', 'device' => 'mobile']);
$barSec = Preview::adminbar($site, '/');
$diagSec = Preview::diagnose($site, Context::collect(['timezone' => '']), '/');
ok('adminbar 不含 is_bot 字段', !str_contains($barSec, 'is_bot'));
ok('adminbar 不含 risk_score 字段', !str_contains($barSec, 'risk_score'));
ok('diagnose 不含 is_bot 字段', !str_contains(json_encode($diagSec, JSON_UNESCAPED_UNICODE), 'is_bot'));
ok('diagnose 不含 risk_score 字段', !str_contains(json_encode($diagSec, JSON_UNESCAPED_UNICODE), 'risk_score'));
ok('恶意 utm_source 被转义（无裸 <script>）', !str_contains($barSec, '<script>'));
ok('转义后的文本仍可见（&lt;script&gt;）', str_contains($barSec, '&lt;script&gt;'));
ok('adminbar 无审核规避入口文案', !str_contains($barSec, '绕过') && !str_contains($barSec, '规避'));

/* ---------------- 汇总 ---------------- */

fwrite(STDOUT, "\n========================\n");
fwrite(STDOUT, "PASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  ✗ {$f}\n");
    }
    exit(1);
}
exit(0);
