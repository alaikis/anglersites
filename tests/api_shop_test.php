<?php
/**
 * 商城 REST API + Webhook 单元测试：php tests/api_shop_test.php [base_url]
 * 覆盖：静态契约（路由注册 + scope + 无 shop:* scope）、live 调用
 *       （401 无 token、商品/订单只读、无状态加购+下单、MCP 下单、webhook 事件订阅）。
 * 需要运行服务器：php -S 127.0.0.1:8100 -t public public/index.php
 * 退出码 0 全通过。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Migrator'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require_once $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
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
    $failures[] = $name . ($detail !== '' ? " | {$detail}" : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? "  {$detail}" : '') . "\n");
}

function http(string $method, string $path, array $headers = [], ?string $body = null): array
{
    global $base;
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 15,
    ]]);
    $resp = @file_get_contents($base . $path, false, $ctx);
    $code = 0;
    $respHeaders = '';
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $code = (int) $m[1];
        } elseif (strpos($h, ':') !== false) {
            $respHeaders .= $h . "\n";
        }
    }
    $resp = $resp === false ? '' : (string) $resp;
    $j = json_decode($resp, true);
    return ['status' => $code, 'body' => $resp, 'json' => $j, 'headers' => $respHeaders];
}

// ---- 静态契约 ----
$indexSrc = (string) file_get_contents($root . '/public/index.php');
ok('REST 路由：/api/v1/shop/products 已注册', str_contains($indexSrc, "get('/api/v1/shop/products', [Api::class, 'shopProducts'])"));
ok('REST 路由：/api/v1/shop/checkout 已注册', str_contains($indexSrc, "post('/api/v1/shop/checkout', [Api::class, 'shopCheckout'])"));
ok('REST 路由：orders/lookup 先于 {id} 注册', str_contains($indexSrc, "get('/api/v1/shop/orders/lookup', [Api::class, 'shopOrderLookup'])"));
$authSrc = (string) file_get_contents($root . '/app/Auth.php');
ok('未新增 shop:* scope（复用 site:read/write）', !str_contains($authSrc, "'shop:read'") && str_contains($authSrc, "'site:read'") && str_contains($authSrc, "'site:write'"));
$apiSrc = (string) file_get_contents($root . '/app/Controllers/Api.php');
ok('Api::shopCheckout 用 site:write + Audit', str_contains($apiSrc, "auth('site:write')") && str_contains($apiSrc, "Audit::log('shop.checkout'"));

// ---- live：构造站点 + 商品 + PAT ----
$stamp = date('His') . substr((string) random_int(1000, 9999), 0, 2);
$slug = 'apishop-' . $stamp;
$userId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($userId === '') {
    $userId = Str::ulid();
    Db::insert('users', ['id' => $userId, 'email' => 'apishop-' . $stamp . '@example.test', 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'api shop tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now()]);
}
$siteId = Str::ulid();
Db::insert('sites', [
    'id' => $siteId, 'owner_id' => $userId, 'slug' => $slug, 'name' => 'API Shop 测试',
    'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576,
    'rating' => 'general', 'deployment_mode' => 'saas_shared', 'geo_mode' => 'off',
    'created_at' => Str::now(), 'updated_at' => Str::now(),
]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $userId, 'role' => 'owner', 'created_at' => Str::now()]);

require_once $root . '/app/Shop.php';
$p = Shop::create($siteId, ['name' => 'API 商品', 'price_cents' => '1500', 'sku' => 'api-1', 'stock' => '5', 'enabled' => '1']);
ok('测试商品已建', (string) ($p['id'] ?? '') !== '');

$pat = 'ac_pat_' . Str::rand(24);
Db::insert('api_tokens', ['id' => Str::shortuuid(), 'user_id' => $userId, 'site_id' => $siteId, 'name' => 'api-shop-test', 'token_hash' => hash('sha256', $pat), 'scopes_json' => json_encode(['site:read', 'site:write']), 'created_at' => Str::now()]);
$auth = ['Authorization: Bearer ' . $pat];
$domain = 'localhost';

// 401 无 token
$r = http('GET', '/api/v1/shop/products');
ok('无 token 401', $r['status'] === 401 && (string) ($r['json']['code'] ?? '') === 'UNAUTHENTICATED', 'status=' . $r['status']);

// 商品列表
$r = http('GET', '/api/v1/shop/products', $auth);
ok('GET 商品列表 200', $r['status'] === 200 && is_array($r['json']['products'] ?? null) && count($r['json']['products']) >= 1, 'status=' . $r['status']);
$firstPid = (string) ($r['json']['products'][0]['id'] ?? '');
ok('商品含价格分字段', isset($r['json']['products'][0]['price_cents']) && (int) $r['json']['products'][0]['price_cents'] === 1500, json_encode($r['json']['products'][0] ?? null));

// 商品详情（slug）
$r = http('GET', '/api/v1/shop/products/' . rawurlencode((string) $p['slug']), $auth);
ok('GET 商品详情（slug）', $r['status'] === 200 && (string) ($r['json']['product']['slug'] ?? '') === (string) $p['slug'], 'status=' . $r['status']);

// 无状态加购 + 下单
$r = http('POST', '/api/v1/shop/cart', array_merge($auth, ['Content-Type: application/json']), json_encode(['product_id' => (string) $p['id'], 'qty' => 1]));
$cartId = (string) ($r['json']['cart']['id'] ?? '');
ok('POST 加购 200 返回 cart_id', $r['status'] === 200 && $cartId !== '', 'status=' . $r['status'] . ' cart=' . $cartId);
$r = http('POST', '/api/v1/shop/checkout', array_merge($auth, ['Content-Type: application/json']), json_encode(['cart_id' => $cartId, 'name' => 'API 买家', 'email' => 'api-buyer-' . $stamp . '@example.test']));
ok('POST 下单 201', $r['status'] === 201 && str_starts_with((string) ($r['json']['order']['order_no'] ?? ''), 'SO'), 'status=' . $r['status'] . ' ' . substr($r['body'], 0, 120));
$orderNo = (string) ($r['json']['order']['order_no'] ?? '');
$buyerEmail = 'api-buyer-' . $stamp . '@example.test';

// 订单列表 + 详情
$r = http('GET', '/api/v1/shop/orders', $auth);
ok('GET 订单列表 200', $r['status'] === 200 && (int) ($r['json']['count'] ?? 0) >= 1, 'status=' . $r['status']);
$r = http('GET', '/api/v1/shop/orders/' . rawurlencode($orderNo), $auth);
ok('GET 订单详情（order_no）', $r['status'] === 200 && (string) ($r['json']['order']['order_no'] ?? '') === $orderNo, 'status=' . $r['status']);

// 订单查询（订单号 + 邮箱）
$r = http('GET', '/api/v1/shop/orders/lookup?order_no=' . rawurlencode($orderNo) . '&email=' . rawurlencode($buyerEmail), $auth);
ok('GET 订单查询（订单号+邮箱）', $r['status'] === 200 && (string) ($r['json']['order']['order_no'] ?? '') === $orderNo, 'status=' . $r['status']);
$r = http('GET', '/api/v1/shop/orders/lookup?order_no=' . rawurlencode($orderNo) . '&email=' . rawurlencode('wrong@example.test'), $auth);
ok('订单查询邮箱不匹配 404', $r['status'] === 404, 'status=' . $r['status']);

// 403 缺 scope：只读 token 调下单
$roPat = 'ac_pat_' . Str::rand(24);
Db::insert('api_tokens', ['id' => Str::shortuuid(), 'user_id' => $userId, 'site_id' => $siteId, 'name' => 'api-shop-ro', 'token_hash' => hash('sha256', $roPat), 'scopes_json' => json_encode(['site:read']), 'created_at' => Str::now()]);
$r = http('POST', '/api/v1/shop/checkout', ['Authorization: Bearer ' . $roPat, 'Content-Type: application/json'], json_encode(['cart_id' => $cartId, 'name' => 'X']));
ok('只读 scope 下单 403', $r['status'] === 403 && (string) ($r['json']['code'] ?? '') === 'INSUFFICIENT_SCOPE', 'status=' . $r['status']);

// ---- Webhook：订阅商城事件 + 测试投递 ----
require_once $root . '/app/Notifications.php';
$hookCalls = [];
Notifications::setTransport([
    'http' => function (string $url, string $body, array $headers, int $timeout) use (&$hookCalls): array {
        $hookCalls[] = ['url' => $url, 'body' => $body, 'headers' => $headers];
        return [200, '{"ok":true}'];
    },
]);
$ch = Notifications::createChannel($siteId, [
    'kind' => 'webhook',
    'name' => '商城 Webhook',
    'config' => ['url' => 'https://hook.test/shop', 'secret' => 'shop-secret'],
    'events' => ['shop.order.created', 'shop.order.shipped', 'shop.order.refunded'],
]);
ok('webhook 渠道创建（订阅商城事件）', ($ch['kind'] ?? '') === 'webhook' && in_array('shop.order.shipped', (array) ($ch['events'] ?? []), true), json_encode($ch['events'] ?? null));
$hookCalls = [];
$notifyResults = Notifications::dispatch($siteId, 'shop.order.shipped', ['order' => ['order_no' => $orderNo, 'buyer_email' => $buyerEmail, 'tracking' => 'SF999', 'total_cents' => 1500, 'currency' => 'CNY']]);
ok('发货事件出站投递 1 条', count($notifyResults) === 1 && $notifyResults[0]['status'] === 'sent', json_encode($notifyResults));
$lastHook = end($hookCalls);
$hookBody = (string) ($lastHook['body'] ?? '');
ok('Webhook body 含 event + order_no', str_contains($hookBody, '"shop.order.shipped"') && str_contains($hookBody, $orderNo), $hookBody);
$hasSig = false;
foreach ((array) ($lastHook['headers'] ?? []) as $h) {
    if (stripos((string) $h, 'X-Notify-Signature:') === 0) {
        $hasSig = true;
    }
}
ok('Webhook 带 HMAC 签名头', $hasSig);
Notifications::setTransport(null);

// ---- MCP：shop_cart_add + shop_checkout ----
$mcpUrl = $base . '/mcp?site=' . rawurlencode($slug);
$mcpAuth = ['Authorization: Bearer ' . $pat, 'Content-Type: application/json', 'Host: ' . $domain];
$mcpTool = function (string $name, array $args) use ($mcpUrl, $mcpAuth, $slug): array {
    $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]);
    $r = http('POST', '/mcp?site=' . rawurlencode($slug), $mcpAuth, $payload);
    $sc = $r['json']['result']['structuredContent'] ?? ($r['json']['result'] ?? null);
    return is_array($sc) ? $sc : [];
};
$mc = $mcpTool('shop_cart_add', ['product_id' => (string) $p['id'], 'qty' => 2]);
$mcpCart = (string) ($mc['cart']['cart_id'] ?? '');
ok('MCP shop_cart_add 返回 cart_id', $mcpCart !== '', json_encode($mc));
$mc = $mcpTool('shop_checkout', ['cart_id' => $mcpCart, 'name' => 'MCP 买家', 'email' => 'mcp-buyer-' . $stamp . '@example.test']);
ok('MCP shop_checkout 返回订单', ($mc['ok'] ?? false) === true && str_starts_with((string) ($mc['order']['order_no'] ?? ''), 'SO'), json_encode($mc['order'] ?? null));

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  x {$f}\n");
    }
    exit(1);
}
exit(0);
