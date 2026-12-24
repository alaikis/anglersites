<?php
/**
 * 编辑页的分身入口 + 内容变体编辑/预览
 * php tests/entry_variant_edit_test.php [base_url]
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
    $headers = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) { $status = (int) $mm[1]; continue; }
        if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $headers[strtolower(trim($k))][] = trim($v); }
    }
    return ['status' => $status, 'body' => is_string($res) ? $res : '', 'headers' => $headers];
}
function httpJson(string $m, string $url, array $h, array $payload): array
{
    $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
    $h[] = 'Content-Type: application/json';
    $h[] = 'Content-Length: ' . strlen($body);
    $opts = ['http' => ['method' => $m, 'header' => implode("\r\n", $h), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'content' => $body]];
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
    'id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '分身编辑站',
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
    ['slug' => 'body', 'label' => '正文', 'type' => 'html', 'required' => 0, 'indexed' => 0],
], '/{slug}');
$entryId = 'e-' . $stamp;
Db::insert('entries', [
    'id' => $entryId, 'site_id' => $siteId, 'collection_id' => (string) $pages['id'], 'slug' => 'p-' . strtolower($stamp),
    'status' => 'published', 'data_json' => json_encode(['title' => '本体标题', 'body' => '<p>本体</p>'], JSON_UNESCAPED_UNICODE),
    'draft_json' => null, 'rev' => 1, 'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => null,
]);
$soul = Souls::create($siteId, ['name' => 'FB 受众', 'conditions_json' => ['all' => [['field' => 'query.fbclid', 'op' => 'exists']]]]);
$v = Variants::create($siteId, [
    'entry_id' => $entryId, 'collection_id' => (string) $pages['id'], 'target' => 'entry',
    'name' => 'FB 分身', 'soul_id' => (string) $soul['id'],
    'payload_json' => ['title' => '分身标题', 'body' => '<p>分身正文</p>'],
    'conditions_json' => ['all' => []], 'priority' => 200, 'status' => 'active',
]);
$session = 'ac_session=' . Auth::startSession($ownerId);
$host = ['Host: ' . $domain, 'Cookie: ' . $session];
$vid = (string) $v['id'];

/* 1. 块编辑器顶栏 */
$ed = http2('GET', $base . '/admin/s/' . $slug . '/entries/' . $entryId, $host);
ok('块编辑器可访问', $ed['status'] === 200, 'status=' . $ed['status']);
ok('顶栏出现「分身 1」入口', str_contains($ed['body'], '分身 1'), '');
ok('顶栏下拉有管理变体入口', str_contains($ed['body'], '/variants'));
ok('顶栏下拉有本体入口', str_contains($ed['body'], '本体（当前）'));
ok('顶栏下拉可直接进分身编辑器', str_contains($ed['body'], '?variant=' . $vid));
ok('顶栏下拉有新建分身', str_contains($ed['body'], '＋ 新建分身'));

/* 2. 基础表单分身卡片 */
$basic = http2('GET', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '?basic=1', $host);
ok('基础表单可访问', $basic['status'] === 200, 'status=' . $basic['status']);
ok('基础表单有分身卡片', str_contains($basic['body'], '分身 / 内容变体（1）'));
ok('卡片有切换/编辑入口', str_contains($basic['body'], '切换 / 编辑'));
ok('卡片有预览入口', str_contains($basic['body'], '/variants/' . $vid . '/preview'));
ok('卡片有「编辑器」入口', str_contains($basic['body'], '?variant=' . $vid));
ok('卡片直达变体字段编辑', str_contains($basic['body'], '/variants/' . $vid . '/edit'));

/* 3. 变体编辑页回填 */
$edit = http2('GET', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/' . $vid . '/edit', $host);
ok('变体编辑页可访问', $edit['status'] === 200, 'status=' . $edit['status']);
ok('回填分身名称', str_contains($edit['body'], 'value="FB 分身"'));
ok('回填分身标题', str_contains($edit['body'], 'value="分身标题"'));
ok('回填分身正文', str_contains($edit['body'], '&lt;p&gt;分身正文&lt;/p&gt;'));
ok('回填受众条件组', str_contains($edit['body'], (string) $soul['id']));
if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $edit['body'], $mm)) {
    fwrite(STDOUT, "FAIL  取不到 CSRF\n");
    exit(1);
}
$csrf = $mm[1];

/* 4. 保存：改名 + 只覆盖 body（title 留空 = 沿用本体） */
$post = http2('POST', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/' . $vid . '/edit', $host, http_build_query([
    '_csrf' => $csrf,
    'name' => 'FB 分身 v2',
    'status' => 'active',
    'priority' => '300',
    'soul_id' => (string) $soul['id'],
    'pv_title' => '',
    'pv_body' => '<p>分身正文 v2</p>',
]));
ok('保存返回跳转', in_array($post['status'], [302, 303], true), 'status=' . $post['status']);
$cur = Variants::get($siteId, $vid);
ok('名称已更新', (string) ($cur['name'] ?? '') === 'FB 分身 v2');
ok('优先级已更新', (int) ($cur['priority'] ?? 0) === 300);
$pl = json_decode((string) ($cur['payload_json'] ?? '{}'), true) ?: [];
ok('留空的 title 不再覆盖', !array_key_exists('title', $pl), json_encode($pl, JSON_UNESCAPED_UNICODE));
ok('body 已更新', (string) ($pl['body'] ?? '') === '<p>分身正文 v2</p>');

/* 5. 预览（走真实渲染通道） */
$pv = http2('GET', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/' . $vid . '/preview', $host);
ok('预览跳转到渲染通道', in_array($pv['status'], [302, 303], true), 'status=' . $pv['status']);
$loc = (string) ($pv['headers']['location'][0] ?? '');
ok('跳转带签名', str_contains($loc, '/preview/') && str_contains($loc, '__pv='), 'loc=' . $loc);
$pv2 = http2('GET', $base . $loc, $host);
ok('预览页可访问', $pv2['status'] === 200, 'status=' . $pv2['status']);
ok('预览页带主题样式', str_contains($pv2['body'], 'app.css') || str_contains($pv2['body'], '<style'));
ok('预览显示分身正文', str_contains($pv2['body'], '分身正文 v2'));
ok('预览条标明分身', str_contains($pv2['body'], '分身预览'));

/* 6. CSRF */
$bad = http2('POST', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/' . $vid . '/edit', $host, http_build_query(['name' => 'x']));
ok('保存需要 CSRF', in_array($bad['status'], [400, 403], true), 'status=' . $bad['status']);

/* 7. 新建分身 */
$basic2 = http2('GET', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '?basic=1', $host);
ok('基础表单有「新建分身」入口', str_contains($basic2['body'], '＋ 新建分身'));
$newPage = http2('GET', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/new', $host);
ok('新建页可访问', $newPage['status'] === 200, 'status=' . $newPage['status']);
ok('新建页标题正确', str_contains($newPage['body'], '新建分身') && str_contains($newPage['body'], '创建分身 →'));
if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $newPage['body'], $m2)) {
    fwrite(STDOUT, "FAIL  新建页取不到 CSRF\n");
    exit(1);
}
$csrf2 = $m2[1];
$create = http2('POST', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/new', $host, http_build_query([
    '_csrf' => $csrf2,
    'name' => '西语分身',
    'status' => 'active',
    'priority' => '150',
    'soul_id' => '',
    'conditions_text' => 'language = es',
    'pv_title' => '西语标题',
    'pv_body' => '<p>西语正文</p>',
]));
ok('创建返回跳转', in_array($create['status'], [302, 303], true), 'status=' . $create['status']);
$all = Variants::listOf($siteId, $entryId);
ok('变体数量 +1', count($all) === 2, 'n=' . count($all));
$created = null;
foreach ($all as $x) { if ((string) $x['name'] === '西语分身') { $created = $x; } }
ok('新分身落库', $created !== null);
ok('新分身按条件命中（无受众组）', $created !== null && str_contains((string) $created['conditions_json'], 'es'));
ok('新分身内容已保存', $created !== null && str_contains((string) $created['payload_json'], '西语正文'));

$missingName = http2('POST', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/new', $host, http_build_query([
    '_csrf' => $csrf2, 'name' => '', 'pv_body' => '<p>x</p>',
]));
ok('空名称被拒（跳回新建页）', in_array($missingName['status'], [302, 303], true));
ok('空名称没有建出变体', count(Variants::listOf($siteId, $entryId)) === 2);
$noCsrf = http2('POST', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/new', $host, http_build_query(['name' => 'x']));
ok('创建需要 CSRF', in_array($noCsrf['status'], [400, 403], true), 'status=' . $noCsrf['status']);

/* 8. 编辑器以分身身份打开 / 保存 */
$edv = http2('GET', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '?variant=' . $vid, $host);
ok('分身编辑器可访问', $edv['status'] === 200, 'status=' . $edv['status']);
ok('标题是「编辑分身」', str_contains($edv['body'], '编辑分身'));
ok('保存指向变体 blocks', str_contains($edv['body'], '/variants/' . $vid . '/blocks'));
ok('画布带分身内容', str_contains($edv['body'], '分身正文 v2'));
ok('顶栏标明正在编辑分身', str_contains($edv['body'], '分身：FB 分身 v2'));
ok('顶栏有回到本体', str_contains($edv['body'], '回到本体'));
$css = (string) file_get_contents($root . '/public/assets/elementor.css');
ok('顶栏有独立层叠上下文（下拉不被画布盖住）', str_contains($css, '.el-topbar { position: relative; z-index: 60; }') && str_contains($css, '.el-topbar details[open] > div { z-index: 90; }'));
$save = httpJson('POST', $base . '/admin/s/' . $slug . '/entries/' . $entryId . '/variants/' . $vid . '/blocks', $host, [
    '_csrf' => $csrf,
    '_rev' => 0,
    'blocks' => [['id' => 'blk_1', 'type' => 'html', 'data' => ['html' => '<p>编辑器改</p>']]],
]);
ok('编辑器保存返回 JSON', $save['status'] === 200 && str_contains($save['body'], '"ok":true'), 'status=' . $save['status'] . ' body=' . substr($save['body'], 0, 160));
$after = Variants::get($siteId, $vid);
$ap = json_decode((string) ($after['payload_json'] ?? '{}'), true) ?: [];
ok('保存写回变体 body', str_contains((string) ($ap['body'] ?? ''), '编辑器改'));
ok('保存写回 _blocks', is_array($ap['_blocks'] ?? null) && count($ap['_blocks']) === 1);
$originAfter = Entries::get($siteId, $entryId);
ok('本体未被分身编辑器改动', str_contains((string) ($originAfter['data']['body'] ?? ''), '本体'));
fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
