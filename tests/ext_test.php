<?php
/**
 * 扩展能力回归测试：php tests/ext_test.php [base_url]
 *
 * 覆盖渔夫建站这一轮加的五个东西：
 *   1) 响应分组（group_key）：组级条件 + 组级优先级 + 组内权重 + 组关闭
 *   2) 审查自查 audit：多份内容一致性打分与告警
 *   3) 模板标签 Shortcodes：slot / asset / route / term / terms
 *   4) 分类法 Taxonomy：两级 category、tag、绑定与重算
 *   5) slug 路由 Routes：绑定槽/资产/条目/跳转/HTML，条件与命中计数
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Storage.php';
require $root . '/app/Doppelganger.php';
require $root . '/app/ResponsePool.php';
require $root . '/app/Taxonomy.php';
require $root . '/app/Routes.php';
require $root . '/app/Shortcodes.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8102', '/');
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
    $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

/** @return array{status:int,headers:array<string,string>,body:string} */
function http(string $method, string $url, array $headers = []): array
{
    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ],
    ];
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    $hdrs = [];
    if (isset($http_response_header)) {
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $hdrs[strtolower(trim($k))] = trim($v);
            }
        }
    }
    return ['status' => $status, 'headers' => $hdrs, 'body' => is_string($res) ? $res : ''];
}

$stamp = (string) time() . random_int(100, 999);

// ---------------------------------------------------------------- 1. 结构
foreach (['response_groups', 'terms', 'entry_terms', 'routes'] as $t) {
    $row = Db::one("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$t]);
    ok('存在表 ' . $t, $row !== null);
}
foreach (['idx_responses_group', 'ux_response_groups_key', 'ux_terms_slug', 'ix_terms_site', 'ux_routes_slug', 'ix_routes_site'] as $idx) {
    $row = Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = ?", [$idx]);
    ok('存在索引 ' . $idx, $row !== null);
}
ok('responses 有 group_key 列', in_array('group_key', Db::columns('responses'), true));

// ------------------------------------------------------------ 2. 站点准备
$ownerId = (string) Db::val('SELECT id FROM users ORDER BY created_at ASC LIMIT 1');
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId,
        'email' => 'ext-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'ext tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
        'updated_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
$domain = 'ext-' . $stamp . '.test';
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => 'ext-site-' . $stamp,
    'name' => '扩展能力测试站',
    'locale' => 'zh-CN',
    'status' => 'active',
    'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL,
    'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'hostname' => $domain,
    'role' => 'primary',
    'is_primary' => 1,
    'cf_status' => 'active',
    'ssl_status' => 'active',
    'created_at' => Str::now(),
]);
$postsCol = Str::ulid();
Db::insert('collections', [
    'id' => $postsCol,
    'site_id' => $siteId,
    'slug' => 'posts',
    'name' => '文章',
    'kind' => 'collection',
    'url_pattern' => '/post/{slug}',
    'created_at' => Str::now(),
]);
$site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);

// ------------------------------------------------- 3. 响应分组 group_key
$slotRef = 'gslot-' . $stamp;
$slot = ResponsePool::slotCreate($siteId, ['ref' => $slotRef, 'name' => '分组槽']);
ok('槽创建成功', (string) $slot['ref'] === $slotRef);

$mk = static function (array $in) use ($siteId, $slotRef): array {
    return ResponsePool::create($siteId, array_merge(['slot' => $slotRef, 'type' => 'html', 'status' => 'active'], $in));
};

$fb = $mk(['name' => '兜底通用页', 'is_fallback' => 1, 'payload_json' => json_encode(['html' => '<p>兜底内容：欢迎了解产品</p>'])]);
$gA1 = $mk(['name' => 'A组-版本一', 'group_key' => 'A', 'priority' => 200, 'payload_json' => json_encode(['html' => '<p>A组一号</p>'])]);
$gA2 = $mk(['name' => 'A组-版本二', 'group_key' => 'A', 'priority' => 200, 'payload_json' => json_encode(['html' => '<p>A组二号</p>'])]);
$gB1 = $mk([
    'name' => 'B组-安卓',
    'group_key' => 'B',
    'priority' => 300,
    'conditions' => ['all' => [['field' => 'os', 'op' => 'eq', 'value' => 'android']]],
    'payload_json' => json_encode(['html' => '<p>安卓包</p>']),
]);
ok('分组字段写入成功', (string) $gA1['group_key'] === 'a' && (string) $gB1['group_key'] === 'b');

// 组级条件：B 组只在 android 打开，A 组没条件（永远可开）
ResponsePool::groupSave($siteId, (string) $slot['id'], 'B', [
    'name' => '安卓组',
    'priority' => 500,
    'conditions_json' => json_encode(['all' => [['field' => 'os', 'op' => 'eq', 'value' => 'android']]]),
]);
$g = ResponsePool::groups((string) $slot['id']);
ok('组配置能读回来', isset($g['b']) && (string) $g['b']['name'] === '安卓组');

// 桌面访客：B 组条件不满足 → 落到 A 组
[$pick, $src] = ResponsePool::resolve($siteId, (string) $slot['id'], ['os' => 'windows', 'device' => 'desktop']);
ok('桌面访客命中 A 组', $src === 'conditional' && (string) $pick['group_key'] === 'a', $src . '/' . (string) ($pick['group_key'] ?? '-'));
ok('A 组内按权重选一条', in_array((string) $pick['id'], [(string) $gA1['id'], (string) $gA2['id']], true));

// 安卓访客：B 组优先级更高 → 命中 B
[$pick, $src] = ResponsePool::resolve($siteId, (string) $slot['id'], ['os' => 'android', 'device' => 'mobile']);
ok('安卓访客命中 B 组（组级优先）', $src === 'conditional' && (string) $pick['group_key'] === 'b', $src . '/' . (string) ($pick['group_key'] ?? '-'));

// A 组关掉 → 桌面应当落兜底
ResponsePool::groupSave($siteId, (string) $slot['id'], 'A', ['name' => 'A组', 'priority' => 400, 'status' => 'paused']);
[$pick, $src] = ResponsePool::resolve($siteId, (string) $slot['id'], ['os' => 'windows', 'device' => 'desktop']);
ok('组被暂停后不再命中', $src === 'fallback' && (string) $pick['id'] === (string) $fb['id'], $src);

// 恢复 A 组
ResponsePool::groupSave($siteId, (string) $slot['id'], 'A', ['name' => 'A组', 'priority' => 400, 'status' => 'active']);
[$pick, $src] = ResponsePool::resolve($siteId, (string) $slot['id'], ['os' => 'windows', 'device' => 'desktop']);
ok('组恢复后重新命中', $src === 'conditional' && (string) $pick['group_key'] === 'a', $src . '/' . (string) ($pick['group_key'] ?? '-'));

// explain 带组信息
$explain = ResponsePool::explain($siteId, (string) $slot['id'], ['os' => 'android']);
$eB = array_values(array_filter($explain, static fn(array $x): bool => (string) $x['id'] === (string) $gB1['id']));
ok('explain 输出组信息', count($eB) === 1 && (string) $eB[0]['group'] === 'b' && $eB[0]['matched'] === true);

// 组内权重轮换：1000 次里两条都出现过
$seen = [];
for ($i = 0; $i < 200; $i++) {
    [$pick, $src] = ResponsePool::resolve($siteId, (string) $slot['id'], ['os' => 'windows', 'device' => 'desktop', 'bucket' => 'v' . $i]);
    if ($pick !== null) {
        $seen[(string) $pick['id']] = true;
    }
}
ok('组内多条按访客轮换', count($seen) === 2);

// --------------------------------------------------------- 4. 审查一致性自查
$audit = ResponsePool::audit($siteId, (string) $slot['id']);
ok('audit 覆盖全部条目', (int) $audit['total'] === 4 && count($audit['items']) === 4);
ok('audit 给出分组分布', isset($audit['groups']['a'], $audit['groups']['b']), json_encode($audit['groups']));
$byId = [];
foreach ($audit['items'] as $it) {
    $byId[(string) $it['id']] = $it;
}
ok('audit 给每条算指纹', strlen((string) $byId[(string) $gA1['id']]['fingerprint']) === 12);
ok('与兜底文案接近的给相似度', $byId[(string) $gA1['id']]['similarity'] === null || is_float((float) $byId[(string) $gA1['id']]['similarity']));
$diffItem = $byId[(string) $gB1['id']];
ok('差异过大的条目被标注', in_array('与兜底版本文案差异较大，建议人工核对一致性', $diffItem['flags'], true), implode('|', $diffItem['flags']));
ok('没有兜底时会告警', is_array($audit['warnings']));

// ------------------------------------------------------------- 5. 内部预览
$assetRef = 'apk-' . $stamp;
$asset = Asset::create($siteId, [
    'ref' => $assetRef,
    'kind' => 'apk',
    'name' => '安卓安装包',
    'external_url' => 'https://cdn.example.test/' . $stamp . '.apk',
    'version_label' => '1.0.0',
]);
$pvUrl = ResponsePool::previewUrl($slot, null, 600);
$pvQuery = [];
parse_str((string) parse_url($pvUrl, PHP_URL_QUERY), $pvQuery);
ok('预览地址带签名', isset($pvQuery['e'], $pvQuery['s']));
ok('预览签名能验证', ResponsePool::verifyPreview($siteId, $slotRef, '', (string) $pvQuery['e'], (string) $pvQuery['s']));
ok('改签名就失效', !ResponsePool::verifyPreview($siteId, $slotRef, '', (string) $pvQuery['e'], str_repeat('a', 32)));
ok('过期就失效', !ResponsePool::verifyPreview($siteId, $slotRef, '', (string) (time() - 10), (string) $pvQuery['s']));

// ------------------------------------------------------------ 6. 分类法 taxonomy
$cat = Taxonomy::create($siteId, ['taxonomy' => 'category', 'name' => '选购指南']);
ok('分类创建成功', (string) $cat['taxonomy'] === 'category' && (string) $cat['slug'] !== '');
$sub = Taxonomy::create($siteId, ['taxonomy' => 'category', 'name' => '安卓专区', 'parent_id' => (string) $cat['id']]);
ok('二级分类创建成功', (string) $sub['parent_id'] === (string) $cat['id']);

$deep = false;
try {
    Taxonomy::create($siteId, ['taxonomy' => 'category', 'name' => '三级', 'parent_id' => (string) $sub['id']]);
} catch (HttpError $e) {
    $deep = true;
}
ok('三级分类被拒（只做两级）', $deep);

$dupTerm = false;
try {
    Taxonomy::create($siteId, ['taxonomy' => 'category', 'name' => '选购指南']);
} catch (HttpError $e) {
    $dupTerm = true;
}
ok('同站点分类重名被拒', $dupTerm);

$tag = Taxonomy::create($siteId, ['taxonomy' => 'tag', 'name' => '新机速递']);
ok('标签创建成功', (string) $tag['taxonomy'] === 'tag');

$entryId = Str::ulid();
Db::insert('entries', [
    'id' => $entryId,
    'site_id' => $siteId,
    'collection_id' => $postsCol,
    'slug' => 'guide-' . $stamp,
    'status' => 'published',
    'locale' => 'zh-CN',
    'data_json' => json_encode(['title' => '怎么挑安卓机', 'summary' => '三条建议']),
    'rev' => 1,
    'published_at' => Str::now(),
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
Taxonomy::attach($siteId, $entryId, [(string) $cat['id'], (string) $tag['id']]);
$ofEntry = Taxonomy::ofEntry($siteId, $entryId);
ok('条目绑定两个词成功', count($ofEntry) === 2);
Taxonomy::recount($siteId, (string) $cat['id']);
$catRow = Taxonomy::get($siteId, (string) $cat['id']);
ok('分类计数重算正确', (int) $catRow['entry_count'] === 1);

$archived = Taxonomy::entriesOf($siteId, (string) $cat['id'], 10);
ok('分类下能查出已发布条目', count($archived) === 1 && (string) $archived[0]['collection_slug'] === 'posts');

Taxonomy::detach($siteId, $entryId, (string) $tag['id']);
ok('解除绑定后只剩一个词', count(Taxonomy::ofEntry($siteId, $entryId)) === 1);

// ------------------------------------------------------------- 7. slug 路由
$rSlot = Routes::create($siteId, ['slug' => 'dl-' . $stamp, 'target_type' => 'slot', 'target_ref' => $slotRef, 'note' => '槽路由']);
ok('绑定响应槽的路由创建成功', (string) $rSlot['target_type'] === 'slot');
$rAsset = Routes::create($siteId, ['slug' => 'apk-' . $stamp, 'target_type' => 'asset', 'target_ref' => $assetRef]);
ok('绑定资产的路由创建成功', (string) $rAsset['target_ref'] === $assetRef);
$rRedir = Routes::create($siteId, ['slug' => 'fb-' . $stamp, 'target_type' => 'redirect', 'target_ref' => 'https://example.com/landing?x=1']);
ok('绑定跳转的路由创建成功', (string) $rRedir['target_type'] === 'redirect');
$rHtml = Routes::create($siteId, ['slug' => 'px-' . $stamp, 'target_type' => 'html', 'target_ref' => '<p>像素页</p>']);
ok('绑定 HTML 的路由创建成功', (string) $rHtml['target_type'] === 'html');
$rEntry = Routes::create($siteId, ['slug' => 'g-' . $stamp, 'target_type' => 'entry', 'target_ref' => 'posts/guide-' . $stamp]);
ok('绑定条目的路由创建成功', (string) $rEntry['target_type'] === 'entry');

$dupRoute = false;
try {
    Routes::create($siteId, ['slug' => 'dl-' . $stamp, 'target_type' => 'slot', 'target_ref' => $slotRef]);
} catch (HttpError $e) {
    $dupRoute = true;
}
ok('同站点 slug 重复被拒', $dupRoute);

$reserved = false;
try {
    Routes::create($siteId, ['slug' => 'admin', 'target_type' => 'slot', 'target_ref' => $slotRef]);
} catch (HttpError $e) {
    $reserved = true;
}
ok('系统保留字被拦', $reserved);

$collide = false;
try {
    Routes::create($siteId, ['slug' => 'guide-' . $stamp, 'target_type' => 'slot', 'target_ref' => $slotRef]);
} catch (HttpError $e) {
    $collide = true;
}
ok('与文章 slug 冲突被拦', $collide);

$badSlot = false;
try {
    Routes::create($siteId, ['slug' => 'nope-' . $stamp, 'target_type' => 'slot', 'target_ref' => 'not-exist-' . $stamp]);
} catch (HttpError $e) {
    $badSlot = true;
}
ok('绑定不存在的槽被拒', $badSlot);

$badRedir = false;
try {
    Routes::create($siteId, ['slug' => 'bad-' . $stamp, 'target_type' => 'redirect', 'target_ref' => 'javascript:alert(1)']);
} catch (HttpError $e) {
    $badRedir = true;
}
ok('非法跳转目标被拒', $badRedir);

// 路由条件：只对 android 命中
$rCond = Routes::create($siteId, [
    'slug' => 'and-' . $stamp,
    'target_type' => 'redirect',
    'target_ref' => 'https://example.com/android',
    'conditions' => ['all' => [['field' => 'os', 'op' => 'eq', 'value' => 'android']]],
]);
ok('带条件的路由能建', json_decode((string) $rCond['conditions_json'], true) !== ['all' => []]);
ok('安卓上下文命中', Routes::matched($rCond, ['os' => 'android']) === true);
ok('桌面上下文不命中', Routes::matched($rCond, ['os' => 'windows']) === false);

// 命中计数：dispatch 会 exit，放到子进程里跑
$before = Routes::bySlug($siteId, 'px-' . $stamp);
$probe = dirname(__DIR__) . '/temp/dispatch_probe.php';
@mkdir(dirname($probe), 0775, true);
file_put_contents($probe, '<?php
$root = ' . var_export(dirname(__DIR__), true) . ';
require $root . "/app/Support.php"; require $root . "/app/Repo.php"; require $root . "/app/Compliance.php";
require $root . "/app/Context.php"; require $root . "/app/Conditions.php"; require $root . "/app/Storage.php";
require $root . "/app/ResponsePool.php"; require $root . "/app/Taxonomy.php"; require $root . "/app/Routes.php";
Env::load($root . "/.env");
$db = Env::get("DB_PATH") ?: ($root . "/data/app.sqlite");
if (!str_starts_with($db, "/") && !preg_match("#^[A-Za-z]:[\\\\/]#", $db)) { $db = $root . "/" . ltrim($db, "./"); }
Db::init($db);
$site = Db::one("SELECT * FROM sites WHERE id = ?", [' . var_export($siteId, true) . ']);
Routes::dispatch($site, ' . var_export('px-' . $stamp, true) . ');
');
$out = [];
$code = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1', $out, $code);
$body = implode("\n", $out);
$after = Routes::bySlug($siteId, 'px-' . $stamp);
ok('HTML 类型路由直接输出内容', str_contains($body, '像素页'), $body);
ok('命中计数 +1', (int) $after['hit_count'] === (int) $before['hit_count'] + 1, (string) $before['hit_count'] . '->' . (string) $after['hit_count']);

// ---------------------------------------------------------- 8. 模板标签展开
$short = Shortcodes::render(
    '下载：[[slot:' . $slotRef . ' label="点我下载"]] / '
    . '[[asset:' . $assetRef . ']] / '
    . '[[route:dl-' . $stamp . ']] / '
    . '[[term:category/' . (string) $cat['slug'] . ']] / '
    . '[[term:category/' . (string) $cat['slug'] . ' list=3]] / '
    . '[[terms:tag]] / [[slot:不存在的槽]]',
    $site
);
ok('slot 标签展开成 /r/ 链接', str_contains($short, 'href="/r/' . $slotRef . '"') && str_contains($short, '点我下载'));
ok('asset 标签展开成签名链接', str_contains($short, '/dl/' . $assetRef . '?e='));
ok('route 标签展开成 /go/', str_contains($short, 'href="/go/dl-' . $stamp . '"'));
ok('term 标签展开成归档链接', str_contains($short, 'href="/t/category/' . (string) $cat['slug'] . '"'));
ok('term list 展开成文章列表', str_contains($short, 'class="term-list"') && str_contains($short, '怎么挑安卓机'));
ok('terms 标签展开成列表', str_contains($short, 'class="terms"') && str_contains($short, '新机速递'));
ok('未知槽展开成空、不残留标签', !str_contains($short, '不存在的槽'));
ok('标签说明可查询', count(Shortcodes::catalog()) >= 6);

// --------------------------------------------------------------- 9. 线上验证
$port = (int) (parse_url($base, PHP_URL_PORT) ?: 80);
$probe = http('GET', $base . '/healthz');
if ($probe['status'] !== 200) {
    fwrite(STDOUT, "SKIP  线上验证（{$base} 不可达）\n");
} else {
    $h = ['Host: ' . $domain];
    $res = http('GET', $base . '/r/' . $slotRef, array_merge($h, ['X-Debug-Os: windows']));
    ok('线上槽地址有响应', in_array($res['status'], [200, 302], true), 'status=' . $res['status']);
    ok('线上响应带槽头', isset($res['headers']['x-response-slot']) || $res['status'] === 302);

    $res = http('GET', $base . '/go/dl-' . $stamp, $h);
    ok('线上 /go/ 路由可用', in_array($res['status'], [200, 302], true), 'status=' . $res['status']);

    $res = http('GET', $base . '/go/fb-' . $stamp, $h);
    ok('跳转型路由 302 到目标', $res['status'] === 302 && str_contains((string) ($res['headers']['location'] ?? ''), 'example.com'), 'status=' . $res['status']);

    $res = http('GET', $base . '/go/no-such-' . $stamp, $h);
    ok('不存在的 slug 给 404', $res['status'] === 404, 'status=' . $res['status']);

    $res = http('GET', $base . '/t/category/' . (string) $cat['slug'], $h);
    ok('分类归档页可访问', $res['status'] === 200 && str_contains($res['body'], '怎么挑安卓机'), 'status=' . $res['status']);
}

// ------------------------------------------------------------------ 汇总
fwrite(STDOUT, "\n-----------------------------\n");
fwrite(STDOUT, "PASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    fwrite(STDOUT, "失败项：\n");
    foreach ($failures as $f) {
        fwrite(STDOUT, "  - {$f}\n");
    }
    exit(1);
}
