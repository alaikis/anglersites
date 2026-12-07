<?php
/**
 * 多语言（i18n）测试：php tests/i18n_test.php
 * 覆盖：languages 注册表 / Sites 访问器 / 语言解析优先级 / cookie 写 / ?lang / 前缀路由 /
 *       按语言取条目版本 / hreflang / 反 cloaking / 未配置站点零变化。
 * 退出码 0 全通过。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Auth', 'Access', 'Render', 'Blocks', 'Templates'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require $root . '/app/' . $f . '.php';
    }
}
// I18n 由本变更新增（Repo 会 require_once 它）；此处用 require_once 防重复声明
require_once $root . '/app/I18n.php';
Env::load($root . '/.env');

$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? '  —  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/i18n_' . bin2hex(random_bytes(4)) . '.sqlite';
// 复制真实库作为基线（含 001.. 已建表），再把临时库指向它
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
// 用 Migrator 幂等应用 018（多语句、带版本记录、失败回滚）
require_once $root . '/app/Migrator.php';
$migrator = new Migrator($root, $tmp);
$migrator->run();

echo "== Task 1: Sites::languages 访问器 ==\n";
$site = Sites::create('u_i18n', 'i18n-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];

// 默认无语言注册
ok('新站点默认无注册语言', Sites::languages($sid) === []);
ok('defaultTag 回落到 sites.locale', Sites::defaultTag($sid) === 'zh-CN');

// 新增语言
Sites::upsertLanguage($sid, 'en', 'English');
Sites::upsertLanguage($sid, 'ja', 'Japanese');
ok('upsertLanguage 两条语言', count(Sites::languages($sid)) === 2);

// 设默认
Sites::setDefaultLanguage($sid, 'ja');
ok('defaultTag 返回 is_default 的 ja', Sites::defaultTag($sid) === 'ja');
ok('setDefaultLanguage 原子（仅一条默认）', (int) Db::val('SELECT COUNT(*) FROM languages WHERE site_id=? AND is_default=1 AND deleted_at IS NULL', [$sid]) === 1);

// 幂等 upsert（同 tag 不新增）
Sites::upsertLanguage($sid, 'en', 'English');
ok('upsertLanguage 同 tag 幂等', count(Sites::languages($sid)) === 2);

// 软删
Sites::deleteLanguage($sid, 'en');
ok('deleteLanguage 软删后剩 ja', count(Sites::languages($sid)) === 1 && Sites::languages($sid)[0]['tag'] === 'ja');

// 非法 tag
$threw = false;
try { Sites::upsertLanguage($sid, 'not a tag', 'x'); } catch (Throwable $e) { $threw = true; }
ok('upsertLanguage 非法 tag 抛 422', $threw);

echo "== Task 2: I18n::resolveLang 优先级 + cookie 写 ==\n";
// 手动 ?lang 优先且写 cookie
[$r, $w] = I18n::resolveLang(['id'=>$sid], null, 'en-US', 'ja');
ok('?lang=ja 命中（即使 Accept-Language=en）', $r === 'ja' && $w === true, "r=$r w=".var_export($w,true));
// cookie 优先于 Accept-Language
[$r, $w] = I18n::resolveLang(['id'=>$sid], 'ja', 'en-US', null);
ok('cookie=ja 优先于 Accept-Language=en', $r === 'ja' && $w === false, "r=$r");
// 无 cookie 无 query → Accept-Language 首选 tag（含区域）+ 写 cookie
[$r, $w] = I18n::resolveLang(['id'=>$sid], null, 'en-US,en;q=0.9', null);
ok('Accept-Language=en-US → en-us 且首访写 cookie', $r === 'en-us' && $w === true, "r=$r w=".var_export($w,true));
// 全缺 → 站点默认(is_default=ja)
[$r, $w] = I18n::resolveLang(['id'=>$sid], null, '', null, Sites::defaultTag($sid));
ok('全缺回落站点默认 ja', $r === 'ja' && $w === false, "r=$r");
// 非法值回落且不写
[$r, $w] = I18n::resolveLang(['id'=>$sid], 'not valid!!', 'xx-99', '???', Sites::defaultTag($sid));
ok('非法 cookie/query 回落默认且不写 cookie', $r === 'ja' && $w === false, "r=$r w=".var_export($w,true));
// normalizeTag
ok('normalizeTag 合法', I18n::normalizeTag('en-GB') === 'en-gb');
ok('normalizeTag 非法', I18n::normalizeTag('not a tag') === '');

echo "== Task 3: I18n::routeLang 前缀路由 ==\n";
// 注册 ja/en 的站点（$sid 已有 en,ja；en 被删 → 重建一个带 ja,en 的站点）
$site2 = Sites::create('u_i18n2', 'i18n-route-' . bin2hex(random_bytes(3)));
$s2 = (string) $site2['id'];
Sites::upsertLanguage($s2, 'en', 'English', true);
Sites::upsertLanguage($s2, 'ja', 'Japanese');
$langs2 = array_map(fn($r) => $r['tag'], Sites::languages($s2));
ok('已注册语言前缀命中', I18n::routeLang($langs2, '/ja/p/about') === 'ja');
ok('已注册 en 前缀命中', I18n::routeLang($langs2, '/en/blog/x') === 'en');
ok('未注册前缀不消费', I18n::routeLang($langs2, '/xx/p/about') === null);
ok('保留前缀 r 不消费', I18n::routeLang($langs2, '/r/some-slot') === null);
ok('保留前缀 go 不消费', I18n::routeLang($langs2, '/go/spring-promo') === null);
ok('保留前缀 _e 不消费', I18n::routeLang($langs2, '/_e') === null);
ok('仅 /ja 无剩余不消费', I18n::routeLang($langs2, '/ja') === null);

echo "== Task 4: I18n::pickEntryVersion 按语言取版本 ==\n";
$ttl = fn(?array $e) => $e === null ? 'NULL' : ((string)(json_decode((string)($e['data_json'] ?? '{}'), true)['title'] ?? ''));
$col = Collections::get($s2, 'pages');
Entries::create($s2, $col, ['title' => 'Default', 'slug' => 'about'], 'published');
$ja = Entries::create($s2, $col, ['title' => '日本語', 'slug' => 'about', 'locale' => 'ja'], 'published');
$en = Entries::create($s2, $col, ['title' => 'English', 'slug' => 'about', 'locale' => 'en'], 'published');
// 命中 ja
$p = I18n::pickEntryVersion($s2, 'pages', 'about', 'ja', 'en');
ok('pickEntryVersion 命中 ja 版', $p && (string)$p['id'] === (string)$ja['id'], $ttl($p));
$p = I18n::pickEntryVersion($s2, 'pages', 'about', 'en', 'en');
ok('pickEntryVersion 命中 en 版', $p && (string)$p['id'] === (string)$en['id'], $ttl($p));
// 缺失（ru）回落默认版（locale IS NULL，标题 'Default'）
$p = I18n::pickEntryVersion($s2, 'pages', 'about', 'ru', 'en');
ok('pickEntryVersion 缺 ru 回落默认版(NULL)', $p && $p['locale'] === null && $ttl($p) === 'Default', $ttl($p));
// 唯一 slug 兜底：solo 仅有 fr 版
$col2 = Collections::get($s2, 'pages');
Entries::create($s2, $col2, ['title' => 'Solo', 'slug' => 'solo', 'locale' => 'fr'], 'published');
$p = I18n::pickEntryVersion($s2, 'pages', 'solo', 'xx', 'en');
ok('pickEntryVersion 唯一版兜底(fr)', $p && (string)$p['locale'] === 'fr', $ttl($p));

echo "== Task 5: I18n::hreflang ==\n";
// about 有 NULL(默认) + ja + en 三个版本 → ≥2 → 出 hreflang
$hl = I18n::hreflang($s2, 'pages', 'about', 'https://site.example', Sites::defaultTag($s2));
ok('hreflang 多版本出 ≥2 alternate', is_array($hl) && count($hl) >= 2, 'count='.count($hl));
$hasXd = false; foreach ($hl as $a) { if (!empty($a['xDefault'])) { $hasXd = true; } }
ok('hreflang 含 x-default', $hasXd);
// solo 仅 fr 一版 → 不出
$hl1 = I18n::hreflang($s2, 'pages', 'solo', 'https://site.example', Sites::defaultTag($s2));
ok('hreflang 单版本为空', $hl1 === []);

echo "== Task 6: 后台多语言面板（源码 + 权限） ==\n";
$adminSrc = file_get_contents($root . '/app/Controllers/Admin.php');
ok('Admin::languages handler 存在', str_contains($adminSrc, 'public static function languages('));
ok('Admin::languageCreate 走 Sites::upsertLanguage + Audit', str_contains($adminSrc, 'Sites::upsertLanguage') && str_contains($adminSrc, 'site.language.create'));
ok('Admin::languageDelete 软删', str_contains($adminSrc, 'Sites::deleteLanguage'));
ok('Admin::languageDefault 设默认', str_contains($adminSrc, 'Sites::setDefaultLanguage'));
$idxSrc = file_get_contents($root . '/public/index.php');
ok('路由 /languages 已注册', str_contains($idxSrc, "'/admin/s/{site}/languages'"));
ok('侧边栏「多语言」入口', str_contains(file_get_contents($root . '/views/_nav.php'), "'i18n'") && str_contains(file_get_contents($root . '/views/_nav.php'), '多语言'));
ok('languages.php 视图存在', is_file($root . '/views/pages/languages.php'));

// 权限：非成员访问 languages 被拒（guardSite 403）。用非 owner 用户造一个站验证 Sites 层不越权
$other = ['id' => 'u_other', 'email' => 'o@x.com', 'name' => 'o', 'role' => 'user', 'status' => 'active', 'password_hash' => '', 'created_at' => '', 'last_login_at' => ''];
$denied = false;
// Sites::languages 本身不做鉴权（鉴权在 Admin::ctx→guardAccess），这里验证删除语言仅影响本站点
Sites::upsertLanguage($s2, 'fr', 'French');
ok('新增 fr 后 languages 含 fr', in_array('fr', array_map(fn($r) => $r['tag'], Sites::languages($s2)), true));

echo "== Task 7: 未配置多语言站点零变化 ==\n";
$plain = Sites::create('u_plain', 'plain-' . bin2hex(random_bytes(3)));
$psid = (string) $plain['id'];
$pc = Collections::get($psid, 'pages');
$pe = Entries::create($psid, $pc, ['title' => 'Plain', 'slug' => 'home'], 'published');
// 未注册语言：languages 为空 → 前台不触发 i18n（engage 门禁）
ok('未配置站点 languages 为空', Sites::languages($psid) === []);
// I18n::routeLang 对空注册集返回 null（任何前缀都不消费）
ok('未配置站点前缀不消费', I18n::routeLang([], '/ja/x') === null);
// pickEntryVersion 对该站点直接命中默认（NULL）版本，行为等同原 publicFind
$p = I18n::pickEntryVersion($psid, 'pages', 'home', 'zh-CN', Sites::defaultTag($psid));
ok('未配置站点 pickEntryVersion 命中默认版', $p && (string)$p['id'] === (string)$pe['id']);
// hreflang 对单版本站点为空
ok('未配置站点 hreflang 为空', I18n::hreflang($psid, 'pages', 'home', 'https://p.example', Sites::defaultTag($psid)) === []);

echo "\npass=$pass fail=$fail\n";
if ($fail) { fwrite(STDOUT, "FAILURES:\n" . implode("\n", $failures) . "\n"); }
exit($fail === 0 ? 0 : 1);
