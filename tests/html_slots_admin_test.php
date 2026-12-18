<?php
declare(strict_types=1);
/** 条目 HTML 元素化编辑（命名槽位）后台端点 HTTP 测试：php tests/html_slots_admin_test.php [base_url] */
$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $appFile) {
    require_once $appFile;
}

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

function hsRequest(string $method, string $url, array $headers = [], ?array $json = null): array
{
    $h = $headers;
    $body = null;
    if ($json !== null) {
        $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h[] = 'Content-Type: application/json';
        $h[] = 'Accept: application/json';
        $h[] = 'X-Elementor: 1';
        $h[] = 'Content-Length: ' . strlen($body);
    }
    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $h),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ],
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    $hdrs = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            continue;
        }
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))][] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $hdrs, 'body' => is_string($res) ? $res : ''];
}

function hsJson(array $res): array
{
    $d = json_decode($res['body'], true);
    return is_array($d) ? $d : [];
}

/* ---------------- 夹具：站点/成员/会话/集合/条目 ---------------- */
$stamp = substr((string) time(), -6) . Str::rand(3);
$ownerId = Str::ulid();
Db::insert('users', [
    'id' => $ownerId, 'email' => 'slot-' . $stamp . '@example.test',
    'password_hash' => password_hash('x', PASSWORD_BCRYPT), 'name' => 'Slot Tester',
    'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
]);
$siteId = Str::ulid();
$siteSlug = 'slot-' . $stamp;
$domain = $siteSlug . '.test';
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $ownerId, 'slug' => $siteSlug, 'name' => 'Slot 测试站',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL, 'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF, 'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'role' => 'primary',
    'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now(),
]);
Db::insert('site_members', [
    'site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now(),
]);

$token = Auth::startSession($ownerId);
$session = 'ac_session=' . $token;
$sessRow = Db::one('SELECT id FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
$csrf = $sessRow !== null ? hash_hmac('sha256', (string) $sessRow['id'], Auth::secret()) : '';
$hostHeader = 'Host: ' . $domain;
$authJson = array_merge([$hostHeader], ['Cookie: ' . $session, 'X-CSRF-Token: ' . $csrf]);

// 集合（body 为 portableText，可存 HTML 字符串）+ 条目
$col = Collections::create($siteId, 'pages', '页面', 'page', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'text', 'required' => 1, 'indexed' => 1],
    ['slug' => 'slug', 'label' => '路径', 'type' => 'slug', 'required' => 1, 'indexed' => 1],
    ['slug' => 'body', 'label' => '正文', 'type' => 'portableText', 'required' => 0, 'indexed' => 0],
], '/{slug}');
$entry = Entries::create($siteId, $col, [
    'title' => 'Slot Hero', 'slug' => 'slot-hero',
    'body' => '<section class="h5l-hero"><h1 class="h5l-title">原始标题</h1><p class="h5l-lead">原始副标题</p><a class="h5l-btn-primary" href="#get">原始按钮</a></section>',
], 'published');
$entryId = (string) $entry['id'];

/* ---------------- 测试 ---------------- */

// 1. GET 提取槽位
$r = hsRequest('GET', $base . "/admin/s/{$siteSlug}/entries/{$entryId}/slots", $authJson);
$d = hsJson($r);
ok('GET /slots 200', $r['status'] === 200, 'status=' . $r['status'] . ' body=' . substr($r['body'], 0, 200));
ok('GET /slots 返回 slots 数组', isset($d['slots']) && is_array($d['slots']) && $d['slots'] !== '', json_encode($d, JSON_UNESCAPED_UNICODE));
ok('GET /slots 命中 title 槽位', in_array('title', array_column($d['slots'] ?? [], 'key'), true), json_encode(array_column($d['slots'] ?? [], 'key')));
ok('GET /slots 返回 html_anchored 含锚点', str_contains((string) ($d['html_anchored'] ?? ''), 'data-as-slot="title"'));
ok('GET /slots 返回 rev', isset($d['rev']));
$titleSlot = null;
foreach ($d['slots'] ?? [] as $s) {
    if (($s['key'] ?? '') === 'title') {
        $titleSlot = $s;
    }
}
ok('title 槽位 value 为原始标题', ($titleSlot['value'] ?? '') === '原始标题', json_encode($titleSlot, JSON_UNESCAPED_UNICODE));

// 2. POST 保存一个槽位（改 title）
$rev = (int) ($d['rev'] ?? 0);
$r2 = hsRequest('POST', $base . "/admin/s/{$siteSlug}/entries/{$entryId}/slots", $authJson, [
    'values' => ['title' => '新标题ABC'],
    '_rev' => $rev,
]);
$d2 = hsJson($r2);
ok('POST /slots 200', $r2['status'] === 200, 'status=' . $r2['status'] . ' body=' . substr($r2['body'], 0, 200));
ok('POST /slots changed=1', ($d2['changed'] ?? 0) === 1, json_encode($d2, JSON_UNESCAPED_UNICODE));
ok('POST /slots missing 为空', ($d2['missing'] ?? ['?']) === [], json_encode($d2['missing'] ?? []));
ok('POST /slots rev 递增', isset($d2['rev']) && (int) $d2['rev'] > $rev, 'rev=' . ($d2['rev'] ?? 'none'));

// 3. 落库校验：body 已被写回新标题，其余保留
$entry2 = Entries::get($siteId, $entryId);
$bodyNow = (string) (($entry2['draft']['body'] ?? '') !== '' ? ($entry2['draft']['body'] ?? '') : ($entry2['data']['body'] ?? ''));
ok('写回后 body 含新标题', str_contains($bodyNow, '新标题ABC'), $bodyNow);
ok('写回后 body 保留未改的 h5l-lead', str_contains($bodyNow, 'h5l-lead'));
ok('写回后 body 保留未改的 h5l-btn-primary', str_contains($bodyNow, 'h5l-btn-primary'));

// 4. 缺失 key 记 missing 且不写盘
$revNow = (int) $entry2['rev'];
$r3 = hsRequest('POST', $base . "/admin/s/{$siteSlug}/entries/{$entryId}/slots", $authJson, [
    'values' => ['nope' => 'x'],
    '_rev' => $revNow,
]);
$d3 = hsJson($r3);
ok('POST 缺失 key 进 missing', in_array('nope', $d3['missing'] ?? [], true), json_encode($d3, JSON_UNESCAPED_UNICODE));

// 5. 保存并发布：publish=true 时槽位写入草稿并同步发布到线上数据
$entry3 = Entries::get($siteId, $entryId);
$rp = hsRequest('POST', $base . "/admin/s/{$siteSlug}/entries/{$entryId}/slots", $authJson, [
    'values' => ['lead' => '已发布的新副标题'],
    '_rev' => (int) $entry3['rev'],
    'publish' => true,
]);
$dp = hsJson($rp);
ok('POST /slots publish=true 200', $rp['status'] === 200, 'status=' . $rp['status'] . ' body=' . substr($rp['body'], 0, 200));
ok('publish=true 返回 published=true', ($dp['published'] ?? false) === true, json_encode($dp, JSON_UNESCAPED_UNICODE));
$entry4 = Entries::get($siteId, $entryId);
ok('发布后线上 data.body 含新副标题', str_contains((string) ($entry4['data']['body'] ?? ''), '已发布的新副标题'), substr((string) ($entry4['data']['body'] ?? ''), 0, 160));
ok('发布后状态仍为 published 且 rev 递增', ($entry4['status'] ?? '') === 'published' && (int) $entry4['rev'] > (int) $entry3['rev']);

// 6. 默认条目 URL 仍是 Elementor 块编辑器（HTML 模块内做元素化编辑，不改变默认入口）
$rdefault = hsRequest('GET', $base . "/admin/s/{$siteSlug}/entries/{$entryId}", $authJson);
$hdefault = (string) $rdefault['body'];
ok('默认条目 URL 仍是 Elementor 块编辑器', $rdefault['status'] === 200 && str_contains($hdefault, 'id="el-app"') && str_contains($hdefault, '/assets/elementor.js') && !str_contains($hdefault, 'slot-editor-card'), 'status=' . $rdefault['status']);

// 6.2 HTML 模块元素化编辑端点：slots / slots_apply（编辑器内提取元素并应用）
$slotHtml = '<section class="h5l-hero"><h1 class="h5l-title">原始标题</h1><p class="h5l-lead">原始副标题</p><a class="h5l-btn-primary" href="#get">获取应用</a><img class="h5l-x" src="/img/a.jpg" alt="旧图"></section>';
$rs = hsRequest('POST', $base . "/admin/s/{$siteSlug}/elementor/html", $authJson, ['action' => 'slots', 'html' => $slotHtml]);
$ds = hsJson($rs);
$skeys = array_column($ds['slots'] ?? [], 'key');
ok('elementor/html slots 200 提取 title/lead/btn1', $rs['status'] === 200 && in_array('title', $skeys, true) && in_array('lead', $skeys, true) && in_array('btn1', $skeys, true), 'status=' . $rs['status'] . ' body=' . substr($rs['body'], 0, 200));
$anchoredHtml = (string) ($ds['html_anchored'] ?? '');
ok('elementor/html slots 返回 html_anchored 锚点', str_contains($anchoredHtml, 'data-as-slot="title"'));
$ra = hsRequest('POST', $base . "/admin/s/{$siteSlug}/elementor/html", $authJson, [
    'action' => 'slots_apply',
    'html' => $anchoredHtml,
    'values' => ['title' => 'HTML 模块新标题', 'btn1' => ['text' => '新按钮', 'href' => '/dl']],
]);
$da = hsJson($ra);
ok('elementor/html slots_apply 200 changed=2', $ra['status'] === 200 && ($da['changed'] ?? 0) === 2 && ($da['missing'] ?? ['?']) === [], substr($ra['body'], 0, 200));
ok('slots_apply 结果含新文字与链接', str_contains((string) ($da['html'] ?? ''), 'HTML 模块新标题') && str_contains((string) ($da['html'] ?? ''), '新按钮') && str_contains((string) ($da['html'] ?? ''), 'href="/dl"'));

// 7. ?basic=1 页：原始 HTML 正文由元素化编辑接管，隐藏易覆盖的区块正文表单字段
$rbasic = hsRequest('GET', $base . "/admin/s/{$siteSlug}/entries/{$entryId}?basic=1", $authJson);
$hbasic = (string) $rbasic['body'];
ok('?basic=1 含元素化编辑卡片', $rbasic['status'] === 200 && str_contains($hbasic, 'slot-editor-card') && str_contains($hbasic, '/assets/slots.js'), 'status=' . $rbasic['status']);
ok('?basic=1 隐藏原始 HTML 的区块正文编辑器', !str_contains($hbasic, 'data-be-input') && str_contains($hbasic, '元素化编辑'));

// 7. 权限：未登录 401
$r4 = hsRequest('GET', $base . "/admin/s/{$siteSlug}/entries/{$entryId}/slots", [$hostHeader]);
ok('未登录 GET /slots 401', $r4['status'] === 401, 'status=' . $r4['status']);

echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) {
    foreach ($failures as $f) {
        echo "  ✗ {$f}\n";
    }
    exit(1);
}
exit(0);

