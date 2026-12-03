<?php
/**
 * 统计回归测试：php tests/analytics_test.php [base_url]
 *
 * 覆盖用户报障「analytics 页面全是 0」的三处根因：
 *   1) 前台渲染真的会写埋点（不依赖前端 JS，/_e 之外服务端也记）
 *   2) analytics_daily 同日同路径多次访问不炸唯一约束（upsert）
 *   3) UV 按「站点 + 天 + 会话」去重，不再等于 PV；analytics_sessions 有唯一索引
 *   4) 机器人流量只进事件表，不进汇总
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
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return ['status' => $status, 'body' => is_string($res) ? $res : ''];
}

/** 造一个上线站点，返回 [siteId, slug, domain, 登录 Cookie] */
function makeSite(string $stamp): array
{
    $ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
    if ($ownerId === '') {
        $ownerId = Str::ulid();
        Db::insert('users', [
            'id' => $ownerId,
            'email' => 'ana-' . $stamp . '@example.test',
            'password_hash' => password_hash('x', PASSWORD_DEFAULT),
            'name' => 'analytics tester',
            'role' => 'owner',
            'status' => 'active',
            'created_at' => Str::now(),
        ]);
    }
    $siteId = Str::ulid();
    $slug = 'ana-' . $stamp;
    $domain = $slug . '.test';
    Db::insert('sites', [
        'id' => $siteId,
        'owner_id' => $ownerId,
        'slug' => $slug,
        'name' => '统计回归站',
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
    $token = Auth::startSession($ownerId);
    return [$siteId, $slug, $domain, 'ac_session=' . $token];
}

function pvOf(string $siteId, string $path): int
{
    return (int) Db::val('SELECT COALESCE(SUM(pv),0) FROM analytics_daily WHERE site_id = ? AND path = ?', [$siteId, $path]);
}

function uvOf(string $siteId): int
{
    return (int) Db::val('SELECT COUNT(*) FROM analytics_sessions WHERE site_id = ?', [$siteId]);
}

$stamp = substr((string) time(), -6) . Str::rand(3);
[$siteId, $slug, $domain, $session] = makeSite($stamp);
$day = gmdate('Y-m-d');

$human = ['Host: ' . $domain, 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0 Safari/537.36'];
$human2 = ['Host: ' . $domain, 'User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) Version/17.4 Safari/605.1.15'];
$bot = ['Host: ' . $domain, 'User-Agent: Googlebot/2.1 (+http://www.google.com/bot.html)'];

echo "== 1. 真实访问会写埋点 ==\n";
$r1 = http2('GET', $base . '/', $human);
ok('首页可访问', $r1['status'] === 200, 'status=' . $r1['status']);
ok('事件表已有本次访问', (int) Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ?', [$siteId]) === 1, 'events=' . Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ?', [$siteId]));
ok('日汇总 PV = 1', pvOf($siteId, '/') === 1, 'pv=' . pvOf($siteId, '/'));
ok('会话 UV = 1', uvOf($siteId) === 1, 'uv=' . uvOf($siteId));

echo "== 2. 同路径二次访问不炸唯一约束（upsert） ==\n";
$r2 = http2('GET', $base . '/', $human);
ok('二次访问仍 200', $r2['status'] === 200, 'status=' . $r2['status']);
ok('日汇总 PV = 2', pvOf($siteId, '/') === 2, 'pv=' . pvOf($siteId, '/'));
ok('同一会话 UV 仍为 1', uvOf($siteId) === 1, 'uv=' . uvOf($siteId));

echo "== 3. 另一个页面：PV 增、UV 不重复计 ==\n";
$otherPath = '/nope-' . $stamp;
http2('GET', $base . $otherPath, $human);
ok('第二页记录到 PV', pvOf($siteId, $otherPath) === 1, 'pv=' . pvOf($siteId, $otherPath));
ok('站点级 UV 仍为 1', uvOf($siteId) === 1, 'uv=' . uvOf($siteId));
ok('PV 合计 3 而 UV 1，说明 UV 不像 PV 那样按页累加', (int) Db::val('SELECT COALESCE(SUM(pv),0) FROM analytics_daily WHERE site_id = ?', [$siteId]) === 3 && uvOf($siteId) === 1);

echo "== 4. 换一个访客 UA：UV 变 2 ==\n";
http2('GET', $base . '/', $human2);
ok('第二个访客 UV +1', uvOf($siteId) === 2, 'uv=' . uvOf($siteId));
ok('同路径 PV 变 3', pvOf($siteId, '/') === 3, 'pv=' . pvOf($siteId, '/'));

echo "== 5. 机器人只进事件表，不进汇总 ==\n";
$pvBefore = pvOf($siteId, '/');
$uvBefore = uvOf($siteId);
http2('GET', $base . '/', $bot);
ok('机器人 PV 不变', pvOf($siteId, '/') === $pvBefore, 'pv=' . pvOf($siteId, '/'));
ok('机器人 UV 不变', uvOf($siteId) === $uvBefore, 'uv=' . uvOf($siteId));
ok('机器人事件被标记 is_bot', (int) Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ? AND is_bot = 1', [$siteId]) === 1, 'bot events=' . Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ? AND is_bot = 1', [$siteId]));

echo "== 6. 静态资源与探针不计入 ==\n";
$pvAssets = pvOf($siteId, '/assets/app.css');
http2('GET', $base . '/assets/app.css', $human);
ok('静态资源不产生统计行', pvOf($siteId, '/assets/app.css') === $pvAssets && $pvAssets === 0, 'pv=' . pvOf($siteId, '/assets/app.css'));

echo "== 7. 后台 analytics 页不再全 0 ==\n";
$expectPv = (int) Db::val('SELECT COALESCE(SUM(pv),0) FROM analytics_daily WHERE site_id = ?', [$siteId]);
$admin = http2('GET', $base . '/admin/s/' . $slug . '/analytics', ['Host: ' . $domain, 'Cookie: ' . $session]);
ok('analytics 页可访问', $admin['status'] === 200, 'status=' . $admin['status']);
ok('analytics 页出现非零 PV', $expectPv > 0 && (bool) preg_match('#\b' . $expectPv . '\b#', $admin['body']), 'expect=' . $expectPv);
$sum = Analytics::summary($siteId, 30);
ok('summary PV 与日汇总一致', (int) ($sum['pv'] ?? 0) === $expectPv, 'pv=' . ($sum['pv'] ?? 'na') . ' expect=' . $expectPv);
ok('summary UV 汇总为 2', (int) ($sum['uv'] ?? 0) === 2, 'uv=' . ($sum['uv'] ?? 'na'));

echo "== 8. UV 唯一索引确实存在 ==\n";
$idx = Db::all("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'analytics_sessions'");
$names = array_map(static fn (array $x): string => (string) $x['name'], $idx);
ok('analytics_sessions 有唯一索引', in_array('ux_analytics_sessions_site_day_session', $names, true), 'idx=' . implode(',', $names));

fwrite(STDOUT, "\nPASS: {$pass}  FAIL: {$fail}\n");
if ($fail > 0) {
    fwrite(STDOUT, "-- 失败明细 --\n");
    foreach ($failures as $f) {
        fwrite(STDOUT, '  * ' . $f . "\n");
    }
}
exit($fail === 0 ? 0 : 1);
