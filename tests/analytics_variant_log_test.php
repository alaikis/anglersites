<?php
/**
 * 访问日志记录「本体/分身 + 命中规则」：php tests/analytics_variant_log_test.php [base_url]
 *
 * 覆盖：
 *   1) 内容变体命中：日志 role=variant、带变体 id/名、rule_text 写受众条件组
 *   2) 未命中：role=origin、source=none
 *   3) 动态响应 /r/：命中分身时 role=derivative、rule_text 写投放位+响应组
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Souls.php';
require $root . '/app/Variants.php';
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
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' | ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}
function http2(string $m, string $url, array $h = []): array
{
    $opts = ['http' => ['method' => $m, 'header' => implode("\r\n", $h), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]];
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) { $status = (int) $mm[1]; }
    }
    return ['status' => $status, 'body' => is_string($res) ? $res : ''];
}
function latestEvent(string $siteId, string $path): array
{
    return Db::one('SELECT * FROM analytics_events WHERE site_id = ? AND path = ? ORDER BY ts DESC, rowid DESC LIMIT 1', [$siteId, $path]) ?? [];
}

$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId, 'email' => 'av-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'av tester',
        'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
$slug = 'av-' . $stamp;
$domain = $slug . '.test';
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '日志变体站',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED, 'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'role' => 'primary',
    'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now(),
]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);
$host = ['Host: ' . $domain];

$pages = Collections::create($siteId, 'pages', '页面', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
], '/{slug}');
$pageSlug = 'hero-' . strtolower($stamp);
Db::insert('entries', [
    'id' => 'p-' . $stamp, 'site_id' => $siteId, 'collection_id' => (string) $pages['id'], 'slug' => $pageSlug,
    'status' => 'published', 'data_json' => json_encode(['title' => 'Hero', 'body' => '<p>本体正文</p>'], JSON_UNESCAPED_UNICODE),
    'draft_json' => null, 'rev' => 1, 'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => null,
]);
$soul = Souls::create($siteId, ['name' => 'ES 受众', 'conditions_json' => ['all' => [['field' => 'query.fbclid', 'op' => 'exists']]]]);
$variant = Variants::create($siteId, [
    'entry_id' => 'p-' . $stamp, 'collection_id' => (string) $pages['id'], 'target' => 'entry',
    'name' => 'ES 版 Hero', 'soul_id' => (string) $soul['id'],
    'payload_json' => ['body' => '<p>变体正文</p>'], 'conditions_json' => ['all' => []],
    'priority' => 200, 'status' => 'active',
]);

/* ---------- 1. 内容变体命中 ---------- */
$r1 = http2('GET', $base . '/' . $pageSlug . '?fbclid=hit', $host);
ok('页面可访问', $r1['status'] === 200, 'status=' . $r1['status']);
ok('命中输出变体正文', str_contains($r1['body'], '变体正文'));
$ev = latestEvent($siteId, '/' . $pageSlug);
ok('日志记 role=variant', (string) ($ev['variant_role'] ?? '') === 'variant', 'role=' . (string) ($ev['variant_role'] ?? ''));
ok('日志记变体 id', (string) ($ev['variant_id'] ?? '') === (string) $variant['id']);
ok('日志记变体名', (string) ($ev['variant_name'] ?? '') === 'ES 版 Hero');
ok('日志规则写受众条件组', str_contains((string) ($ev['rule_text'] ?? ''), '受众条件组 ES 受众'), 'rule=' . (string) ($ev['rule_text'] ?? ''));
ok('日志规则 key=受众组 id', (string) ($ev['rule_key'] ?? '') === (string) $soul['id']);

/* ---------- 2. 未命中 ---------- */
$r2 = http2('GET', $base . '/' . $pageSlug . '?nofb=1', $host);
ok('未命中输出本体', str_contains($r2['body'], '本体正文'));
$ev2 = latestEvent($siteId, '/' . $pageSlug);
ok('日志记 role=origin', (string) ($ev2['variant_role'] ?? '') === 'origin', 'role=' . (string) ($ev2['variant_role'] ?? ''));
ok('日志记 source=none', (string) ($ev2['variant_source'] ?? '') === 'none');

/* ---------- 3. 动态响应 /r/ ---------- */
$slot = ResponsePool::slotCreate($siteId, ['ref' => 'main', 'name' => '主入口']);
ResponsePool::groupSave($siteId, (string) $slot['id'], 'g1', [
    'name' => 'ES 组', 'priority' => 300, 'conditions_json' => '{"all":[]}', 'status' => 'active', 'policy' => 'weighted',
]);
$origin = ResponsePool::create($siteId, [
    'slot' => 'main', 'type' => 'html', 'name' => '本体响应', 'payload_json' => ['html' => '<p>本体响应</p>'],
    'conditions_json' => ['all' => []], 'group_key' => '', 'status' => 'active', 'priority' => 100,
]);
$deriv = ResponsePool::create($siteId, [
    'slot' => 'main', 'type' => 'html', 'name' => 'ES 分身响应', 'payload_json' => ['html' => '<p>分身响应</p>'],
    'conditions_json' => ['all' => [['field' => 'query.fbclid', 'op' => 'exists']]],
    'group_key' => 'g1', 'status' => 'active', 'priority' => 200, 'parent_id' => (string) $origin['id'],
]);
$r3 = http2('GET', $base . '/r/main?fbclid=hit', $host);
ok('/r/ 可访问', $r3['status'] === 200, 'status=' . $r3['status']);
ok('/r/ 输出分身响应', str_contains($r3['body'], '分身响应'));
$ev3 = latestEvent($siteId, '/r/main');
ok('响应日志 role=derivative', (string) ($ev3['variant_role'] ?? '') === 'derivative', 'role=' . (string) ($ev3['variant_role'] ?? ''));
ok('响应日志 id=分身响应', (string) ($ev3['variant_id'] ?? '') === (string) $deriv['id']);
ok('响应日志写投放位+响应组', str_contains((string) ($ev3['rule_text'] ?? ''), '投放位 main') && str_contains((string) ($ev3['rule_text'] ?? ''), '响应组 g1'), 'rule=' . (string) ($ev3['rule_text'] ?? ''));
ok('响应日志 rule_key=g1', (string) ($ev3['rule_key'] ?? '') === 'g1');

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
