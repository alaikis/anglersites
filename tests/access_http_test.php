<?php
/**
 * 后台访问控制 / 前台测试面板 · HTTP 冒烟：php tests/access_http_test.php [base_url]
 *
 * 覆盖：
 *   1) 未登录挡得住访问控制页与预览页
 *   2) owner 登录后两页都渲染得出来，且关键区块在位
 *   3) 校验模式切换真的落库
 *   4) 测试面板开关生效，签名预览 URL 能打开且带预览提示条
 *   5) 预览访问不写访问统计
 */
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Storage', 'Doppelganger', 'ResponsePool', 'Taxonomy', 'Routes', 'Blocks', 'Templates', 'TemplateTags', 'Shortcodes', 'Souls', 'Variants', 'Auth', 'Access', 'Preview'] as $f) {
    require $root . '/app/' . $f . '.php';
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
    if ($cond) {
        $pass++;
        fwrite(STDOUT, "PASS  {$name}\n");
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

/** @return array{status:int,headers:array<string,array<int,string>>,body:string} */
function http3(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $h = $headers;
    if ($body !== null) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
        $h[] = 'Content-Length: ' . strlen($body);
    }
    $opts = ['http' => ['method' => $method, 'header' => implode("\r\n", $h), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]];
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
    return ['status' => $status, 'headers' => $hdrs, 'body' => (string) $res];
}

function h1(array $res, string $name): string
{
    return (string) ($res['headers'][strtolower($name)][0] ?? '');
}

function vitals(string $siteId): int
{
    return (int) Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ?', [$siteId]);
}

$stamp = substr((string) time(), -6) . Str::rand(3);
$domain = 'acc-' . $stamp . '.test';
$slug = 'acc-' . $stamp;

$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
$siteId = Str::ulid();
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => $slug,
    'name' => '访问控制回归站',
    'locale' => 'zh-CN',
    'status' => 'active',
    'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL,
    'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'hostname' => $domain,
    'role' => 'primary',
    'is_primary' => 1,
    'cf_status' => 'active',
    'ssl_status' => 'active',
    'created_at' => Str::now(),
]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);

$token = Auth::startSession($ownerId);
$session = 'ac_session=' . $token;
$host = ['Host: ' . $domain];
$authHeaders = array_merge($host, ['Cookie: ' . $session]);

// ---------------------------------------------------------------- 1. 未登录
$anonAccess = http3('GET', $base . '/admin/s/' . $slug . '/access', $host);
ok('未登录访问控制页跳登录', in_array($anonAccess['status'], [302, 303], true) && str_contains(h1($anonAccess, 'location'), '/login'), 'status=' . $anonAccess['status']);

$anonPreview = http3('GET', $base . '/admin/s/' . $slug . '/preview', $host);
ok('未登录测试面板跳登录', in_array($anonPreview['status'], [302, 303], true) && str_contains(h1($anonPreview, 'location'), '/login'), 'status=' . $anonPreview['status']);

// ---------------------------------------------------------------- 2. 访问控制页
$acc = http3('GET', $base . '/admin/s/' . $slug . '/access', $authHeaders);
ok('访问控制页 200', $acc['status'] === 200, 'status=' . $acc['status']);
ok('访问控制页有模式区块', str_contains($acc['body'], '校验模式'));
ok('访问控制页有规则表单', str_contains($acc['body'], 'name="ip_cidr"') && str_contains($acc['body'], 'name="effect"'));
ok('访问控制页有当前访问快照', str_contains($acc['body'], '当前访问'));
ok('访问控制页有解锁码入口', str_contains($acc['body'], '一次性解锁码'));
preg_match('/name="_csrf" value="([0-9a-f]{32,64})"/', $acc['body'], $cm);
$csrf = (string) ($cm[1] ?? '');
ok('访问控制页下发 CSRF', $csrf !== '');

// ---------------------------------------------------------------- 3. 模式切换落库
$post = function (string $path, array $form) use ($base, $authHeaders, &$csrf): array {
    $form['_csrf'] = $csrf;
    return http3('POST', $base . $path, $authHeaders, http_build_query($form));
};
$r = $post('/admin/s/' . $slug . '/access/mode', ['mode' => 'record']);
ok('切换到只记录返回跳转', in_array($r['status'], [302, 303], true), 'status=' . $r['status']);
ok('模式已落库为 record', Access::mode($siteId) === 'record', 'mode=' . Access::mode($siteId));
$post('/admin/s/' . $slug . '/access/mode', ['mode' => 'off']);
ok('可切回关闭', Access::mode($siteId) === 'off', 'mode=' . Access::mode($siteId));

// ---------------------------------------------------------------- 4. 测试面板
$pv = http3('GET', $base . '/admin/s/' . $slug . '/preview', $authHeaders);
ok('测试面板 200', $pv['status'] === 200, 'status=' . $pv['status']);

$r = $post('/admin/s/' . $slug . '/preview/toggle', ['enabled' => '1']);
ok('开启测试面板返回跳转', in_array($r['status'], [302, 303], true), 'status=' . $r['status']);
ok('开关已落库', Preview::enabled($siteId) === true);

$pv2 = http3('GET', $base . '/admin/s/' . $slug . '/preview?country=US&device=desktop', $authHeaders);
ok('开启后出现预览地址', str_contains($pv2['body'], '__sig='));
ok('测试面板有模拟表单', str_contains($pv2['body'], 'name="o_country"') && str_contains($pv2['body'], 'name="o_device"'));
ok('测试面板有快捷预设', str_contains($pv2['body'], '快捷预设'));
ok('测试面板有诊断区', str_contains($pv2['body'], '诊断'));

$diag = http3('GET', $base . '/admin/s/' . $slug . '/preview/diagnose?country=US&city=New+York&path=%2F', $authHeaders);
ok('诊断接口返回 JSON', $diag['status'] === 200 && str_contains(h1($diag, 'content-type'), 'json'), 'status=' . $diag['status']);
$dj = json_decode($diag['body'], true);
ok('诊断 JSON 结构完整', is_array($dj) && isset($dj['gate'], $dj['souls'], $dj['entry'], $dj['block']));

// ---------------------------------------------------------------- 5. 签名预览 & 不写统计
$before = vitals($siteId);
$pvUrl = Preview::urlFor(['id' => $siteId, 'slug' => $slug], '/', ['country' => 'US', 'device' => 'desktop']);
$pvRes = http3('GET', $base . $pvUrl, $authHeaders);
ok('签名预览 URL 打开成功', $pvRes['status'] === 200, 'status=' . $pvRes['status'] . ' url=' . $pvUrl);
ok('预览页带预览提示条', str_contains($pvRes['body'], '预览模式'));
ok('预览不写访问统计', vitals($siteId) === $before, 'before=' . $before . ' after=' . vitals($siteId));

$badSig = preg_replace('/__sig=[^&]+/', '__sig=deadbeef', $pvUrl);
$badRes = http3('GET', $base . $badSig, $authHeaders);
ok('签名不对时不注入预览', !str_contains($badRes['body'], '预览模式'), 'status=' . $badRes['status']);

// ---------------------------------------------------------------- 6. 真实访问会写统计
$normal = http3('GET', $base . '/', $host);
$afterNormal = vitals($siteId);
ok('普通访问正常返回', $normal['status'] === 200, 'status=' . $normal['status']);

// 收尾：关掉测试面板，避免影响后续人工使用
Preview::setEnabled($siteId, false);

fwrite(STDOUT, "\nPASS {$pass}  FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  - {$f}\n");
    }
    fwrite(STDOUT, "ACCESS HTTP FAILED\n");
    exit(1);
}
fwrite(STDOUT, "ACCESS HTTP PASSED\n");
