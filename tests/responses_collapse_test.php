<?php
/**
 * 响应列表折叠 + 本体/分身编辑页：php tests/responses_collapse_test.php [base_url]
 *
 * 覆盖：
 *   1) 列表默认只展开本体：分身行放在 hidden 容器里，点「分身 N」才显示
 *   2) 展开后按响应组分组（组名 + 组内分身）
 *   3) 编辑页：本体/分身共用表单，字段回填
 *   4) 保存：名称/优先级/权重/响应组/条件，分身只改自己不动本体
 *   5) 别名：origin_id 可当 parent_id 用；传空即改回本体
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
require $root . '/app/Auth.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');
$pass = 0; $fail = 0; $failures = [];
function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) { $pass++; fwrite(STDOUT, "PASS  {$name}\n"); return; }
    $fail++; $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}
function http2(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $h = $headers;
    if ($body !== null) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
        $h[] = 'Content-Length: ' . strlen($body);
    }
    $opts = ['http' => [
        'method' => $method,
        'header' => implode("\r\n", $h),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 20,
    ]];
    if ($body !== null) { $opts['http']['content'] = $body; }
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0; $hdrs = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int) $m[1]; continue; }
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))][] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $hdrs, 'body' => is_string($res) ? $res : ''];
}
function header1(array $res, string $name): string
{
    return (string) ($res['headers'][strtolower($name)][0] ?? '');
}

$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId, 'email' => 'dv-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'dv tester',
        'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
$slug = 'dv-' . $stamp;
$domain = $slug . '.test';
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '折叠回归站',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED, 'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'role' => 'primary',
    'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now(),
]);
Db::insert('site_members', [
    'site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now(),
]);
$session = 'ac_session=' . Auth::startSession($ownerId);
$host = ['Host: ' . $domain, 'Cookie: ' . $session];

$slot = ResponsePool::slotCreate($siteId, ['ref' => 'main', 'name' => '主入口']);
$slotId = (string) $slot['id'];
ResponsePool::groupSave($siteId, $slotId, 'g1', ['name' => '安卓组', 'priority' => 10, 'conditions_json' => '{"all":[]}', 'status' => 'active', 'policy' => 'weighted']);
ResponsePool::groupSave($siteId, $slotId, 'g2', ['name' => 'iOS 组', 'priority' => 20, 'conditions_json' => '{"all":[]}', 'status' => 'active', 'policy' => 'weighted']);

$origin = ResponsePool::create($siteId, [
    'slot' => 'main', 'type' => 'html', 'name' => '本体下载页', 'payload_json' => ['html' => '<p>本体</p>'],
    'conditions_json' => ['all' => []], 'group_key' => '', 'status' => 'active',
]);
$d1 = ResponsePool::create($siteId, [
    'slot' => 'main', 'type' => 'html', 'name' => '安卓分身', 'payload_json' => ['html' => '<p>安卓</p>'],
    'conditions_json' => ['all' => []], 'group_key' => 'g1', 'status' => 'active', 'parent_id' => (string) $origin['id'],
]);
$d2 = ResponsePool::create($siteId, [
    'slot' => 'main', 'type' => 'html', 'name' => 'iOS 分身', 'payload_json' => ['html' => '<p>iOS</p>'],
    'conditions_json' => ['all' => []], 'group_key' => 'g2', 'status' => 'active', 'parent_id' => (string) $origin['id'],
]);

/* ---------- 1. 列表默认折叠 ---------- */
$page = http2('GET', $base . '/admin/s/' . $slug . '/responses?slot=main', $host);
ok('列表页可访问', $page['status'] === 200, 'status=' . $page['status']);
ok('列表统计本体/分身', str_contains($page['body'], '本体 1 条 · 分身 2 条'));
ok('默认提示按响应组展开', str_contains($page['body'], '点「分身 N」按响应组展开'));
ok('有分身展开按钮', str_contains($page['body'], 'data-dv-toggle="dv-' . (string) $origin['id'] . '"'));
ok('分身容器默认 hidden', (bool) preg_match('#<tr id="dv-' . preg_quote((string) $origin['id'], '#') . '" hidden>#', $page['body']));
ok('展开区按响应组分组', str_contains($page['body'], 'class="dv-group"') && str_contains($page['body'], 'g1 · 安卓组') && str_contains($page['body'], 'g2 · iOS 组'));
ok('本体行仍直接可见', str_contains($page['body'], '本体下载页'));
ok('分身行在折叠区里', str_contains($page['body'], '安卓分身') && str_contains($page['body'], 'iOS 分身'));

/* ---------- 2. 编辑页 ---------- */
$edit = http2('GET', $base . '/admin/s/' . $slug . '/responses/' . (string) $origin['id'] . '/edit', $host);
ok('本体编辑页可访问', $edit['status'] === 200, 'status=' . $edit['status']);
ok('编辑页标题是本体', str_contains($edit['body'], '编辑本体'));
ok('编辑页回填名称', str_contains($edit['body'], 'value="本体下载页"'));
ok('编辑页回填 HTML 内容', str_contains($edit['body'], '&lt;p&gt;本体&lt;/p&gt;'));
ok('编辑页表单指向 /responses/{id}', str_contains($edit['body'], '/responses/' . (string) $origin['id'] . '"'));

if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $edit['body'], $m)) {
    fwrite(STDOUT, "FAIL  取不到 CSRF，后续用例无法继续\n");
    exit(1);
}
$csrf = $m[1];

$dedit = http2('GET', $base . '/admin/s/' . $slug . '/responses/' . (string) $d1['id'] . '/edit', $host);
ok('分身编辑页标题是分身', str_contains($dedit['body'], '编辑分身'));
ok('分身编辑页血缘选中本体', str_contains($dedit['body'], 'value="' . (string) $origin['id'] . '"'));

/* ---------- 3. 保存本体 ---------- */
$post = http2('POST', $base . '/admin/s/' . $slug . '/responses/' . (string) $origin['id'], $host, http_build_query([
    '_csrf' => $csrf,
    'name' => '本体改名',
    'status' => 'active',
    'priority' => '55',
    'weight' => '80',
    'group_key' => '',
    'payload_html' => '<p>本体改</p>',
    'conditions_text' => "country 在 ES, MX",
]));
ok('保存本体返回跳转', in_array($post['status'], [302, 303], true), 'status=' . $post['status']);
$row = ResponsePool::get($siteId, (string) $origin['id']);
ok('名称已更新', (string) $row['name'] === '本体改名');
ok('优先级/权重已更新', (int) $row['priority'] === 55 && (int) $row['weight'] === 80);
ok('条件写成 DSL', str_contains((string) $row['conditions_json'], '"op":"in"'));
ok('本体载荷已更新', str_contains((string) $row['payload_json'], '本体改'));
$kid = ResponsePool::get($siteId, (string) $d1['id']);
ok('改本体不影响分身载荷', str_contains((string) $kid['payload_json'], '安卓'));

/* ---------- 4. 改分身（只动自己） ---------- */
$post2 = http2('POST', $base . '/admin/s/' . $slug . '/responses/' . (string) $d1['id'], $host, http_build_query([
    '_csrf' => $csrf,
    'name' => '安卓分身改',
    'status' => 'paused',
    'priority' => '30',
    'weight' => '60',
    'group_key' => 'g2',
    'parent_id' => (string) $origin['id'],
    'payload_html' => '<p>安卓改</p>',
    'conditions_text' => 'os = android',
]));
ok('保存分身返回跳转', in_array($post2['status'], [302, 303], true), 'status=' . $post2['status']);
$d1b = ResponsePool::get($siteId, (string) $d1['id']);
ok('分身名称/状态/组已更新', (string) $d1b['name'] === '安卓分身改' && (string) $d1b['status'] === 'paused' && (string) $d1b['group_key'] === 'g2');
ok('分身条件已更新', str_contains((string) $d1b['conditions_json'], 'android'));
$originB = ResponsePool::get($siteId, (string) $origin['id']);
ok('改分身不影响本体', (string) $originB['name'] === '本体改名' && str_contains((string) $originB['payload_json'], '本体改'));

/* ---------- 5. origin_id 别名 / 改回本体 ---------- */
$post3 = http2('POST', $base . '/admin/s/' . $slug . '/responses/' . (string) $d2['id'], $host, http_build_query([
    '_csrf' => $csrf,
    'name' => 'iOS 分身',
    'status' => 'active',
    'priority' => '40',
    'weight' => '50',
    'group_key' => 'g2',
    'origin_id' => (string) $origin['id'],
    'payload_html' => '<p>iOS</p>',
]));
ok('origin_id 别名可用', in_array($post3['status'], [302, 303], true), 'status=' . $post3['status']);
ok('origin_id 落成 parent_id', (string) (ResponsePool::get($siteId, (string) $d2['id'])['parent_id'] ?? '') === (string) $origin['id']);

$post4 = http2('POST', $base . '/admin/s/' . $slug . '/responses/' . (string) $d2['id'], $host, http_build_query([
    '_csrf' => $csrf,
    'name' => 'iOS 改本体',
    'status' => 'active',
    'priority' => '40',
    'weight' => '50',
    'group_key' => '',
    'parent_id' => '',
    'payload_html' => '<p>iOS</p>',
]));
ok('传空 parent_id 返回跳转', in_array($post4['status'], [302, 303], true), 'status=' . $post4['status']);
ok('分身改回本体', (string) (ResponsePool::get($siteId, (string) $d2['id'])['parent_id'] ?? 'x') === '');

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
