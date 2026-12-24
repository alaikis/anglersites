<?php
/**
 * 扩展体系：Hooks / 清单 / 扫描安装启停 / 前台扩展点 / 后台管理页
 * php tests/plugins_test.php [base_url]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Auth', 'Migrator'] as $f) {
    require $root . '/app/' . $f . '.php';
}
require $root . '/app/Plugins/Hooks.php';
require $root . '/app/Plugins/PluginManifest.php';
require $root . '/app/Plugins/PluginManager.php';
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
Env::load($root . '/.env');
$tmpDb = sys_get_temp_dir() . '/plug_' . bin2hex(random_bytes(4)) . '.sqlite';
Db::init($tmpDb);
(new Migrator($root, $tmpDb))->run();

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' | ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}
function http2(string $m, string $url, array $h = [], ?string $body = null): array
{
    $hh = $h;
    if ($body !== null) {
        $hh[] = 'Content-Type: application/x-www-form-urlencoded';
        $hh[] = 'Content-Length: ' . strlen($body);
    }
    $opts = ['http' => ['method' => $m, 'header' => implode("\r\n", $hh), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]];
    if ($body !== null) { $opts['http']['content'] = $body; }
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) { $status = (int) $mm[1]; }
    }
    return ['status' => $status, 'body' => is_string($res) ? $res : ''];
}

/* ---------- 1. Hooks ---------- */
Hooks::reset();
$order = [];
Hooks::on('demo', static function (string $v) use (&$order): string { $order[] = 'late'; return $v . 'L'; }, 20);
Hooks::on('demo', static function (string $v) use (&$order): string { $order[] = 'early'; return $v . 'E'; }, 5);
Hooks::on('demo2', static function (): void { /* 不返回值 */ });
$got = Hooks::filter('demo', 'x');
ok('filter 按优先级串联', $got === 'xEL', 'got=' . $got);
ok('优先级小的先跑', $order === ['early', 'late'], implode(',', $order));
ok('返回 null 不改值', Hooks::filter('demo2', 'keep') === 'keep');
Hooks::on('boom', static function (): void { throw new RuntimeException('bad plugin'); });
ok('扩展异常不打断主流程', Hooks::filter('boom', 'safe') === 'safe');
Hooks::reset();
ok('reset 清空监听', Hooks::events() === []);

/* ---------- 2. 清单 / 安装 / 启停（临时 root） ---------- */
$tr = sys_get_temp_dir() . '/proot_' . bin2hex(random_bytes(3));
mkdir($tr, 0775, true);
file_put_contents($tr . '/VERSION', '1.3.036');
$src = $tr . '/src/demo/two';
mkdir($src, 0775, true);
file_put_contents($src . '/plugin.json', json_encode([
    'vendor' => 'demo', 'name' => 'two', 'version' => '1.2.0', 'title' => 'Two',
    'description' => 'd', 'author' => 't', 'requires' => '>=1.0.0', 'main' => 'plugin.php',
    'hooks' => ['page.html'],
]));
file_put_contents($src . '/plugin.php', "<?php\nHooks::on('page.html', static function (string \$h): string { return \$h . '<i>two</i>'; }, 5);\n");
$m = PluginManifest::load($src);
ok('清单解析出 id', $m['id'] === 'demo/two');
ok('版本约束满足', PluginManifest::satisfies('>=1.0.0', '1.3.36'));
ok('版本约束不满足', !PluginManifest::satisfies('>=9.0.0', '1.3.36'));

$bad = $tr . '/src/demo/bad';
mkdir($bad, 0775, true);
file_put_contents($bad . '/plugin.json', '{"vendor":"demo"}');
$threw = false;
try { PluginManifest::load($bad); } catch (HttpError $e) { $threw = true; }
ok('缺字段的清单被拒', $threw);

$inst = PluginManager::installFrom($tr, $src);
ok('安装到 extensions/<vendor>/<name>', $inst['installed'] === true && is_file($tr . '/extensions/demo/two/plugin.php'));
$list = PluginManager::scan($tr);
ok('扫描到新扩展且默认停用', isset($list['demo/two']) && $list['demo/two']['enabled'] === false);

PluginManager::setEnabled($tr, 'demo/two', true);
ok('启用落库', PluginManager::isEnabled('demo/two') === true);
PluginManager::boot($tr);
ok('启用后入口被加载（注册 page.html）', Hooks::has('page.html'));
ok('扩展的过滤器生效', str_contains((string) Hooks::filter('page.html', '<body></body>'), '<i>two</i>'));
PluginManager::setEnabled($tr, 'demo/two', false);
ok('停用落库', PluginManager::isEnabled('demo/two') === false);

/* ---------- 3. 仓库自带示例 ---------- */
$real = PluginManager::scan($root);
ok('仓库内有示例扩展 example/hello', isset($real['example/hello']), implode(',', array_keys($real)));
ok('示例扩展清单有效', !empty($real['example/hello']['ok']));

/* 切回站点库（HTTP 部分用真实服务，session/站点必须在同一个库） */
$devDb = Env::dbPath();
if (!str_starts_with($devDb, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $devDb)) {
    $devDb = $root . '/' . ltrim($devDb, './');
}
Db::init($devDb);
Db::resetColumns();
/* ---------- 4. 后台页 + 前台扩展点（真实 root） ---------- */
$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId, 'email' => 'pl-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'pl tester',
        'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
$slug = 'pl-' . $stamp;
$domain = $slug . '.test';
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '扩展站',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED, 'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'role' => 'primary',
    'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now(),
]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);
$pages = Collections::create($siteId, 'pages', '页面', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
], '/{slug}');
$pageSlug = 'p-' . strtolower($stamp);
Db::insert('entries', [
    'id' => 'e-' . $stamp, 'site_id' => $siteId, 'collection_id' => (string) $pages['id'], 'slug' => $pageSlug,
    'status' => 'published', 'data_json' => json_encode(['title' => 'P', 'body' => '<p>page</p>'], JSON_UNESCAPED_UNICODE),
    'draft_json' => null, 'rev' => 1, 'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => null,
]);
$session = 'ac_session=' . Auth::startSession($ownerId);
$host = ['Host: ' . $domain, 'Cookie: ' . $session];

$page = http2('GET', $base . '/admin/s/' . $slug . '/plugins', $host);
ok('扩展管理页可访问', $page['status'] === 200, 'status=' . $page['status'] . ' loc=' . ($page['headers']['location'][0] ?? ''));
ok('列表里有示例扩展', str_contains($page['body'], '示例扩展（Hello）'));
ok('有启停入口', str_contains($page['body'], '/plugins/toggle'));
if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $page['body'], $mm)) {
    fwrite(STDOUT, "FAIL  取不到 CSRF\n");
    exit(1);
}
$csrf = $mm[1];

$on = http2('POST', $base . '/admin/s/' . $slug . '/plugins/toggle', $host, http_build_query(['_csrf' => $csrf, 'id' => 'example/hello', 'enabled' => '1']));
ok('启用返回跳转', in_array($on['status'], [302, 303], true), 'status=' . $on['status']);
$pub = http2('GET', $base . '/' . $pageSlug, $host);
ok('前台页面被扩展改过', str_contains($pub['body'], 'data-plugin="example/hello"'));

$off = http2('POST', $base . '/admin/s/' . $slug . '/plugins/toggle', $host, http_build_query(['_csrf' => $csrf, 'id' => 'example/hello', 'enabled' => '0']));
ok('停用返回跳转', in_array($off['status'], [302, 303], true), 'status=' . $off['status']);
$pub2 = http2('GET', $base . '/' . $pageSlug, $host);
ok('停用后前台恢复', !str_contains($pub2['body'], 'data-plugin="example/hello"'));

$bad = http2('POST', $base . '/admin/s/' . $slug . '/plugins/toggle', $host, http_build_query(['id' => 'example/hello', 'enabled' => '1']));
ok('启停需要 CSRF', in_array($bad['status'], [400, 403], true), 'status=' . $bad['status']);

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
