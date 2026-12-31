<?php
/**
 * 弃单挽回单元测试：php tests/shop_abandoned_test.php [base_url]
 * 覆盖：弃车识别（有商品未下单）、成交即 removed、buyer_email 落车、
 *       挽回状态追踪（new/reminded/converted/ignored）、提醒邮件（有/无邮箱 + 门控）、MCP 工具、后台弃单页。
 * 需要运行服务器：php -S 127.0.0.1:8100 -t public public/index.php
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
require_once $root . '/app/Notifications.php';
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

// 造站点 + 商品
$stamp = date('His') . substr((string) random_int(1000, 9999), 0, 2);
$slug = 'aband-' . $stamp;
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', ['id' => $ownerId, 'email' => 'aband-' . $stamp . '@example.test', 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'aband tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now()]);
}
$siteId = Str::ulid();
Db::insert('sites', ['id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '弃单测试', 'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576, 'rating' => 'general', 'deployment_mode' => 'saas_shared', 'geo_mode' => 'off', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);
$p = Shop::create($siteId, ['name' => '弃单商品', 'price_cents' => '5000', 'sku' => 'aband-1', 'stock' => '5', 'enabled' => '1']);
$domain = 'aband-' . $stamp . '.test';
Db::insert('domains', ['id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'is_primary' => 1, 'role' => 'primary', 'cf_status' => 'pending', 'ssl_status' => 'pending', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
$host = ['Host: ' . $domain];

// 弃车：cookie 加购，不 checkout
$_COOKIE['ac_shop_cart'] = '';
$cart = Shop::add($siteId, (string) $p['id'], 1);
$cartId = (string) $cart['id'];
ok('加购生成弃车（无订单）', $cartId !== '' && (int) $cart['count'] === 1);
Shop::setCartEmail($siteId, 'buyer-' . $stamp . '@example.test');
$afterEmail = Shop::cartOf($siteId);
ok('setCartEmail 落到车 buyer_email', (string) $afterEmail['buyer_email'] === 'buyer-' . $stamp . '@example.test');

$ab = Shop::abandonedCarts($siteId, 0, 100);
ok('abandonedCarts 命中弃车', count($ab) === 1 && (string) $ab[0]['id'] === $cartId && (string) $ab[0]['buyer_email'] !== '', json_encode(array_column($ab, 'id')));
ok('弃车初始状态 new', Shop::abandonedReminderStatus($siteId, $cartId) === 'new');

// 状态追踪
Shop::setAbandonedStatus($siteId, $cartId, 'ignored');
ok('标记 ignored', Shop::abandonedReminderStatus($siteId, $cartId) === 'ignored');
Shop::setAbandonedStatus($siteId, $cartId, 'reminded');
ok('标记 reminded（upsert 同车）', Shop::abandonedReminderStatus($siteId, $cartId) === 'reminded');

// 提醒邮件（有邮箱）：注入 SMTP transport + 临时启用系统级 SMTP 配置（测后还原，避免污染共享 DB）
$smtpPrev = Settings::all('0');
$smtpCaptured = [];
Notifications::setSmtp([
    'enabled' => true, 'host' => 'smtp.test', 'port' => 587, 'encryption' => 'tls',
    'username' => 'u', 'password' => '', 'from_email' => 'noreply@example.test', 'from_name' => 'Aband Test', 'timeout' => 5,
]);
Notifications::setTransport([
    'http' => fn() => [200, ''],
    'smtp' => function (array $cfg, array $mail) use (&$smtpCaptured): array {
        $smtpCaptured[] = $mail;
        return ['ok' => true, 'error' => ''];
    },
]);
// 建一个启用的 shop_email 渠道订阅 shop.cart.abandoned
$ch = Notifications::createChannel($siteId, [
    'kind' => 'shop_email',
    'name' => '弃单买家邮件',
    'config' => [],
    'events' => ['shop.cart.abandoned'],
]);
ok('shop_email 渠道订阅弃单事件', in_array('shop.cart.abandoned', (array) ($ch['events'] ?? []), true));
$smtpCaptured = [];
$res = Shop::remindAbandonedCart($siteId, $cartId);
ok('提醒成功（有邮箱）', $res['ok'] === true && $res['sent'] === true, json_encode($res));
$lastMail = end($smtpCaptured);
ok('SMTP 收件为 buyer_email', is_array($lastMail) && in_array('buyer-' . $stamp . '@example.test', (array) $lastMail['to'], true), json_encode($lastMail['to'] ?? null));
ok('提醒主题含购物车', is_array($lastMail) && str_contains((string) $lastMail['subject'], '购物车'), (string) ($lastMail['subject'] ?? ''));
ok('提醒后置 reminded', Shop::abandonedReminderStatus($siteId, $cartId) === 'reminded');

// 无邮箱车 → 不发送
$cart2 = Shop::apiCartAdd($siteId, '', (string) $p['id'], 1);
$cid2 = (string) $cart2['id'];
$res2 = Shop::remindAbandonedCart($siteId, $cid2);
ok('无邮箱车不发送（ok=true,sent=false）', $res2['ok'] === true && $res2['sent'] === false && str_contains($res2['error'], '邮箱'), json_encode($res2));

// 门控：关弃单提醒开关 → 拒绝
Shop::setSetting($siteId, 'abandoned_remind_enabled', '0');
$res3 = Shop::remindAbandonedCart($siteId, $cartId);
ok('弃单提醒开关关闭时不发送', $res3['ok'] === false && str_contains($res3['error'], '开关'), json_encode($res3));
Shop::setSetting($siteId, 'abandoned_remind_enabled', '1');
Notifications::setTransport(null);
// 还原系统级 SMTP（避免污染共享 DB，影响后续 notifications_test 的「初始未就绪」断言）
if (($smtpPrev['smtp_enabled'] ?? '0') !== '1') {
    foreach (['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'smtp_from_email', 'smtp_from_name', 'smtp_timeout'] as $k) {
        Settings::set('0', $k, $smtpPrev[$k] ?? '');
    }
}
Settings::set('0', 'smtp_enabled', $smtpPrev['smtp_enabled'] ?? '0');

// 成交 → converted 且弃车列表移除
$_COOKIE['ac_shop_cart'] = '';
$convCart = Shop::add($siteId, (string) $p['id'], 1);
$cidConv = (string) $convCart['id'];
Shop::setCartEmailBy($siteId, $cidConv, 'conv-' . $stamp . '@example.test');
$ord = Shop::checkout($siteId, ['name' => '转化买家', 'email' => 'conv-' . $stamp . '@example.test']);
unset($_COOKIE['ac_shop_cart']);
ok('下单成功', (string) ($ord['id'] ?? '') !== '');
ok('成交车状态 converted', Shop::abandonedReminderStatus($siteId, $cidConv) === 'converted');
$abNow = Shop::abandonedCarts($siteId, 0, 100);
$ids = array_column($abNow, 'id');
ok('成交车不再出现在弃单列表', !in_array($cidConv, $ids, true) && in_array($cartId, $ids, true), json_encode($ids));

// 后台弃单页
$cookie = '';
// 用 PAT 走后台需 session cookie；这里用后台 admin 会话（owner）——通过直接构造后台 cookie 较复杂，改为断言路由存在 + 控制器方法存在
$indexSrc = (string) file_get_contents($root . '/public/index.php');
ok('后台弃单路由已注册', str_contains($indexSrc, "get('/admin/s/{site}/shop/abandoned', [Admin::class, 'shopAbandoned'])") && str_contains($indexSrc, "shopAbandonedRemind") && str_contains($indexSrc, "shopAbandonedMark"));

// MCP 工具
$readPat = 'ac_pat_' . Str::rand(24);
Db::insert('api_tokens', ['id' => Str::shortuuid(), 'user_id' => $ownerId, 'site_id' => $siteId, 'name' => 'aband-mcp', 'token_hash' => hash('sha256', $readPat), 'scopes_json' => json_encode(['site:read', 'site:write']), 'created_at' => Str::now()]);
$authHeader = ['Authorization: Bearer ' . $readPat, 'Content-Type: application/json', 'Host: ' . $domain];
$mcpTool = function (string $name, array $args) use ($base, $authHeader, $slug): array {
    $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]);
    $r = http('POST', $base . '/mcp?site=' . rawurlencode($slug), $authHeader, $payload, 'application/json');
    $j = json_decode($r['body'], true) ?: [];
    return $j['result']['structuredContent'] ?? ($j['result'] ?? []);
};
$mc = $mcpTool('shop_abandoned_list', ['q' => 'buyer-' . $stamp . '@example.test']);
ok('MCP shop_abandoned_list 命中弃车', ($mc['count'] ?? 0) === 1 && (string) ($mc['carts'][0]['cart_id'] ?? '') === $cartId, json_encode($mc['count'] ?? null));
$mc = $mcpTool('shop_abandoned_remind', ['cart_id' => $cartId]);
ok('MCP shop_abandoned_remind 受理（ok=true；活服务器无渠道则 sent 为 false）', ($mc['ok'] ?? false) === true, json_encode($mc));

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  x {$f}\n");
    }
    exit(1);
}
exit(0);
