<?php
/**
 * 客户账户单元测试：php tests/customer_account_test.php [base_url]
 * 覆盖：注册/登录/登出/会话、我的订单、地址簿、后台客户列表、MCP 客户工具。
 * 需要运行服务器：php -S 127.0.0.1:8100 -t public public/index.php
 * 退出码 0 全通过。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Migrator', 'Auth', 'Shop'] as $f) {
    $p = $root . '/app/' . $f . '.php';
    if ($f === 'Shop') {
        $p = $root . '/app/Shop.php';
    }
    if (is_file($p)) {
        require_once $p;
    }
}
require_once $root . '/app/Controllers/Mcp.php';
Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
Db::init($dbPath);
(new Migrator($root, $dbPath))->run();

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');
$pass = 0;
$fail = 0;
$failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? "  {$d}" : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}

function http(string $method, string $url, array $headers = [], ?string $body = null, string $contentType = 'application/x-www-form-urlencoded'): array
{
    // 用 curl：file_get_contents 无法可靠发送自定义 Host 头（站点按 Host 解析）
    $h = $headers;
    if ($body !== null && $contentType !== '') {
        $h[] = 'Content-Type: ' . $contentType;
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $full = (string) curl_exec($ch);
    $hdrSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $headerPart = substr($full, 0, $hdrSize);
    $bodyOut = substr($full, $hdrSize);
    $cookies = [];
    foreach (explode("\r\n", $headerPart) as $line) {
        if (stripos($line, 'Set-Cookie:') === 0) {
            $cookies[] = trim(substr($line, 11));
        }
    }
    return ['status' => $status, 'body' => $bodyOut, 'headers' => $cookies, 'cookies' => $cookies];
}

// 造站点
$stamp = date('His') . substr((string) random_int(1000, 9999), 0, 2);
$slug = 'custacc-' . $stamp;
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', ['id' => $ownerId, 'email' => 'custacc-' . $stamp . '@example.test', 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'cust tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now()]);
}
$siteId = Str::ulid();
Db::insert('sites', ['id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '客户账户测试', 'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576, 'rating' => 'general', 'deployment_mode' => 'saas_shared', 'geo_mode' => 'off', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);

$domain = 'custacc-' . $stamp . '.test';
Db::insert('domains', ['id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'is_primary' => 1, 'role' => 'primary', 'cf_status' => 'pending', 'ssl_status' => 'pending', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
$host = ['Host: ' . $domain];
$email = 'cust-' . $stamp . '@example.test';
$pwd = 'secret123';
$baseHost = $base;

// 前台注册（直接走领域层，避免 cookie 隔离）
$cu = Shop::registerCustomer($siteId, ['email' => $email, 'password' => $pwd, 'name' => '客户 甲', 'phone' => '13800000000']);
ok('注册返回客户行', (string) ($cu['id'] ?? '') !== '' && (string) $cu['email'] === $email, json_encode($cu));
$dupErr = null;
try { Shop::registerCustomer($siteId, ['email' => strtoupper($email), 'password' => $pwd]); } catch (HttpError $e) { $dupErr = $e; }
ok('同邮箱（大小写不敏感）重复注册被拦', $dupErr instanceof HttpError && $dupErr->errorCode === 'SHOP_CUST_EXISTS');
$weakErr = null;
try { Shop::registerCustomer($siteId, ['email' => 'short-' . $stamp . '@example.test', 'password' => '123']); } catch (HttpError $e) { $weakErr = $e; }
ok('弱密码（<6 位）被拦', $weakErr instanceof HttpError && $weakErr->errorCode === 'SHOP_CUST_PASSWORD_WEAK');

// 登录
$log = Shop::loginCustomer($siteId, $email, $pwd);
ok('登录返回客户摘要', ($log['email'] ?? '') === $email, json_encode($log));
$badErr = null;
try { Shop::loginCustomer($siteId, $email, 'wrongpass'); } catch (HttpError $e) { $badErr = $e; }
ok('错误密码登录被拦', $badErr instanceof HttpError && $badErr->errorCode === 'SHOP_CUST_BAD_CREDENTIALS');

// 我的订单：先建商品 + 下单（cookie 隔离）
$p = Shop::create($siteId, ['name' => '客户账户商品', 'price_cents' => '2000', 'sku' => 'cust-acc-1', 'stock' => '5', 'enabled' => '1']);
unset($_COOKIE['ac_shop_cart']);
Shop::add($siteId, (string) $p['id'], 2);
$ord = Shop::checkout($siteId, ['name' => '客户 甲', 'email' => $email]);
unset($_COOKIE['ac_shop_cart']);
ok('下单成功（关联客户邮箱）', (string) ($ord['id'] ?? '') !== '' && (string) $ord['buyer_email'] === $email, 'order_no=' . (string) ($ord['order_no'] ?? ''));
$my = Shop::myOrders($siteId, $email, 10);
ok('我的订单按邮箱聚合', count($my) === 1 && (string) $my[0]['order_no'] === (string) $ord['order_no'] && isset($my[0]['items']), 'count=' . count($my));
$myOther = Shop::myOrders($siteId, 'nobody@example.test', 10);
ok('他邮箱无订单', $myOther === []);

// 地址簿
$addr1 = Shop::saveAddress($siteId, (string) $cu['id'], ['recipient' => '甲', 'address' => '路 1 号', 'city' => '杭州', 'is_default' => true]);
ok('新增地址（默认）', (string) ($addr1['id'] ?? '') !== '' && (int) $addr1['is_default'] === 1, json_encode($addr1));
$addr2 = Shop::saveAddress($siteId, (string) $cu['id'], ['recipient' => '乙', 'address' => '路 2 号']);
$all = Shop::addresses($siteId, (string) $cu['id']);
ok('地址簿 2 条且默认唯一', count($all) === 2 && count(array_filter($all, static fn(array $a) => (int) $a['is_default'] === 1)) === 1);
$updErr = null;
try { Shop::saveAddress($siteId, (string) $cu['id'], ['recipient' => ''], (string) $addr2['id']); } catch (HttpError $e) { $updErr = $e; }
ok('改地址缺收件人被拦', $updErr instanceof HttpError && $updErr->errorCode === 'SHOP_ADDR_RECIPIENT_REQUIRED');
Shop::deleteAddress($siteId, (string) $cu['id'], (string) $addr2['id']);
ok('删除地址后剩 1 条', count(Shop::addresses($siteId, (string) $cu['id'])) === 1);

// 后台客户列表
$list = Shop::customers($siteId, $email, 50);
ok('客户列表含该客户', count($list) === 1 && (string) $list[0]['email'] === $email, 'count=' . count($list));
$found = Shop::customers($siteId, '客户 甲', 50);
ok('客户列表按姓名搜索', count($found) === 1);

// 登出：无 cookie 时为安全空操作（不断言删行；真实登出走 HTTP POST shop_customer_logout）
Shop::logoutCustomer($siteId);
$tokAfter = Db::val('SELECT COUNT(*) FROM shop_customer_sessions WHERE site_id = ? AND customer_id = ?', [$siteId, (string) $cu['id']]);
ok('logoutCustomer 无 cookie 安全无副作用', (int) $tokAfter === 1, 'after=' . $tokAfter);

// 前台账户页（登录态需 cookie；用领域层构造会话后走 HTTP 取账户页）
$token = Str::rand(32);
Db::insert('shop_customer_sessions', ['id' => Str::shortuuid(), 'site_id' => $siteId, 'customer_id' => (string) $cu['id'], 'token_hash' => hash('sha256', $token), 'ip_hash' => '', 'ua_hash' => '', 'created_at' => Str::now(), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)]);
$cookie = 'Cookie: ac_shop_customer=' . $token;
$r = http('GET', $baseHost . '/account', array_merge($host, [$cookie]));
ok('GET /account 账户页（已登录）', $r['status'] === 200 && str_contains($r['body'], '我的账户') && str_contains($r['body'], $email), 'status=' . $r['status']);
$r = http('GET', $baseHost . '/account/orders', array_merge($host, [$cookie]));
ok('GET /account/orders 我的订单页', $r['status'] === 200 && str_contains($r['body'], '我的订单') && str_contains($r['body'], (string) $ord['order_no']), 'status=' . $r['status']);
$r = http('GET', $baseHost . '/account/addresses', array_merge($host, [$cookie]));
ok('GET /account/addresses 地址簿页', $r['status'] === 200 && str_contains($r['body'], '地址簿'), 'status=' . $r['status']);
$r = http('GET', $baseHost . '/account/login', $host);
ok('GET /account/login 登录页', $r['status'] === 200 && str_contains($r['body'], '登录'), 'status=' . $r['status'] . ' len=' . strlen($r['body']));
$r = http('GET', $baseHost . '/account/register', $host);
ok('GET /account/register 注册页', $r['status'] === 200 && str_contains($r['body'], '注册'), 'status=' . $r['status'] . ' len=' . strlen($r['body']));

// MCP 客户工具
$mcpAuth = [];
$readPat = 'ac_pat_' . Str::rand(24);
Db::insert('api_tokens', ['id' => Str::shortuuid(), 'user_id' => $ownerId, 'site_id' => $siteId, 'name' => 'cust-mcp', 'token_hash' => hash('sha256', $readPat), 'scopes_json' => json_encode(['site:read']), 'created_at' => Str::now()]);
$authHeader = ['Authorization: Bearer ' . $readPat, 'Content-Type: application/json', 'Host: ' . $domain];
$mcpTool = function (string $name, array $args) use ($baseHost, $authHeader, $domain, $slug): array {
    $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]);
    $r = http('POST', $baseHost . '/mcp?site=' . rawurlencode($slug), $authHeader, $payload, 'application/json');
    $j = json_decode($r['body'], true) ?: [];
    return $j['result']['structuredContent'] ?? ($j['result'] ?? []);
};
$mc = $mcpTool('shop_customers_list', ['q' => $email]);
ok('MCP shop_customers_list 命中', ($mc['count'] ?? 0) === 1 && (string) ($mc['customers'][0]['email'] ?? '') === $email, json_encode($mc));
$mc = $mcpTool('shop_customer_addresses', ['customer_id' => (string) $cu['id']]);
ok('MCP shop_customer_addresses 返回地址', isset($mc['addresses']) && count($mc['addresses']) >= 1, json_encode($mc));
$mc = $mcpTool('shop_customer_orders', ['email' => $email]);
ok('MCP shop_customer_orders 返回订单', ($mc['count'] ?? 0) === 1 && (string) ($mc['orders'][0]['order_no'] ?? '') === (string) $ord['order_no'], json_encode($mc));

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) { fwrite(STDOUT, "  x {$f}\n"); }
    exit(1);
}
exit(0);
