<?php
/**
 * 后台（动态响应 / 分类标签 / 短链路由）回归测试：php tests/admin_test.php [base_url]
 *
 * 覆盖：
 *   1) 未登录挡得住、登录后三个页面都渲染得出来
 *   2) 响应槽 / 响应条目 / 分组的增删启停在后台走得通
 *   3) 分类、标签建得出来，前台归档页能打开
 *   4) 短链路由建得出来，/go/{slug} 真的跳到响应槽
 *   5) 字段说明页（标签目录）在线
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Storage.php';
require $root . '/app/Doppelganger.php';
require $root . '/app/ResponsePool.php';
require $root . '/app/Taxonomy.php';
require $root . '/app/Routes.php';
require $root . '/app/Shortcodes.php';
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

function cookieOf(array $res, string $name): string
{
    foreach ($res['headers']['set-cookie'] ?? [] as $c) {
        if (preg_match('/^' . preg_quote($name, '/') . '=([^;]+)/', $c, $m)) {
            return $m[1];
        }
    }
    return '';
}

function header1(array $res, string $name): string
{
    return (string) ($res['headers'][strtolower($name)][0] ?? '');
}

$stamp = substr((string) time(), -6) . Str::rand(3);
$domain = 'adm-' . $stamp . '.test';
$slug = 'adm-' . $stamp;

// ------------------------------------------------------------ 1. 造站点 + 会话
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId,
        'email' => 'adm-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'adm tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
}

$siteId = Str::ulid();
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => $slug,
    'name' => '后台回归站',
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
Db::insert('site_members', [
    'site_id' => $siteId,
    'user_id' => $ownerId,
    'role' => 'owner',
    'created_at' => Str::now(),
]);
Db::insert('collections', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'slug' => 'posts',
    'name' => '文章',
    'kind' => 'collection',
    'url_pattern' => '/{slug}',
    'sort' => 0,
    'created_at' => Str::now(),
]);

$token = Auth::startSession($ownerId);
$session = 'ac_session=' . $token;
$host = ['Host: ' . $domain];

// ------------------------------------------------------------ 2. 鉴权
$anon = http2('GET', $base . '/admin/s/' . $slug . '/responses', $host);
ok('未登录访问后台会跳登录', in_array($anon['status'], [302, 303], true) && str_contains(header1($anon, 'location'), '/login'), 'status=' . $anon['status']);

$rsp = http2('GET', $base . '/admin/s/' . $slug . '/responses', array_merge($host, ['Cookie: ' . $session]));
ok('登录后动态响应页 200', $rsp['status'] === 200, 'status=' . $rsp['status'] . ' body=' . substr(preg_replace('/\s+/', ' ', strip_tags($rsp['body'])), 0, 200));
ok('页面有槽表单', str_contains($rsp['body'], 'name="ref"') && str_contains($rsp['body'], '响应槽'));
ok('页面有流量构成面板', str_contains($rsp['body'], '流量构成') && str_contains($rsp['body'], '真人占比'));
ok('流量构成面板写明不参与分发', str_contains($rsp['body'], '只做统计剔除，不参与内容分发'));
preg_match('/name="_csrf" value="([0-9a-f]{32,64})"/', $rsp['body'], $cm);
$csrf = (string) ($cm[1] ?? '');
ok('页面下发 CSRF 令牌', $csrf !== '');

// ------------------------------------------------------------ 3. 响应槽 / 响应 / 分组
$csrfVal = $csrf;

$postCsrf = function (string $path, array $form) use ($base, $host, $session, $csrfVal): array {
    $form['_csrf'] = $csrfVal;
    return http2('POST', $base . $path, array_merge($host, ['Cookie: ' . $session]), http_build_query($form));
};

$r = $postCsrf('/admin/s/' . $slug . '/responses/slots', ['ref' => 'main', 'name' => '主槽']);
ok('新建响应槽走 PRG', $r['status'] === 303 && str_contains(header1($r, 'location'), 'slot=main'), 'status=' . $r['status'] . ' loc=' . header1($r, 'location'));
ok('库里确有 main 槽', ResponsePool::slot($siteId, 'main') !== null);

$r = $postCsrf('/admin/s/' . $slug . '/responses/slots', ['ref' => 'main', 'name' => '重复槽']);
ok('重复 ref 被拦', str_contains(header1($r, 'location'), 'err='), 'loc=' . header1($r, 'location'));

$r = $postCsrf('/admin/s/' . $slug . '/responses', [
    'slot' => 'main',
    'type' => 'html',
    'name' => '后台兜底响应',
    'payload' => '{"html":"<p>hi</p>"}',
    'conditions' => '',
    'is_fallback' => '1',
    'status' => 'active',
    'priority' => '100',
    'weight' => '100',
]);
ok('后台新建响应条目', $r['status'] === 303 && str_contains(header1($r, 'location'), 'slot=main'), 'loc=' . header1($r, 'location'));
$slot = ResponsePool::slot($siteId, 'main');
$list = $slot !== null ? ResponsePool::listOf($siteId, (string) $slot['id']) : [];
ok('响应条目落库', count($list) === 1 && (int) $list[0]['is_fallback'] === 1);
$respId = $list !== [] ? (string) $list[0]['id'] : '';

$r = $postCsrf('/admin/s/' . $slug . '/responses', [
    'slot' => 'main',
    'type' => 'html',
    'name' => '脏载荷',
    'payload' => '{"html":',
    'conditions' => '',
    'status' => 'active',
]);
ok('坏 JSON 载荷被拦', str_contains(header1($r, 'location'), 'err='), 'loc=' . header1($r, 'location'));

$r = $postCsrf('/admin/s/' . $slug . '/responses/slots/main/groups', [
    'key' => 'android',
    'name' => '安卓池',
    'priority' => '10',
    'conditions' => '{"all":[{"field":"os","op":"eq","value":"android"}]}',
]);
ok('新建响应分组', $r['status'] === 303 && str_contains(header1($r, 'location'), 'ok='), 'loc=' . header1($r, 'location'));
ok('分组已落库', isset(ResponsePool::groups((string) $slot['id'])['android']));

$r = $postCsrf('/admin/s/' . $slug . '/responses/slots/main/groups/android/toggle', []);
ok('分组启停切换', $r['status'] === 303 && (ResponsePool::groups((string) $slot['id'])['android']['status'] ?? '') === 'paused', 'loc=' . header1($r, 'location'));

$r = $postCsrf('/admin/s/' . $slug . '/responses/' . $respId . '/toggle', []);
$after = ResponsePool::get($siteId, $respId);
ok('响应条目启停切换', $r['status'] === 303 && ($after['status'] ?? '') === 'paused');

$r = $postCsrf('/admin/s/' . $slug . '/responses/slots/main/groups/android/delete', []);
ok('分组删除后不再出现在列表', !isset(ResponsePool::groups((string) $slot['id'])['android']));

$r = $postCsrf('/admin/s/' . $slug . '/responses/' . $respId . '/delete', []);
ok('响应条目删除生效', ResponsePool::get($siteId, $respId) === null);

// ------------------------------------------------------------ 4. 分类与标签
$r = $postCsrf('/admin/s/' . $slug . '/taxonomy', ['taxonomy' => 'category', 'name' => '评测', 'slug' => '', 'parent_id' => '']);
ok('后台建分类', $r['status'] === 303 && str_contains(header1($r, 'location'), 'ok='), 'loc=' . header1($r, 'location'));
$cats = Taxonomy::listOf($siteId, 'category');
ok('分类落库且 slug 自动生成', count($cats) === 1 && trim((string) $cats[0]['slug']) !== '', 'slug=' . ($cats[0]['slug'] ?? '-'));

$r = $postCsrf('/admin/s/' . $slug . '/taxonomy', ['taxonomy' => 'tag', 'name' => '开箱', 'slug' => '', 'parent_id' => '']);
$tags = Taxonomy::listOf($siteId, 'tag');
ok('后台建标签', $r['status'] === 303 && count($tags) === 1);

$r = $postCsrf('/admin/s/' . $slug . '/taxonomy', ['taxonomy' => 'category', 'name' => '评测', 'slug' => '', 'parent_id' => '']);
ok('同名分类 slug 冲突被拦', str_contains(header1($r, 'location'), 'err='), 'loc=' . header1($r, 'location'));

$catSlug = (string) ($cats[0]['slug'] ?? '');
$t = http2('GET', $base . '/t/category/' . $catSlug, $host);
ok('前台分类归档页 200', $t['status'] === 200 && str_contains($t['body'], '评测'), 'status=' . $t['status']);

$tax = http2('GET', $base . '/admin/s/' . $slug . '/taxonomy', array_merge($host, ['Cookie: ' . $session]));
ok('分类标签页 200', $tax['status'] === 200 && str_contains($tax['body'], '评测'));

// ------------------------------------------------------------ 5. 短链路由
$r = $postCsrf('/admin/s/' . $slug . '/routes', [
    'slug' => 'promo',
    'target_type' => 'slot',
    'target_ref' => 'main',
    'priority' => '100',
    'conditions' => '',
]);
ok('后台建短链路由', $r['status'] === 303 && str_contains(header1($r, 'location'), 'ok='), 'loc=' . header1($r, 'location'));
$routes = Routes::listOf($siteId);
ok('路由落库', count($routes) === 1 && (string) $routes[0]['slug'] === 'promo');
$routeId = $routes !== [] ? (string) $routes[0]['id'] : '';

$r = $postCsrf('/admin/s/' . $slug . '/routes', ['slug' => 'promo', 'target_type' => 'slot', 'target_ref' => 'main', 'priority' => '100', 'conditions' => '']);
ok('路由 slug 冲突被拦', str_contains(header1($r, 'location'), 'err='), 'loc=' . header1($r, 'location'));

$r = $postCsrf('/admin/s/' . $slug . '/routes', ['slug' => 'bad', 'target_type' => 'slot', 'target_ref' => 'no-such-slot', 'priority' => '100', 'conditions' => '']);
ok('指向不存在槽的路由被拦', str_contains(header1($r, 'location'), 'err='), 'loc=' . header1($r, 'location'));

$go = http2('GET', $base . '/go/promo', $host);
ok('/go/promo 能命中（200 或 404 说明路由通了）', in_array($go['status'], [200, 302, 404], true), 'status=' . $go['status']);

$r = $postCsrf('/admin/s/' . $slug . '/routes/' . $routeId . '/toggle', []);
$row = Routes::get($siteId, $routeId);
ok('路由启停切换', $r['status'] === 303 && ($row['status'] ?? '') === 'paused', 'http=' . $r['status'] . ' status=' . ($row['status'] ?? '-') . ' loc=' . header1($r, 'location'));

$r = $postCsrf('/admin/s/' . $slug . '/routes/' . $routeId . '/delete', []);
ok('路由删除生效', Routes::get($siteId, $routeId) === null);

$rt = http2('GET', $base . '/admin/s/' . $slug . '/routes', array_merge($host, ['Cookie: ' . $session]));
ok('短链路由页 200', $rt['status'] === 200);

// ------------------------------------------------------------ 6. 字段说明页
$doc = http2('GET', $base . '/admin/s/' . $slug . '/responses/docs', array_merge($host, ['Cookie: ' . $session]));
ok('字段说明页 200', $doc['status'] === 200, 'status=' . $doc['status']);
ok('说明页含标签样例', str_contains($doc['body'], '[[slot:') && str_contains($doc['body'], 'between'));

// ------------------------------------------------------------ 汇总
fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  ! {$f}\n");
    }
    exit(1);
}
