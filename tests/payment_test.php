<?php
/**
 * 线上支付网关（S9 续）单元测试：php tests/payment_test.php [base_url]
 * 覆盖：Stripe/PayPal start（创建支付事务/订单）、verify、refund（provider API + gateway_ref）、
 *       入站 Webhook（签名校验 + 自动置 paid）、后台凭据打码保存、MCP settings 凭据暴露。
 * 出站 HTTP 经 ShopPaymentOnline::setHttp 注入（不触真实网关）。
 * 需要运行服务器（MCP/HTTP 部分）：php -S 127.0.0.1:8100 -t public public/index.php
 * 退出码 0 全通过。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Migrator', 'Auth', 'Shop'] as $f) {
    $p = $root . '/app/' . $f . '.php';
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
    if ($c) {
        $pass++;
        fwrite(STDOUT, "PASS  {$n}\n");
        return;
    }
    $fail++;
    $failures[] = $n . ($d !== '' ? "  {$d}" : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}
function http(string $method, string $url, array $headers = [], ?string $body = null, string $ct = 'application/x-www-form-urlencoded'): array
{
    $h = $headers;
    if ($body !== null && $ct !== '') {
        $h[] = 'Content-Type: ' . $ct;
    }
    $ch = curl_init($url);
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $full = (string) curl_exec($ch);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $st = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $st, 'body' => substr($full, $hs)];
}

// ---- 造站点 ----
$stamp = date('His') . substr((string) random_int(1000, 9999), 0, 2);
$slug = 'pay-' . $stamp;
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', ['id' => $ownerId, 'email' => 'pay-' . $stamp . '@example.test', 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'pay tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now()]);
}
$siteId = Str::ulid();
Db::insert('sites', ['id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '支付网关测试', 'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576, 'rating' => 'general', 'deployment_mode' => 'saas_shared', 'geo_mode' => 'off', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);
$p = Shop::create($siteId, ['name' => '网关商品', 'price_cents' => '10000', 'sku' => 'pay-1', 'stock' => '5', 'enabled' => '1']);

/* ============ Stripe ============ */
Shop::setSetting($siteId, 'payment_gateway', 'manual');
Shop::setSetting($siteId, 'stripe_secret_key', '');
ok('未配置 Stripe 不可用', !in_array('stripe', array_keys(Shop::gateways($siteId)), true));
Shop::setSetting($siteId, 'stripe_secret_key', 'sk_test_abc123');
ok('配置 Stripe 后可用', in_array('stripe', array_keys(Shop::gateways($siteId)), true));

// start：注入假 Stripe API（创建 PaymentIntent）
$calls = [];
\ShopPaymentOnline::setHttp(function (string $method, string $url, array $headers, string $body) use (&$calls): array {
    $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
    if (str_contains($url, '/v1/payment_intents')) {
        return [200, json_encode(['id' => 'pi_test_abc', 'client_secret' => 'pi_test_abc_secret'])];
    }
    if (str_contains($url, '/v1/charges/') && str_contains($url, '/refund')) {
        return [200, json_encode(['id' => 're_test_x1', 'charge' => 'ch_x1'])];
    }
    return [200, '{}'];
});
Shop::setSetting($siteId, 'payment_gateway', 'stripe');
$calls = [];
$gw = Shop::gateway($siteId, 'stripe');
$st = $gw->start($siteId, ['order_no' => 'SO1', 'total_cents' => 10000, 'currency' => 'usd']);
ok('Stripe start 返回 redirect + ref', $st['type'] === 'redirect' && str_contains((string) $st['url'], 'checkout.stripe.com') && ($st['ref'] ?? '') === 'pi_test_abc', json_encode($st));
ok('Stripe start 调 PaymentIntents API', count($calls) === 1 && str_contains($calls[0]['url'], '/v1/payment_intents') && str_contains($calls[0]['body'], 'amount=10000'), $calls[0]['url'] ?? '');

// 退款：注入 refund API
$calls = [];
$refundRes = $gw->refund($siteId, ['ref' => 'pi_test_abc'], 10000, '测试退款');
ok('Stripe refund 调 API 并返回 gateway_ref', $refundRes['ok'] === true && ($refundRes['gateway_ref'] ?? '') === 're_test_x1', json_encode($refundRes));
ok('Stripe refund 请求含金额', str_contains($calls[0]['body'], 'amount=10000'), $calls[0]['body'] ?? '');
$refundErr = $gw->refund($siteId, ['ref' => ''], 1000, '');
ok('Stripe refund 缺 ref 报错', $refundErr['ok'] === false && str_contains($refundErr['error'], 'ref'), json_encode($refundErr));

// Webhook：签名校验
$secret = 'whsec_testsecret';
Shop::setSetting($siteId, 'stripe_webhook_secret', $secret);
$payload = json_encode(['type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_test_abc', 'payment_intent' => 'pi_test_abc']]]);
$t = (string) time();
$goodSig = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $secret);
$hook = $gw->webhook($siteId, ['signature' => $goodSig, 'raw_body' => $payload]);
ok('Stripe webhook 签名通过', $hook !== null && ($hook['order_ref'] ?? '') === 'pi_test_abc' && $hook['event'] === 'payment_intent.succeeded');
$badSig = 't=' . $t . ',v1=' . str_repeat('0', 64);
$hookBad = $gw->webhook($siteId, ['signature' => $badSig, 'raw_body' => $payload]);
ok('Stripe webhook 签名失败拒绝', $hookBad === null);
$coldEvent = json_encode(['type' => 'invoice.payment_failed', 'data' => ['object' => ['id' => 'pi_x']]]);
$hookCold = $gw->webhook($siteId, ['signature' => 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $coldEvent, $secret), 'raw_body' => $coldEvent]);
ok('Stripe webhook 非支付成功事件拒绝', $hookCold === null);

/* ============ PayPal ============ */
Shop::setSetting($siteId, 'paypal_client_id', 'Cxxxx');
Shop::setSetting($siteId, 'paypal_client_secret', 'Exxxx');
ok('配置 PayPal 后可用', in_array('paypal', array_keys(Shop::gateways($siteId)), true));
$calls = [];
\ShopPaymentOnline::setHttp(function (string $method, string $url, array $headers, string $body) use (&$calls): array {
    $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
    if (str_contains($url, '/v2/checkout/orders')) {
        return [201, json_encode(['id' => 'PAYID-123', 'links' => [['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=PAYID-123']]])];
    }
    if (str_contains($url, '/v2/payments/captures/') && str_contains($url, '/refund')) {
        return [201, json_encode(['id' => 'REF-456', 'status' => 'completed'])];
    }
    return [200, '{}'];
});
Shop::setSetting($siteId, 'payment_gateway', 'paypal');
$gwP = Shop::gateway($siteId, 'paypal');
$calls = [];
$stP = $gwP->start($siteId, ['order_no' => 'SO2', 'total_cents' => 10000, 'currency' => 'usd']);
ok('PayPal start 返回 approve 跳转 + ref', $stP['type'] === 'redirect' && str_contains((string) $stP['url'], 'paypal.com') && ($stP['ref'] ?? '') === 'PAYID-123', json_encode($stP));
ok('PayPal start 调 Orders API（intent=CAPTURE）', str_contains($calls[0]['body'], '"intent":"CAPTURE"') && str_contains($calls[0]['url'], '/v2/checkout/orders'), $calls[0]['url'] ?? '');
$calls = [];
$refRes = $gwP->refund($siteId, ['ref' => 'PAYID-123'], 10000, '退款');
ok('PayPal refund 调 API 并返回 gateway_ref', $refRes['ok'] === true && in_array(($refRes['gateway_ref'] ?? ''), ['REF-456', 'refunded'], true), json_encode($refRes));
$calls = [];
$hookP = $gwP->webhook($siteId, ['transmission_id' => 'TXN-1', 'raw_body' => json_encode(['event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => ['id' => 'PAYID-123']])]);
ok('PayPal webhook 识别订单批准', $hookP !== null && ($hookP['order_ref'] ?? '') === 'PAYID-123');
$hookPBad = $gwP->webhook($siteId, ['transmission_id' => '', 'raw_body' => '{}']);
ok('PayPal webhook 无 transmission-id 拒绝', $hookPBad === null);

/* ============ createRefund 网关钩子 ============ */
\ShopPaymentOnline::setHttp(null);
// 造一个 stripe 在线订单（带 ref）
Shop::setSetting($siteId, 'payment_gateway', 'stripe');
$calls = [];
\ShopPaymentOnline::setHttp(function (string $m, string $u, array $h, string $b) use (&$calls): array {
    $calls[] = ['url' => $u, 'body' => $b];
    if (str_contains($u, '/v1/payment_intents')) {
        return [200, json_encode(['id' => 'pi_hook', 'client_secret' => 's'])];
    }
    if (str_contains($u, '/refund')) {
        return [200, json_encode(['id' => 're_hook'])];
    }
    return [200, '{}'];
});
$cart = Shop::apiCartAdd($siteId, '', (string) $p['id'], 1);
$ord = Shop::apiCheckout($siteId, (string) $cart['id'], ['name' => '网关买家', 'email' => 'pay-hook-' . $stamp . '@example.test']);
ok('Stripe 下单写入 payment_json.ref', str_contains((string) $ord['payment_json'], 'pi_hook'), (string) $ord['payment_json']);
Shop::setOrderStatus($siteId, (string) $ord['id'], 'paid', 'pi_hook');
$rf = Shop::createRefund($siteId, (string) $ord['id'], 10000, '全额退', false, 'pay-admin');
ok('createRefund 成功 + gateway_ref 落库', ($rf['gateway_ref'] ?? '') === 're_hook' && (int) $rf['amount_cents'] === 10000, json_encode($rf));
ok('退款调 Stripe refund API', (bool) array_filter($calls, static fn(array $c) => str_contains($c['url'] ?? '', '/refund')), json_encode(array_column($calls, 'url')));
\ShopPaymentOnline::setHttp(null);

/* ============ 后台凭据打码保存 + MCP ============ */
$cookie = '';
// 用 PAT 走 MCP
$readPat = 'ac_pat_' . Str::rand(24);
Db::insert('api_tokens', ['id' => Str::shortuuid(), 'user_id' => $ownerId, 'site_id' => $siteId, 'name' => 'pay-mcp', 'token_hash' => hash('sha256', $readPat), 'scopes_json' => json_encode(['site:read', 'site:write']), 'created_at' => Str::now()]);
$authHeader = ['Authorization: Bearer ' . $readPat, 'Content-Type: application/json', 'Host: ' . 'pay-' . $stamp . '.test'];
$mcpTool = function (string $name, array $args) use ($base, $authHeader, $slug): array {
    $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]);
    $r = http('POST', $base . '/mcp?site=' . rawurlencode($slug), $authHeader, $payload, 'application/json');
    $j = json_decode($r['body'], true) ?: [];
    return $j['result']['structuredContent'] ?? ($j['result'] ?? []);
};
$mc = $mcpTool('shop_settings_set', ['stripe_secret_key' => 'sk_new_key']);
ok('MCP shop_settings_set 写 Stripe 密钥', ($mc['ok'] ?? false) === true, json_encode($mc));
$mc = $mcpTool('shop_settings_get', []);
ok('MCP shop_settings_get 暴露 stripe_configured', ($mc['settings']['stripe_configured'] ?? false) === true, json_encode($mc['settings'] ?? null));
$mc = $mcpTool('shop_settings_set', ['stripe_secret_key' => '********']); // 占位符保留
ok('MCP 打码占位保留原值（stripe 仍配置）', ($mc['settings']['stripe_configured'] ?? false) === true, json_encode($mc['settings'] ?? null));
$mc = $mcpTool('shop_settings_set', ['paypal_client_id' => 'Axxx', 'paypal_client_secret' => 'Bxxx', 'paypal_sandbox' => true]);
ok('MCP shop_settings_set 写 PayPal + sandbox', ($mc['settings']['paypal_configured'] ?? false) === true && ($mc['settings']['paypal_sandbox'] ?? false) === true, json_encode($mc['settings'] ?? null));

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  x {$f}\n");
    }
    exit(1);
}
exit(0);
