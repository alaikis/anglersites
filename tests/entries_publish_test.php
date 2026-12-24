<?php
/**
 * 列表里的「有未发布改动」：单条发布 / 批量发布 / 一键发布全部改动
 * php tests/entries_publish_test.php [base_url]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Souls', 'Variants', 'Auth'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');
$dbPath = Env::dbPath();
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

$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId, 'email' => 'ep-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'ep tester',
        'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
$slug = 'ep-' . $stamp;
$domain = $slug . '.test';
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '发布站',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED, 'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'role' => 'primary',
    'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now(),
]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);
$posts = Collections::create($siteId, 'posts', '文章', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
    ['slug' => 'body', 'label' => '正文', 'type' => 'html', 'required' => 0, 'indexed' => 0],
], '/blog/{slug}');

$mk = static function (string $id, string $s, string $status, array $data, ?array $draft) use ($siteId, $posts): void {
    Db::insert('entries', [
        'id' => $id, 'site_id' => $siteId, 'collection_id' => (string) $posts['id'], 'slug' => $s,
        'status' => $status, 'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE),
        'draft_json' => $draft === null ? null : json_encode($draft, JSON_UNESCAPED_UNICODE),
        'rev' => 1, 'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => null,
    ]);
};
$a = 'e-a-' . $stamp;
$b = 'e-b-' . $stamp;
$c = 'e-c-' . $stamp;
$mk($a, 'a-' . $stamp, 'published', ['title' => 'A v1', 'body' => '<p>1</p>'], ['title' => 'A v2', 'body' => '<p>2</p>']);
$mk($b, 'b-' . $stamp, 'draft', ['title' => 'B', 'body' => '<p>B</p>'], ['title' => 'B', 'body' => '<p>B</p>']);
$mk($c, 'c-' . $stamp, 'published', ['title' => 'C', 'body' => '<p>C</p>'], ['title' => 'C', 'body' => '<p>C</p>']);

$session = 'ac_session=' . Auth::startSession($ownerId);
$host = ['Host: ' . $domain, 'Cookie: ' . $session];

/* 1. 列表提示 */
$list = http2('GET', $base . '/admin/s/' . $slug . '/posts', $host);
ok('列表可访问', $list['status'] === 200, 'status=' . $list['status']);
ok('行内有未发布改动标记', str_contains($list['body'], '有未发布改动'));
ok('行内有「发布改动」按钮', str_contains($list['body'], '发布改动'));
ok('顶部有「发布全部改动（1）」', str_contains($list['body'], '发布全部改动（1）'));
ok('批量选项含发布', str_contains($list['body'], '发布（含未发布改动）'));
if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $list['body'], $m)) {
    fwrite(STDOUT, "FAIL  取不到 CSRF\n");
    exit(1);
}
$csrf = $m[1];

/* 2a. 只发布当前筛选结果 */
$d = 'e-d-' . $stamp;
$mk($d, 'd-' . $stamp, 'published', ['title' => 'D', 'body' => '<p>D</p>'], ['title' => 'alpha 专属', 'body' => '<p>alpha</p>']);
$fl = http2('GET', $base . '/admin/s/' . $slug . '/posts?q=alpha', $host);
ok('筛选后按钮变成「发布当前筛选的改动（1）」', str_contains($fl['body'], '发布当前筛选的改动（1）'), '');
ok('筛选后不再显示「发布全部改动」', !str_contains($fl['body'], '发布全部改动（'));
$fp = http2('POST', $base . '/admin/s/' . $slug . '/entries/publish-dirty', $host, http_build_query([
    '_csrf' => $csrf, 'collection' => 'posts', 'q' => 'alpha',
]));
ok('按筛选发布返回跳转', in_array($fp['status'], [302, 303], true), 'status=' . $fp['status']);
ok('筛选命中的条目已发布', str_contains((string) Db::val('SELECT data_json FROM entries WHERE id = ?', [$d]), 'alpha'));
ok('筛选外的条目仍是待发布', Entries::dirtyCount($siteId, $posts) === 1);

/* 2. 一键发布全部改动 */
$one = http2('POST', $base . '/admin/s/' . $slug . '/entries/publish-dirty', $host, http_build_query(['_csrf' => $csrf, 'collection' => 'posts']));
ok('一键发布返回跳转', in_array($one['status'], [302, 303], true), 'status=' . $one['status']);
$rowA = Db::one('SELECT * FROM entries WHERE id = ?', [$a]);
ok('A 已发布最新版本', str_contains((string) $rowA['data_json'], 'A v2'));
ok('A 不再有待发布改动', (string) ($rowA['draft_json'] ?? '') === (string) ($rowA['data_json'] ?? ''));
ok('dirtyCount 归零', Entries::dirtyCount($siteId, $posts) === 0);
$list2 = http2('GET', $base . '/admin/s/' . $slug . '/posts', $host);
ok('顶部按钮消失', !str_contains($list2['body'], '发布全部改动（'));

/* 3. 单条发布草稿 */
$pubB = http2('POST', $base . '/admin/s/' . $slug . '/entries/' . $b . '/publish', $host, http_build_query(['_csrf' => $csrf, 'back' => '/entries?collection=posts']));
ok('草稿发布返回跳转', in_array($pubB['status'], [302, 303], true), 'status=' . $pubB['status']);
ok('B 已发布', (string) Db::val('SELECT status FROM entries WHERE id = ?', [$b]) === 'published');

/* 4. 批量发布（含未发布改动） */
Db::q('UPDATE entries SET draft_json = ? WHERE id = ?', [json_encode(['title' => 'A v3'], JSON_UNESCAPED_UNICODE), $a]);
ok('重新造出待发布改动', Entries::dirtyCount($siteId, $posts) === 1);
$bulk = http2('POST', $base . '/admin/s/' . $slug . '/entries/bulk', $host, http_build_query([
    '_csrf' => $csrf, 'collection' => 'posts', 'bulk_action' => 'publish', 'ids' => [$a],
]));
ok('批量发布返回跳转', in_array($bulk['status'], [302, 303], true), 'status=' . $bulk['status']);
ok('批量发布已生效', str_contains((string) Db::val('SELECT data_json FROM entries WHERE id = ?', [$a]), 'A v3'));

/* 5. CSRF */
$bad = http2('POST', $base . '/admin/s/' . $slug . '/entries/publish-dirty', $host, http_build_query(['collection' => 'posts']));
ok('一键发布需要 CSRF', in_array($bad['status'], [400, 403], true), 'status=' . $bad['status']);

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
