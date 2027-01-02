<?php
/**
 * S25 扩展单元测试：php tests/shop_s25_test.php [base_url]
 * 覆盖：礼品卡（生成/校验/核销/抵扣）、数字商品（不扣库存/下载路由/MCP）、
 *       捆绑销售（创建/校验/删除）、订阅（创建/生命周期/续费），+ 后台路由 + MCP 工具。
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
require_once $root . '/app/Storage.php';
require_once $root . '/app/Controllers/Mcp.php';
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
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
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => false,
    ];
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

// 造站点 + owner + 商品（实体 + 数字）+ 媒体文件
$stamp = date('His') . substr((string) random_int(1000, 9999), 0, 2);
$slug = 's25-' . $stamp;
$ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', ['id' => $ownerId, 'email' => 's25-' . $stamp . '@example.test', 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'name' => 's25 tester', 'role' => 'owner', 'status' => 'active', 'created_at' => Str::now()]);
}
$siteId = Str::ulid();
Db::insert('sites', ['id' => $siteId, 'owner_id' => $ownerId, 'slug' => $slug, 'name' => 'S25测试', 'locale' => 'zh-CN', 'status' => 'active', 'quota_media_bytes' => 1048576, 'rating' => 'general', 'deployment_mode' => 'saas_shared', 'geo_mode' => 'off', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $ownerId, 'role' => 'owner', 'created_at' => Str::now()]);
$domain = 's25-' . $stamp . '.test';
Db::insert('domains', ['id' => Str::ulid(), 'site_id' => $siteId, 'hostname' => $domain, 'is_primary' => 1, 'role' => 'primary', 'cf_status' => 'pending', 'ssl_status' => 'pending', 'created_at' => Str::now(), 'updated_at' => Str::now()]);
$host = ['Host: ' . $domain];

$phys = Shop::create($siteId, ['name' => 'S25实体', 'price_cents' => '10000', 'sku' => 's25phys', 'stock' => '10', 'enabled' => '1']);
$dig = Shop::create($siteId, ['name' => 'S25数字', 'price_cents' => '3000', 'sku' => 's25dig', 'stock' => '-1', 'enabled' => '1', 'digital' => 1, 'download_limit' => '3']);
// 数字媒体：落本地媒体库（仅允许 image/pdf/mp4，用最小 PDF）
$tmpFile = tempnam(sys_get_temp_dir(), 's25dig');
file_put_contents($tmpFile, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF");
$media = Media::storeFromPath($siteId, $tmpFile, "manual-{$stamp}.pdf", 'application/pdf');
@unlink($tmpFile);
$digP = Shop::update($siteId, (string) $dig['id'], ['digital' => 1, 'digital_media_id' => (string) $media['id'], 'download_limit' => '3']);
ok('数字商品绑定媒体', (int) $digP['digital'] === 1 && (string) $digP['digital_media_id'] === (string) $media['id'], json_encode([$digP['digital'] ?? null, $digP['digital_media_id'] ?? null]));

// ============ S25a 礼品卡 ============
$cards = Shop::createGiftCards($siteId, 5000, 1, ['owner_email' => 'gc-owner@' . $domain]);
ok('生成礼品卡', count($cards) === 1 && (int) $cards[0]['balance_cents'] === 5000 && str_starts_with((string) $cards[0]['code'], 'GC-'), json_encode($cards));
$gcCode = (string) $cards[0]['code'];
$gv = Shop::validateGiftCard($siteId, $gcCode, 10000);
ok('礼品卡校验可用', $gv['ok'] === true && (int) $gv['discount_cents'] === 5000 && (string) $gv['card_id'] !== '', json_encode($gv));
$gvNoCap = Shop::validateGiftCard($siteId, $gcCode);
ok('无封顶时折扣=全部余额', (int) $gvNoCap['discount_cents'] === 5000);
$gvBad = Shop::validateGiftCard($siteId, 'GC-NOTEXIST');
ok('不存在的礼品卡校验失败', $gvBad['ok'] === false);

// 下单抵扣：实体 100.00 元 + 礼品卡 50.00 元 → 实付 50.00
$_COOKIE['ac_shop_cart'] = '';
$cartA = Shop::add($siteId, (string) $phys['id'], 1);
Shop::setCartEmail($siteId, 'gc-buyer-' . $stamp . '@' . $domain);
$ordA = Shop::checkout($siteId, ['name' => 'GC买家', 'email' => 'gc-buyer-' . $stamp . '@' . $domain, 'gift_card' => $gcCode]);
unset($_COOKIE['ac_shop_cart']);
ok('礼品卡抵扣下单', (int) $ordA['total_cents'] === 5000 && (string) $ordA['gift_card_code'] === $gcCode, json_encode([$ordA['total_cents'] ?? null, $ordA['gift_card_code'] ?? null]));
$cardAfter = Shop::giftCard($siteId, $gcCode);
ok('下单后礼品卡余额扣减', $cardAfter !== null && (int) $cardAfter['balance_cents'] === 0, 'bal=' . (($cardAfter['balance_cents'] ?? 'null')));
$cardStatusAfter = (string) ($cardAfter['status'] ?? '');
ok('余额耗尽后礼品卡置 depleted', $cardStatusAfter === 'depleted', $cardStatusAfter);

// ============ S25b 数字商品 ============
$_COOKIE['ac_shop_cart'] = '';
$cartD = Shop::add($siteId, (string) $dig['id'], 1);
Shop::setCartEmail($siteId, 'dig-buyer-' . $stamp . '@' . $domain);
$ordD = Shop::checkout($siteId, ['name' => '数字买家', 'email' => 'dig-buyer-' . $stamp . '@' . $domain]);
unset($_COOKIE['ac_shop_cart']);
$digItems = array_filter(Db::all('SELECT * FROM shop_order_items WHERE order_id = ?', [(string) $ordD['id']]), static fn(array $it) => (string) $it['download_token'] !== '');
ok('数字订单行发下载 token', count($digItems) === 1, 'items=' . count($digItems));
$firstDigItem = (string) $digItems[array_key_first($digItems)]['id']; // 订单行 ULID（非 download_token）
// 数字下载路由：302 到 /media/{id}/file
$r = http('GET', $base . '/shop/dl/' . rawurlencode((string) $ordD['order_no']) . '/' . rawurlencode($firstDigItem), $host);
ok('GET /shop/dl/{order}/{item} 302 到媒体附件', $r['status'] === 302, 'status=' . $r['status']);
// 错误邮箱 / 不存在行 → 404
$r404 = http('GET', $base . '/shop/dl/' . rawurlencode((string) $ordD['order_no']) . '/00000000000000000000', $host);
ok('数字下载无效行 404', $r404['status'] === 404, 'status=' . $r404['status']);

// ============ S25c 捆绑销售 ============
$bundle = Shop::createBundle($siteId, [
    'main_product_id' => (string) $phys['id'],
    'child_product_ids' => [(string) $dig['id']],
    'bundle_price_cents' => 8000,
    'discount_cents' => 1000,
    'name' => 'S25套装',
    'enabled' => 1,
]);
ok('创建捆绑', (string) $bundle['id'] !== '' && (string) $bundle['main_product_id'] === (string) $phys['id'], json_encode($bundle['id'] ?? null));
ok('cleanProductIds 去重去空', Shop::cleanProductIds([(string) $phys['id'], '', '  ', (string) $dig['id'], (string) $phys['id']]) === [strtoupper((string) $phys['id']), strtoupper((string) $dig['id'])]);
$byMain = Shop::bundle($siteId, (string) $phys['id']);
ok('按主商品查捆绑', $byMain !== null && (string) $byMain['id'] === (string) $bundle['id']);
Shop::deleteBundle($siteId, (string) $bundle['id']);
ok('软删捆绑后查不到', Shop::bundle($siteId, (string) $bundle['id']) === null && Shop::bundle($siteId, (string) $phys['id']) === null);
// 缺主商品报错
$threw = false;
try {
    Shop::createBundle($siteId, ['main_product_id' => '', 'child_product_ids' => []]);
} catch (HttpError $e) {
    $threw = true;
}
ok('捆绑缺主商品抛 422', $threw);

// ============ S25d 订阅 ============
$sub = Shop::createSubscription($siteId, ['product_id' => (string) $dig['id'], 'interval' => 'month', 'amount_cents' => 2000, 'customer_email' => 'sub-' . $stamp . '@' . $domain, 'customer_name' => '订阅者']);
ok('创建订阅', (string) $sub['id'] !== '' && (string) $sub['status'] === 'active' && (string) $sub['interval'] === 'month' && $sub['next_charge_at'] !== null, json_encode([$sub['id'] ?? null, $sub['status'] ?? null, $sub['next_charge_at'] ?? null]));
$sub2 = Shop::setSubscriptionStatus($siteId, (string) $sub['id'], 'paused');
ok('订阅置 paused', (string) $sub2['status'] === 'paused');
Shop::setSubscriptionStatus($siteId, (string) $sub['id'], 'active');
$due = Shop::dueSubscriptions($siteId);
ok('到期扫描不含未来订阅', !in_array((string) $sub['id'], array_column($due, 'id'), true), 'due=' . json_encode(array_column($due, 'id')));
$renew = Shop::renewSubscription($siteId, (string) $sub['id']);
ok('续费造期订单', (string) ($renew['id'] ?? '') !== '' && (string) ($renew['subscription_id'] ?? '') === (string) $sub['id'], json_encode([$renew['order_no'] ?? null]));
$afterSub = Shop::subscription($siteId, (string) $sub['id']);
ok('续费后 next_charge_at 更新', $afterSub['next_charge_at'] !== ($sub['next_charge_at'] ?? null), json_encode([$sub['next_charge_at'] ?? null, $afterSub['next_charge_at'] ?? null]));
$badSub = null;
$threwSub = false;
try {
    Shop::renewSubscription($siteId, (string) $sub['id']); // 再次续费（仍 active）成功；下面改成非 active 验证
} catch (HttpError $e) {
    $threwSub = true;
}
Shop::setSubscriptionStatus($siteId, (string) $sub['id'], 'cancelled');
$threwSub2 = false;
try {
    Shop::renewSubscription($siteId, (string) $sub['id']);
} catch (HttpError $e) {
    $threwSub2 = true;
}
ok('非 active 订阅不可续费', $threwSub2);

// ============ 后台路由注册（源码存在性，避免后台会话 cookie 构造）============
$indexSrc = (string) file_get_contents($root . '/public/index.php');
ok('后台礼品卡路由已注册', str_contains($indexSrc, "get('/admin/s/{site}/shop/gift-cards', [Admin::class, 'shopGiftCards'])") && str_contains($indexSrc, "shopGiftCardStore"));
ok('后台数字商品路由已注册', str_contains($indexSrc, "get('/admin/s/{site}/shop/digital', [Admin::class, 'shopDigital'])"));
ok('后台捆绑路由已注册', str_contains($indexSrc, "get('/admin/s/{site}/shop/bundles', [Admin::class, 'shopBundles'])") && str_contains($indexSrc, "shopBundleStore") && str_contains($indexSrc, "shopBundleDelete"));
ok('后台订阅路由已注册', str_contains($indexSrc, "get('/admin/s/{site}/shop/subscriptions', [Admin::class, 'shopSubscriptions'])") && str_contains($indexSrc, "shopSubscriptionStatus") && str_contains($indexSrc, "shopSubscriptionRenew"));

// ============ MCP 工具 ============
$readPat = 'ac_pat_' . Str::rand(24);
Db::insert('api_tokens', ['id' => Str::shortuuid(), 'user_id' => $ownerId, 'site_id' => $siteId, 'name' => 's25-mcp', 'token_hash' => hash('sha256', $readPat), 'scopes_json' => json_encode(['site:read', 'site:write']), 'created_at' => Str::now()]);
$authHeader = ['Authorization: Bearer ' . $readPat, 'Content-Type: application/json', 'Host: ' . $domain];
$mcpTool = function (string $name, array $args) use ($base, $authHeader, $slug): array {
    $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]);
    $r = http('POST', $base . '/mcp?site=' . rawurlencode($slug), $authHeader, $payload, 'application/json');
    $j = json_decode($r['body'], true) ?: [];
    return $j['result']['structuredContent'] ?? ($j['result'] ?? []);
};
$mc = $mcpTool('shop_gift_card_create', ['amount_yuan' => '10', 'count' => 2]);
ok('MCP shop_gift_card_create', ($mc['ok'] ?? false) === true && (int) ($mc['count'] ?? 0) === 2, json_encode($mc));
$mc = $mcpTool('shop_gift_cards_list', []);
ok('MCP shop_gift_cards_list 含新卡', (int) ($mc['count'] ?? 0) >= 2, json_encode($mc['count'] ?? null));
$mc = $mcpTool('shop_bundles_list', []);
ok('MCP shop_bundles_list', array_key_exists('bundles', $mc) && is_array($mc['bundles']));
$mc = $mcpTool('shop_bundle_create', ['main_product_id' => (string) $phys['id'], 'child_product_ids' => [(string) $dig['id']], 'bundle_price_yuan' => '80']);
ok('MCP shop_bundle_create', ($mc['ok'] ?? false) === true && (int) ($mc['bundle']['bundle_price_cents'] ?? 0) === 8000, json_encode($mc));
$mc = $mcpTool('shop_subscriptions_list', []);
ok('MCP shop_subscriptions_list', array_key_exists('subscriptions', $mc) && (int) ($mc['count'] ?? 0) >= 1, json_encode($mc['count'] ?? null));
$mc = $mcpTool('shop_subscription_create', ['product_id' => (string) $dig['id'], 'interval' => 'week', 'amount_yuan' => '15', 'customer_email' => 'sub2-' . $stamp . '@' . $domain]);
ok('MCP shop_subscription_create', ($mc['ok'] ?? false) === true && (int) ($mc['subscription']['amount_cents'] ?? 0) === 1500 && (string) ($mc['subscription']['interval'] ?? '') === 'week', json_encode($mc));
$mc = $mcpTool('shop_digital_download', ['order' => (string) $ordD['order_no'], 'item' => $firstDigItem, 'email' => 'dig-buyer-' . $stamp . '@' . $domain]);
ok('MCP shop_digital_download 命中', ($mc['ok'] ?? false) === true && str_contains((string) ($mc['media_url'] ?? ''), '/media/') && (int) ($mc['remaining'] ?? -1) >= 0, json_encode($mc));

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  x {$f}\n");
    }
    exit(1);
}
exit(0);
