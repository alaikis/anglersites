<?php
/**
 * 心愿单单元测试：php tests/shop_wishlist_test.php [base_url]
 * 覆盖：加入/幂等/移除、按客户/游客邮箱列出、降价触发提醒、前台 /wishlist 页、MCP 工具。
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

// 造站点 + 商品 + 客户
$stamp = date('His') . substr((string) random_int(1000, 9999), 0, 2);
$slug = 'wish-' . $stamp;
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', ['id' => $ownerId, 'email' => 'wish-' . $stamp . '@example.test', 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 'wish tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now()]);
}
$siteId = Str::ulid();
Db::insert('sites', ['id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => '心愿单测试', 'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576, 'rating' => 'general', 'deployment_mode' => 'saas_shared', 'geo_mode' => 'off', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);
$p = Shop::create($siteId, ['name' => '心愿单商品', 'price_cents' => '2000', 'sku' => 'wish-1', 'stock' => '5', 'enabled' => '1']);
$domain = 'wish-' . $stamp . '.test';
Db::insert('domains', ['id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'is_primary' => 1, 'role' => 'primary', 'cf_status' => 'pending', 'ssl_status' => 'pending', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
$host = ['Host: ' . $domain];

$guestEmail = 'guest-' . $stamp . '@example.test';
// 游客加入心愿单
$e1 = Shop::wishlistAdd($siteId, (string) $p['id'], '', $guestEmail);
ok('游客加入心愿单', (string) $e1['id'] !== '' && (string) $e1['product_id'] === (string) $p['id'] && (string) $e1['buyer_email'] === $guestEmail, json_encode($e1));
// 幂等：再加一次
$e1b = Shop::wishlistAdd($siteId, (string) $p['id'], '', $guestEmail);
ok('加入心愿单幂等（同一 owner+商品 唯一）', (string) $e1b['id'] === (string) $e1['id']);
$items = Shop::wishlistItems($siteId, '', $guestEmail);
ok('按游客邮箱列心愿单', count($items) === 1 && (string) $items[0]['product_id'] === (string) $p['id']);

// 降价触发提醒（SMTP 注入）
$smtpPrev = Settings::all('0');
$smtpCaptured = [];
Notifications::setSmtp(['enabled' => true, 'host' => 'smtp.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => '', 'from_email' => 'noreply@example.test', 'from_name' => 'Wish', 'timeout' => 5]);
Notifications::setTransport([
    'http' => fn() => [200, ''],
    'smtp' => function (array $cfg, array $mail) use (&$smtpCaptured): array {
        $smtpCaptured[] = $mail;
        return ['ok' => true, 'error' => ''];
    },
]);
$wlCh = Notifications::createChannel($siteId, ['kind' => 'shop_email', 'name' => '心愿单邮件', 'config' => [], 'events' => ['shop.wishlist.price_drop']]);
ok('shop_email 渠道订阅降价事件', in_array('shop.wishlist.price_drop', (array) ($wlCh['events'] ?? []), true));
$beforePrice = (int) $p['price_cents'];
$smtpCaptured = [];
// 降价（update 钩子自动触发心愿单提醒）
Shop::update($siteId, (string) $p['id'], ['price_cents' => (string) ($beforePrice - 500)]);
ok('降价自动触发心愿单提醒（update 钩子）', count($smtpCaptured) >= 1, 'smtp=' . count($smtpCaptured));
$lastMail = end($smtpCaptured);
ok('提醒收件为游客邮箱 + 主题含降价', is_array($lastMail) && in_array($guestEmail, (array) $lastMail['to'], true) && str_contains((string) $lastMail['subject'], '降价'), json_encode($lastMail['subject'] ?? ''));
$itemsAfter = Shop::wishlistItems($siteId, '', $guestEmail);
ok('提醒后状态置 reminded', (string) $itemsAfter[0]['wlist_status'] === 'reminded', (string) ($itemsAfter[0]['wlist_status'] ?? ''));
// 再次降价：先把状态重置回 new（wishlistAdd 幂等刷新），再降更低价
Shop::wishlistAdd($siteId, (string) $p['id'], '', $guestEmail); // 幂等：刷新并置 new
$lower = $beforePrice - 1500;
$before2 = count($smtpCaptured);
Shop::update($siteId, (string) $p['id'], ['price_cents' => (string) $lower]);
ok('再次降价仍可再提醒', count($smtpCaptured) > $before2, 'smtp ' . $before2 . '->' . count($smtpCaptured));

// 登录客户：绑定 customer_id
$cust = Shop::registerCustomer($siteId, ['email' => 'cust-wish-' . $stamp . '@example.test', 'password' => 'secret99']);
$e2 = Shop::wishlistAdd($siteId, (string) $p['id'], (string) $cust['id'], (string) $cust['email']);
ok('登录客户加入心愿单（绑定 customer_id）', (string) $e2['customer_id'] === (string) $cust['id']);
$itemsC = Shop::wishlistItems($siteId, (string) $cust['id'], (string) $cust['email']);
ok('按客户列出心愿单', count($itemsC) === 1 && (string) $itemsC[0]['product_id'] === (string) $p['id']);

// 移除
Shop::wishlistRemove($siteId, (string) $e2['id']);
$itemsC2 = Shop::wishlistItems($siteId, (string) $cust['id'], (string) $cust['email']);
ok('移除后心愿单为空', count($itemsC2) === 0);

// 还原 SMTP（避免污染 notifications_test）
if (($smtpPrev['smtp_enabled'] ?? '0') !== '1') {
    foreach (['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'smtp_from_email', 'smtp_from_name', 'smtp_timeout'] as $k) {
        Settings::set('0', $k, $smtpPrev[$k] ?? '');
    }
}
Settings::set('0', 'smtp_enabled', $smtpPrev['smtp_enabled'] ?? '0');
Notifications::setTransport(null);

// 前台 /wishlist 页
$r = http('GET', $base . '/wishlist', $host);
ok('GET /wishlist 页（游客）', $r['status'] === 200 && (str_contains($r['body'], '心愿单') || str_contains($r['body'], 'wishlist')), 'status=' . $r['status']);

// MCP 工具
$readPat = 'ac_pat_' . Str::rand(24);
Db::insert('api_tokens', ['id' => Str::shortuuid(), 'user_id' => $ownerId, 'site_id' => $siteId, 'name' => 'wish-mcp', 'token_hash' => hash('sha256', $readPat), 'scopes_json' => json_encode(['site:read', 'site:write']), 'created_at' => Str::now()]);
$authHeader = ['Authorization: Bearer ' . $readPat, 'Content-Type: ' . 'application/json', 'Host: ' . $domain];
$mcpTool = function (string $name, array $args) use ($base, $authHeader, $slug): array {
    $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]);
    $r = http('POST', $base . '/mcp?site=' . rawurlencode($slug), $authHeader, $payload, 'application/json');
    $j = json_decode($r['body'], true) ?: [];
    return $j['result']['structuredContent'] ?? ($j['result'] ?? []);
};
$mc = $mcpTool('shop_wishlist_list', ['email' => $guestEmail]);
ok('MCP shop_wishlist_list 命中', ($mc['count'] ?? 0) === 1 && (string) ($mc['items'][0]['product_id'] ?? '') === (string) $p['id'], json_encode($mc['count'] ?? null));
$mc = $mcpTool('shop_wishlist_add', ['product_id' => (string) $p['id'], 'email' => 'add-wish-' . $stamp . '@example.test']);
ok('MCP shop_wishlist_add 加入', ($mc['ok'] ?? false) === true && (string) ($mc['entry']['product_id'] ?? '') === (string) $p['id'], json_encode($mc));
$addId = (string) ($mc['entry']['wishlist_id'] ?? '');
$mc = $mcpTool('shop_wishlist_remove', ['wishlist_id' => $addId]);
ok('MCP shop_wishlist_remove 移除', ($mc['ok'] ?? false) === true, json_encode($mc));

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  x {$f}\n");
    }
    exit(1);
}
exit(0);
