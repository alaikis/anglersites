<?php
declare(strict_types=1);
/**
 * MCP entry_slots_extract / entry_slots_apply 测试
 * 用法：php tests/mcp_slots_test.php http://127.0.0.1:8100
 */
$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $appFile) {
    require_once $appFile;
}
require_once $root . '/app/Controllers/Mcp.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $label, bool $cond, string $hint = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  PASS  {$label}\n";
        return;
    }
    $fail++;
    $failures[] = $label . ($hint !== '' ? ' — ' . $hint : '');
    echo "  FAIL  {$label}" . ($hint !== '' ? "  [{$hint}]" : '') . "\n";
}

function mcpSlotsRequest(string $url, string $authHeader, string $method, array $params = [], int $id = 1): array
{
    $body = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $opts = ['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nAccept: application/json\r\nAuthorization: {$authHeader}\r\nContent-Length: " . strlen($body),
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 20,
    ]];
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $d = json_decode(is_string($res) ? $res : '', true);
    return is_array($d) ? $d : ['_raw' => (string) $res];
}

function mcpSlotsTool(string $url, string $authHeader, string $name, array $args = []): array
{
    $resp = mcpSlotsRequest($url, $authHeader, 'tools/call', ['name' => $name, 'arguments' => $args]);
    if (isset($resp['result']['structuredContent']) && is_array($resp['result']['structuredContent'])) {
        return $resp['result']['structuredContent'];
    }
    if (isset($resp['error'])) {
        return ['__error' => (string) ($resp['error']['message'] ?? 'error'), '__data' => $resp['error']['data'] ?? null];
    }
    return ['__raw' => $resp];
}

/* ---------------- 夹具：用户/站点/条目 ---------------- */
$stamp = substr((string) time(), -5) . bin2hex(random_bytes(2));
$userId = Str::ulid();
$email = 'mcpslot-' . $stamp . '@example.test';
$password = 'slot-pass-123';
Db::insert('users', [
    'id' => $userId, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_BCRYPT),
    'name' => 'MCP Slot Tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
]);
$siteId = Str::ulid();
$siteSlug = 'mcpslot-' . $stamp;
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $userId, 'slug' => $siteSlug, 'name' => 'MCP Slot 测试站',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED, 'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $userId, 'role' => 'owner', 'created_at' => Str::now()]);
Db::insert('domains', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $siteSlug . '.test', 'role' => 'primary',
    'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now(),
]);

$col = Collections::create($siteId, 'pages', '页面', 'page', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'text', 'required' => 1, 'indexed' => 1],
    ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
    ['slug' => 'body', 'label' => '正文', 'type' => 'portableText', 'required' => 0, 'indexed' => 0],
], '/{slug}');
$entry = Entries::create($siteId, $col, [
    'title' => 'MCP Slot Hero', 'slug' => 'mcp-slot-hero',
    'body' => '<section class="h5l-hero"><h1 class="h5l-title">MCP 原始标题</h1><a class="h5l-btn-primary" href="#get">按钮</a><span class="h5l-card-1"><span class="h5l-card-price">£9</span></span></section>',
], 'published');
$entryId = (string) $entry['id'];

$mcpUrl = $base . '/mcp?site=' . rawurlencode($siteSlug);
$basic = 'Basic ' . base64_encode($email . ':' . $password);

echo "== 1. tools/list 含 entry_slots_extract / entry_slots_apply ==\n";
$list = mcpSlotsRequest($mcpUrl, $basic, 'tools/list');
$tools = [];
foreach (($list['result']['tools'] ?? []) as $t) { $tools[(string) $t['name']] = $t; }
ok('tools/list 含 entry_slots_extract', isset($tools['entry_slots_extract']));
ok('tools/list 含 entry_slots_apply', isset($tools['entry_slots_apply']));
ok('entry_slots_apply schema 必需 id/values', in_array('id', $tools['entry_slots_apply']['inputSchema']['required'] ?? [], true)
    && in_array('values', $tools['entry_slots_apply']['inputSchema']['required'] ?? [], true)
    && isset($tools['entry_slots_apply']['inputSchema']['properties']['rev']));

echo "\n== 2. entry_slots_extract ==\n";
$ex = mcpSlotsTool($mcpUrl, $basic, 'entry_slots_extract', ['id' => $entryId]);
$keys = array_column($ex['slots'] ?? [], 'key');
ok('extract 返回 slots', in_array('title', $keys, true) && in_array('btn1', $keys, true), json_encode($ex, JSON_UNESCAPED_UNICODE));
$titleVal = '';
foreach (($ex['slots'] ?? []) as $s) { if (($s['key'] ?? '') === 'title') { $titleVal = (string) ($s['value'] ?? ''); } }
ok('extract title 值正确', $titleVal === 'MCP 原始标题', $titleVal);
ok('extract html_anchored 含锚点', str_contains((string) ($ex['html_anchored'] ?? ''), 'data-as-slot="title"'));

echo "\n== 3. entry_slots_apply ==\n";
$cur = Entries::get($siteId, $entryId);
$ap = mcpSlotsTool($mcpUrl, $basic, 'entry_slots_apply', [
    'id' => $entryId,
    'values' => ['title' => 'MCP 新标题', 'btn1' => ['text' => '新按钮', 'href' => '/dl']],
    'rev' => (int) $cur['rev'],
]);
ok('apply 返回 changed=2 missing=[]', ($ap['changed'] ?? 0) === 2 && ($ap['missing'] ?? ['?']) === [], json_encode($ap, JSON_UNESCAPED_UNICODE));
ok('apply 返回新 rev', (int) ($ap['rev'] ?? 0) > (int) $cur['rev']);
$after = Entries::get($siteId, $entryId);
$bodyAfter = (string) (($after['draft']['body'] ?? '') !== '' ? ($after['draft']['body'] ?? '') : ($after['data']['body'] ?? ''));
ok('写回后 body 含新标题与新按钮', str_contains($bodyAfter, 'MCP 新标题') && str_contains($bodyAfter, '新按钮') && str_contains($bodyAfter, 'href="/dl"'), $bodyAfter);
ok('写回后其余 HTML 保留', str_contains($bodyAfter, 'h5l-card-price') && str_contains($bodyAfter, '£9'));

// 旧 rev 冲突
$stale = mcpSlotsTool($mcpUrl, $basic, 'entry_slots_apply', [
    'id' => $entryId,
    'values' => ['title' => 'STALE'],
    'rev' => (int) $cur['rev'],
]);
ok('旧 rev 返回冲突错误', isset($stale['__error']), json_encode($stale, JSON_UNESCAPED_UNICODE));

// 缺失 key
$after2 = Entries::get($siteId, $entryId);
$miss = mcpSlotsTool($mcpUrl, $basic, 'entry_slots_apply', [
    'id' => $entryId,
    'values' => ['nope' => 'x'],
    'rev' => (int) $after2['rev'],
]);
ok('缺失 key 进 missing', in_array('nope', $miss['missing'] ?? [], true), json_encode($miss, JSON_UNESCAPED_UNICODE));

echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) {
    foreach ($failures as $f) { echo "  ✗ {$f}\n"; }
    exit(1);
}
exit(0);
