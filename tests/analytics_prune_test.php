<?php
/**
 * 访问日志保留期 + 手动清理：php tests/analytics_prune_test.php [base_url]
 *
 * 覆盖：
 *   1) 默认永久保留（retentionDays=0）
 *   2) 保存保留期（90 天）后，第一个访问触发自动清理旧明细
 *   3) 手动清理 N 天前（按选的天数，不动更新的行）
 *   4) 写操作必须带 CSRF
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Auth.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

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
function mkEvent(string $siteId, string $day): void
{
    Db::insert('analytics_events', [
        'id' => Str::shortuuid(), 'ts' => $day . 'T00:00:00Z', 'day' => $day, 'site_id' => $siteId,
        'session_hash' => 'test', 'path' => '/old-' . $day, 'status' => 200, 'is_bot' => 0,
        'log_tag' => 'default', 'country' => 'US',
    ]);
}

$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId, 'email' => 'ap-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'ap tester',
        'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
$slug = 'ap-' . $stamp;
$domain = $slug . '.test';
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '日志清理站',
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
    'status' => 'published', 'data_json' => json_encode(['title' => 'P', 'body' => '<p>x</p>'], JSON_UNESCAPED_UNICODE),
    'draft_json' => null, 'rev' => 1, 'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => null,
]);
$session = 'ac_session=' . Auth::startSession($ownerId);
$host = ['Host: ' . $domain, 'Cookie: ' . $session];

/* ---------- 1. 默认永久 ---------- */
ok('默认保留期=0（永久）', Analytics::retentionDays($siteId) === 0);
$old = gmdate('Y-m-d', time() - 400 * 86400);
mkEvent($siteId, $old);
$page = http2('GET', $base . '/admin/s/' . $slug . '/analytics?tab=log&days=30', $host);
ok('统计页可访问', $page['status'] === 200, 'status=' . $page['status']);
ok('默认显示永久保留', str_contains($page['body'], '明细永久保留'));
ok('有保存保留期入口', str_contains($page['body'], '/analytics/retention') && str_contains($page['body'], '保存保留期'));
if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $page['body'], $m)) {
    fwrite(STDOUT, "FAIL  取不到 CSRF\n");
    exit(1);
}
$csrf = $m[1];

/* ---------- 2. 设 90 天后自动清 ---------- */
$save = http2('POST', $base . '/admin/s/' . $slug . '/analytics/retention', $host, http_build_query(['_csrf' => $csrf, 'retention_days' => '90']));
ok('保存保留期返回跳转', in_array($save['status'], [302, 303], true), 'status=' . $save['status']);
ok('保留期落库=90', Analytics::retentionDays($siteId) === 90);

$hit = http2('GET', $base . '/' . $pageSlug, $host);
ok('前台访问触发自动清理', $hit['status'] === 200 && (int) Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ? AND day = ?', [$siteId, $old]) === 0);

/* ---------- 3. 手动清理 ---------- */
$d40 = gmdate('Y-m-d', time() - 40 * 86400);
$d100 = gmdate('Y-m-d', time() - 100 * 86400);
mkEvent($siteId, $d40);
mkEvent($siteId, $d100);
$pr = http2('POST', $base . '/admin/s/' . $slug . '/analytics/prune', $host, http_build_query(['_csrf' => $csrf, 'days' => '60']));
ok('手动清理返回跳转', in_array($pr['status'], [302, 303], true), 'status=' . $pr['status']);
ok('100 天前的被删', (int) Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ? AND day = ?', [$siteId, $d100]) === 0);
ok('40 天前的保留', (int) Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ? AND day = ?', [$siteId, $d40]) === 1);

/* ---------- 4. CSRF ---------- */
$bad = http2('POST', $base . '/admin/s/' . $slug . '/analytics/prune', $host, http_build_query(['days' => '30']));
ok('缺 CSRF 被拒', in_array($bad['status'], [400, 403], true), 'status=' . $bad['status']);

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
