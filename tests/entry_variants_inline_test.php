<?php
/**
 * 内容列表：变体内联分组展开：php tests/entry_variants_inline_test.php [base_url]
 *
 * 覆盖：
 *   1) 有变体的条目显示「变体 N ▾」，变体行默认 hidden
 *   2) 展开区按受众条件组分组（含「（无）」组），组内可直接启停/删除/打开变体页
 *   3) 无变体条目仍显示「配变体」
 *   4) 页面列表 colspan 覆盖「父页面」列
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

$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId, 'email' => 'ev-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'ev tester',
        'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
$slug = 'ev-' . $stamp;
$domain = $slug . '.test';
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '变体折叠站',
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

$posts = Collections::create($siteId, 'posts', '文章', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
], '/blog/{slug}');
$pages = Collections::create($siteId, 'pages', '页面', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
    ['slug' => 'parent', 'label' => '父页面', 'type' => 'string', 'required' => 0, 'indexed' => 0],
], '/{slug}');

$mkEntry = static function (string $collectionId, string $id, string $slug2, array $data) use ($siteId): void {
    Db::insert('entries', [
        'id' => $id, 'site_id' => $siteId, 'collection_id' => $collectionId, 'slug' => $slug2,
        'status' => 'published', 'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE),
        'draft_json' => null, 'rev' => 1, 'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => null,
    ]);
};
$eHero = 'e-hero-' . $stamp;
$ePlain = 'e-plain-' . $stamp;
$pHero = 'p-hero-' . $stamp;
$mkEntry((string) $posts['id'], $eHero, 'hero-home', ['title' => 'Hero Home', 'body' => '<p>本体</p>']);
$mkEntry((string) $posts['id'], $ePlain, 'plain', ['title' => '普通文章', 'body' => '<p>x</p>']);
$mkEntry((string) $pages['id'], $pHero, 'hero-home', ['title' => 'Hero Home 页面', 'body' => '<p>本体</p>']);

$soul = Souls::create($siteId, ['name' => 'FB 受众', 'conditions_json' => ['all' => [['field' => 'language', 'op' => 'starts_with', 'value' => 'es']]]]);
$v1 = Variants::create($siteId, [
    'entry_id' => $eHero, 'collection_id' => (string) $posts['id'], 'target' => 'entry',
    'name' => 'FB 版 Hero', 'soul_id' => (string) $soul['id'], 'payload_json' => ['body' => '<p>变体</p>'],
    'conditions_json' => ['all' => []], 'priority' => 200, 'status' => 'active',
]);
$v2 = Variants::create($siteId, [
    'entry_id' => $eHero, 'collection_id' => (string) $posts['id'], 'target' => 'block', 'target_ref' => 'hero',
    'name' => '区块变体', 'soul_id' => (string) $soul['id'], 'payload_json' => ['body' => '<p>块</p>'],
    'conditions_json' => ['all' => []], 'priority' => 100, 'status' => 'paused',
]);
$v3 = Variants::create($siteId, [
    'entry_id' => $eHero, 'collection_id' => (string) $posts['id'], 'target' => 'entry',
    'name' => '无组变体', 'soul_id' => null, 'payload_json' => ['body' => '<p>无组</p>'],
    'conditions_json' => ['all' => []], 'priority' => 50, 'status' => 'active',
]);
$pv = Variants::create($siteId, [
    'entry_id' => $pHero, 'collection_id' => (string) $pages['id'], 'target' => 'entry',
    'name' => '页面变体', 'soul_id' => (string) $soul['id'], 'payload_json' => ['body' => '<p>页面变体</p>'],
    'conditions_json' => ['all' => []], 'priority' => 100, 'status' => 'active',
]);

/* ---------- 文章列表 ---------- */
$page = http2('GET', $base . '/admin/s/' . $slug . '/posts', $host);
ok('文章列表可访问', $page['status'] === 200, 'status=' . $page['status']);
ok('有变体显示「变体 3 ▾」', str_contains($page['body'], 'data-ev-toggle="ev-' . $eHero . '"') && str_contains($page['body'], '变体 3 ▾'));
ok('变体行默认 hidden', (bool) preg_match('#<tr id="ev-' . preg_quote($eHero, '#') . '" hidden>#', $page['body']));
ok('按受众条件组分组', str_contains($page['body'], '受众条件组 <span class="mono">FB 受众</span>') && str_contains($page['body'], '（无）'));
ok('组内列出变体名', str_contains($page['body'], 'FB 版 Hero') && str_contains($page['body'], '区块变体') && str_contains($page['body'], '无组变体'));
ok('组内可打开变体页', str_contains($page['body'], '/entries/' . $eHero . '/variants'));
ok('区块变体可内联编辑', str_contains($page['body'], '/entries/' . $eHero . '/blocks/variants/' . (string) $v2['id'] . '/edit'));
ok('无变体条目显示配变体', str_contains($page['body'], '配变体'));
ok('文章列表 colspan=6', str_contains($page['body'], 'colspan="6"'));

/* ---------- 页面列表 ---------- */
$pp = http2('GET', $base . '/admin/s/' . $slug . '/pages', $host);
ok('页面列表可访问', $pp['status'] === 200, 'status=' . $pp['status']);
ok('页面列表也有变体按钮', str_contains($pp['body'], 'data-ev-toggle="ev-' . $pHero . '"'));
ok('页面列表 colspan=7（含父页面列）', str_contains($pp['body'], 'colspan="7"'));
ok('页面变体分组可见', str_contains($pp['body'], '页面变体'));

/* ---------- 内联启停 ---------- */
if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $page['body'], $m)) {
    fwrite(STDOUT, "FAIL  取不到 CSRF\n");
    exit(1);
}
$csrf = $m[1];
$tog = http2('POST', $base . '/admin/s/' . $slug . '/variants/' . (string) $v1['id'] . '/toggle', $host, http_build_query(['_csrf' => $csrf]));
ok('内联停用返回跳转', in_array($tog['status'], [302, 303], true), 'status=' . $tog['status']);
ok('变体状态已切换', (string) (Variants::get($siteId, (string) $v1['id'])['status'] ?? '') === 'paused');

$del = http2('POST', $base . '/admin/s/' . $slug . '/variants/' . (string) $v3['id'] . '/delete', $host, http_build_query(['_csrf' => $csrf]));
ok('内联删除返回跳转', in_array($del['status'], [302, 303], true), 'status=' . $del['status']);
ok('变体已逻辑删除', Variants::get($siteId, (string) $v3['id']) === null && (string) Db::val('SELECT deleted_at FROM variants WHERE id = ?', [(string) $v3['id']]) !== '');

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
