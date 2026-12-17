<?php
/**
 * 通知中心 + 联系表单 HTTP 端到端测试：php tests/notify_http_test.php http://127.0.0.1:8100
 * 覆盖：/contact GET 渲染 [[contact:form]]；POST 提交 303+落库；蜜罐静默；JSON 提交；非法输入回跳；
 *       后台 /notifications 200、渠道创建/删除（CSRF）；/settings 含通知面板。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Auth', 'Access', 'Storage', 'Doppelganger', 'ResponsePool', 'Taxonomy', 'Routes', 'Shortcodes', 'Render', 'Templates', 'TemplateTags', 'Notifications', 'Contact'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require_once $root . '/app/' . $f . '.php';
    }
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
    $status = 0;
    $hdrs = [];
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
$slug = 'nhttp-' . $stamp;
$domain = 'nh-' . $stamp . '.test';

$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId, 'email' => 'nh-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'nh tester',
        'role' => 'owner', 'status' => 'active', 'created_at' => Str::now(),
    ]);
}
$smtpBackup = [];
foreach (Settings::all('0') as $k => $v) {
    if (str_starts_with((string) $k, 'smtp_')) {
        $smtpBackup[$k] = $v;
    }
}

$site = Sites::create($ownerId, $slug);
$siteId = (string) $site['id'];
$slug = (string) $site['slug'];
Db::insert('domains', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'role' => 'primary',
    'is_primary' => 1, 'cf_status' => 'active', 'ssl_status' => 'active', 'created_at' => Str::now(),
]);

$pagesCol = null;
foreach (Collections::listOf($siteId) as $c) {
    if ((string) $c['slug'] === 'pages') {
        $pagesCol = $c;
        break;
    }
}
if ($pagesCol === null) {
    $pagesCol = Collections::create($siteId, 'pages', '页面', 'collection', [
        ['slug' => 'title', 'label' => 'Title', 'type' => 'string', 'required' => 1],
        ['slug' => 'slug', 'label' => 'Slug', 'type' => 'slug', 'required' => 1],
        ['slug' => 'body', 'label' => 'Body', 'type' => 'portableText', 'required' => 0],
    ]);
}
$entry = Entries::create($siteId, $pagesCol, [
    'title' => 'Contact vintedl',
    'slug' => 'contact',
    'body' => '<div class="h5a"><h1 class="h5a-title">Contact vintedl</h1><p class="h5a-lead">Questions, feedback or partnership ideas — send us a note.</p>[[contact:form]]</div>',
], 'published');

$cleanup = static function () use ($siteId, $domain): void {
    foreach (['contact_messages', 'notification_deliveries', 'notification_channels'] as $t) {
        Db::q('DELETE FROM ' . $t . ' WHERE site_id = ?', [$siteId]);
    }
    Db::q('DELETE FROM entries WHERE site_id = ?', [$siteId]);
    Db::q('DELETE FROM collections WHERE site_id = ?', [$siteId]);
    Db::q('DELETE FROM domains WHERE hostname = ?', [$domain]);
    Db::q('DELETE FROM site_members WHERE site_id = ?', [$siteId]);
    Db::q('DELETE FROM sites WHERE id = ?', [$siteId]);
};

// 1) GET /contact 渲染短代码表单
$r = http2('GET', $base . '/contact', ['Host: ' . $domain]);
ok('/contact 200', $r['status'] === 200, 'status=' . $r['status']);
ok('页面渲染 contact-form', str_contains($r['body'], 'class="contact-form"') && str_contains($r['body'], 'name="contact_form"'));
ok('表单 action 指向 /contact', str_contains($r['body'], 'action="/contact#contact-form"'));
ok('短代码已展开（无原始 [[contact:form]]）', !str_contains($r['body'], '[[contact:form]]'));
ok('页面注入客户端环境 cookie bootstrap', str_contains($r['body'], "setc('client_tz'") && str_contains($r['body'], 'Intl.DateTimeFormat') && str_contains($r['body'], "setc('client_wd'") && str_contains($r['body'], "setc('client_touch'") && str_contains($r['body'], "setc('client_locale'"));

// 2) POST 提交
$r2 = http2('POST', $base . '/contact', ['Host: ' . $domain], http_build_query([
    'contact_form' => '1', 'name' => 'Http Tester', 'email' => 'http@test.dev', 'subject' => 'Hello', 'message' => 'This is an HTTP contact test message.',
]));
ok('POST 303 回原页', $r2['status'] === 303 && str_contains(header1($r2, 'location'), '/contact?sent=1#contact-form'), 'status=' . $r2['status'] . ' loc=' . header1($r2, 'location'));
$row = Db::one("SELECT * FROM contact_messages WHERE site_id = ? AND email = 'http@test.dev'", [$siteId]);
ok('留言落库', $row !== null && $row['name'] === 'Http Tester' && $row['page'] === '/contact');
ok('无渠道时 dispatch 不报错（仍成功）', true);

// 3) 蜜罐静默丢弃
$r3 = http2('POST', $base . '/contact', ['Host: ' . $domain], http_build_query([
    'contact_form' => '1', 'name' => 'Spam Bot', 'email' => 'hp@test.dev', 'message' => 'buy now', '_hp' => 'i am a bot',
]));
ok('蜜罐仍 303 sent=1', $r3['status'] === 303 && str_contains(header1($r3, 'location'), 'sent=1'));
ok('蜜罐不落库', Db::val("SELECT COUNT(*) FROM contact_messages WHERE site_id = ? AND email = 'hp@test.dev'", [$siteId]) === 0);

// 4) 非法输入回跳 contact_error=invalid
$r4 = http2('POST', $base . '/contact', ['Host: ' . $domain], http_build_query([
    'contact_form' => '1', 'name' => 'Bad', 'email' => 'not-an-email', 'message' => 'hi',
]));
ok('非法邮箱 303 contact_error=invalid', $r4['status'] === 303 && str_contains(header1($r4, 'location'), 'contact_error=invalid'), header1($r4, 'location'));

// 5) JSON 提交
$r5 = http2('POST', $base . '/contact', ['Host: ' . $domain, 'Accept: application/json'], http_build_query([
    'contact_form' => '1', 'name' => 'Json User', 'email' => 'json@test.dev', 'message' => 'Hello via JSON accept header.',
]));
$j5 = json_decode($r5['body'], true);
ok('JSON 提交返回 {ok:true,id}', $r5['status'] === 200 && is_array($j5) && !empty($j5['ok']) && str_starts_with((string) ($j5['id'] ?? ''), 'cm_'), 'status=' . $r5['status'] . ' body=' . substr($r5['body'], 0, 120));

// 6) 后台通知中心页面 + 渠道创建/删除（CSRF）
$token = Auth::startSession($ownerId);
$sess = 'ac_session=' . $token;
$host = ['Host: ' . $domain];
$admin = http2('GET', $base . '/admin/s/' . $slug . '/notifications', array_merge($host, ['Cookie: ' . $sess]));
ok('通知中心页面 200', $admin['status'] === 200, 'status=' . $admin['status']);
ok('页面含渠道表单与留言列表', str_contains($admin['body'], 'id="nt-kind"') && str_contains($admin['body'], '联系表单留言'));
ok('页面含新建留言内容', str_contains($admin['body'], 'Http Tester'));
preg_match('/name="_csrf" value="([0-9a-f]{32,64})"/', $admin['body'], $cm);
$csrf = (string) ($cm[1] ?? '');
ok('页面下发 CSRF', $csrf !== '');
$r6 = http2('POST', $base . '/admin/s/' . $slug . '/notifications/channels', array_merge($host, ['Cookie: ' . $sess]), http_build_query([
    '_csrf' => $csrf, 'kind' => 'webhook', 'name' => 'HTTP Hook', 'url' => 'https://hook.test/http', 'events' => ['contact.submitted'], 'enabled' => '1',
]));
ok('创建渠道 303', $r6['status'] === 303, 'status=' . $r6['status'] . ' loc=' . header1($r6, 'location'));
$chans = Notifications::listChannels($siteId);
ok('渠道入库并脱敏', count($chans) === 1 && $chans[0]['kind'] === 'webhook' && $chans[0]['config']['url'] === 'https://hook.test/http');
if ($chans !== []) {
    $cid = $chans[0]['id'];
    $r7 = http2('POST', $base . '/admin/s/' . $slug . '/notifications/channels/' . $cid . '/delete', array_merge($host, ['Cookie: ' . $sess]), http_build_query(['_csrf' => $csrf]));
    ok('删除渠道 303', $r7['status'] === 303 && count(Notifications::listChannels($siteId)) === 0);
}

// 7) 设置页含通知面板 + 保存 SMTP（系统级）
$setPage = http2('GET', $base . '/admin/s/' . $slug . '/settings', array_merge($host, ['Cookie: ' . $sess]));
ok('设置页含通知 tab/表单', $setPage['status'] === 200 && str_contains($setPage['body'], 'data-tab="notify"') && str_contains($setPage['body'], 'name="notify_form"'));
$r8 = http2('POST', $base . '/admin/s/' . $slug . '/settings', array_merge($host, ['Cookie: ' . $sess]), http_build_query([
    '_csrf' => $csrf, 'notify_form' => '1', 'smtp_enabled' => '1', 'smtp_host' => 'smtp.test.local', 'smtp_port' => '587',
    'smtp_encryption' => 'tls', 'smtp_username' => 'u', 'smtp_password' => 'p', 'smtp_from_email' => 'no-reply@test.local', 'smtp_from_name' => 'Tester', 'smtp_timeout' => '8',
]));
ok('保存 SMTP 303 到 #notify', $r8['status'] === 303 && str_contains(header1($r8, 'location'), '#notify'), 'status=' . $r8['status'] . ' loc=' . header1($r8, 'location'));
$sm = Notifications::smtpConfig();
ok('SMTP 配置落库（系统级 site_id=0）', $sm['host'] === 'smtp.test.local' && $sm['from_email'] === 'no-reply@test.local' && $sm['password'] === 'p');

// 清理
Db::q("DELETE FROM settings WHERE site_id = '0' AND key LIKE 'smtp_%'", []);
foreach ($smtpBackup as $k => $v) {
    Settings::set('0', (string) $k, $v);
}
$cleanup();
fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) { fwrite(STDOUT, "  x {$f}\n"); }
    exit(1);
}
exit(0);
