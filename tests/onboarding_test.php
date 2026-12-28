<?php
/**
 * 新建站点入口回归测试：php tests/onboarding_test.php [base_url]
 *
 * 覆盖：
 *   1) 未登录访问 /onboarding 跳登录
 *   2) 已有站点用户 GET /onboarding 200 建站表单（不再 302 回首个站点）
 *   3) POST /onboarding 创建新站并 302 到新站后台，新站进入站点切换菜单
 *   4) 空站点名 302 回 /onboarding?err=，不新建站点
 *   5) 无站点用户页面不显示「返回后台」链接
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Compliance.php';
require $root . '/app/Repo.php';
require $root . '/app/Auth.php';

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

/**
 * @return array{status:int,headers:array<string,array<int,string>>,body:string}
 */
function http2(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $h = $headers;
    if ($body !== null) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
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

function header1(array $res, string $name): string
{
    return (string) ($res['headers'][strtolower($name)][0] ?? '');
}

function makeUser(string $stamp, string $tag): string
{
    $id = Str::ulid();
    Db::insert('users', [
        'id' => $id,
        'email' => 'onboard-' . $tag . '-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'onboard tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
    return $id;
}

$stamp = substr((string) time(), -6) . Str::rand(3);

// 1) 未登录访问被拦截
$anon = http2('GET', $base . '/onboarding');
ok('未登录访问 /onboarding 跳登录', in_array($anon['status'], [302, 303], true) && str_contains(header1($anon, 'location'), '/login'), 'status=' . $anon['status']);

// 2) 已有站点用户
$ownerId = makeUser($stamp, 'has');
$first = Sites::create($ownerId, 'first-' . $stamp);
$session = 'ac_session=' . Auth::startSession($ownerId);

$get = http2('GET', $base . '/onboarding', ['Cookie: ' . $session]);
ok('已有站点用户 GET /onboarding 200', $get['status'] === 200, 'status=' . $get['status'] . ' loc=' . header1($get, 'location'));
ok('页面含建站表单', str_contains($get['body'], 'action="/onboarding"') && str_contains($get['body'], 'name="site_name"'));
ok('页面含返回后台链接', str_contains($get['body'], '返回后台'));
preg_match('/name="_csrf" value="([^"]+)"/', $get['body'], $m);
$csrf = (string) ($m[1] ?? '');
ok('页面下发 CSRF 令牌', $csrf !== '');

$newName = 'second-' . $stamp;
$post = http2('POST', $base . '/onboarding', ['Cookie: ' . $session], http_build_query(['_csrf' => $csrf, 'site_name' => $newName]));
ok('POST /onboarding 303 (PRG 重定向)', in_array($post['status'], [302, 303], true), 'status=' . $post['status'] . ' body=' . substr(strip_tags($post['body']), 0, 160));
$loc = header1($post, 'location');
ok('跳转到新站后台 /admin/s/...', str_starts_with($loc, '/admin/s/'), 'loc=' . $loc);
$newSlug = rawurldecode(substr($loc, strlen('/admin/s/')));
$newSite = Db::one('SELECT * FROM sites WHERE slug = ? AND deleted_at IS NULL', [$newSlug]);
ok('新站已创建', (bool) $newSite && (string) ($newSite['name'] ?? '') === $newName, 'slug=' . $newSlug);
ok('原站保留', (bool) Db::one('SELECT id FROM sites WHERE id = ?', [$first['id']]));
$count = (int) Db::val('SELECT COUNT(*) FROM site_members WHERE user_id = ?', [$ownerId]);
ok('用户已有两个站点成员关系', $count === 2, 'count=' . $count);

$admin = http2('GET', $base . '/admin/s/' . rawurlencode((string) $first['slug']), ['Cookie: ' . $session]);
ok('站点切换菜单出现新站', $admin['status'] === 200 && str_contains($admin['body'], $newName), 'status=' . $admin['status']);

$empty = http2('POST', $base . '/onboarding', ['Cookie: ' . $session], http_build_query(['_csrf' => $csrf, 'site_name' => '   ']));
ok('空站点名 302 回带 err', in_array($empty['status'], [302, 303], true) && str_contains(header1($empty, 'location'), '/onboarding?err='), 'status=' . $empty['status'] . ' loc=' . header1($empty, 'location'));
$countAfter = (int) Db::val('SELECT COUNT(*) FROM site_members WHERE user_id = ?', [$ownerId]);
ok('空站点名不创建新站', $countAfter === 2, 'count=' . $countAfter);

// 3) 无站点用户
$noSiteId = makeUser($stamp, 'empty');
$noSiteSession = 'ac_session=' . Auth::startSession($noSiteId);
$get2 = http2('GET', $base . '/onboarding', ['Cookie: ' . $noSiteSession]);
ok('无站点用户 GET /onboarding 200 表单', $get2['status'] === 200 && str_contains($get2['body'], 'name="site_name"'), 'status=' . $get2['status']);
ok('无站点用户不显示返回后台链接', !str_contains($get2['body'], '返回后台'));

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  - {$f}\n");
    }
    exit(1);
}
exit(0);
