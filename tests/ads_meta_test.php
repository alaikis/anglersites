<?php
/**
 * Meta（Facebook）广告一键接入测试：php tests/ads_meta_test.php
 * 覆盖：OAuth 授权 URL / state 签名与过期 / code→令牌（含长期令牌回退）/
 *       Pixel 自动发现（内嵌/分账户/business 兜底）/ 写入站点配置 / pending 选择暂存 / 断开。
 * 退出码 0 全通过。Graph 调用用注入假 http，不真联网。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Auth', 'Access', 'Render', 'Templates', 'Ads', 'AdsMeta'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require_once $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');

$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? '  ——  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/ads_meta_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();

// 平台级应用凭据（模拟 .env 已配置）
putenv('META_APP_ID=1234567890');
putenv('META_APP_SECRET=app-secret-xyz');
putenv('META_REDIRECT_URI=');

$site = Sites::create('u_adsmeta', 'adsmeta-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];
$uid = 'u_adsmeta';

echo "== 1. 应用凭据与授权 URL ==\n";
ok('ready 为真（凭据齐全）', AdsMeta::ready() === true);
ok('appId 读到环境变量', AdsMeta::appId() === '1234567890');
$st = AdsMeta::makeState($sid, $uid);
$url = AdsMeta::authorizeUrl($st, AdsMeta::redirectUri('https://admin.example.com'));
ok('authorizeUrl 指向 Facebook OAuth', str_starts_with($url, 'https://www.facebook.com/'));
ok('authorizeUrl 含 client_id', str_contains($url, 'client_id=1234567890'));
ok('authorizeUrl 含 response_type=code', str_contains($url, 'response_type=code'));
ok('authorizeUrl 含 ads_management scope', str_contains($url, 'ads_management'));
ok('authorizeUrl 含固定回调地址', str_contains($url, rawurlencode('https://admin.example.com/admin/ads/meta/oauth/callback')));
ok('redirectUri 固定回调路径', AdsMeta::redirectUri('https://admin.example.com') === 'https://admin.example.com/admin/ads/meta/oauth/callback');

echo "== 2. state 签名 / 过期 / 篡改 ==\n";
$parsed = AdsMeta::parseState($st, time());
ok('parseState 还原 site/user', is_array($parsed) && $parsed['site_id'] === $sid && $parsed['user_id'] === $uid);
ok('state 过期 → null', AdsMeta::parseState($st, time() + AdsMeta::STATE_TTL + 1) === null);
ok('state 篡改 → null', AdsMeta::parseState($st . 'x', time()) === null);
ok('state 乱串 → null', AdsMeta::parseState('garbage', time()) === null);

echo "== 3. code → 令牌（短效 + 长期） ==\n";
$calls = [];
$http = function (string $u) use (&$calls): array {
    $calls[] = $u;
    if (str_contains($u, 'fb_exchange_token')) {
        return [200, json_encode(['access_token' => 'LONG-TOKEN', 'expires_in' => 5184000])];
    }
    return [200, json_encode(['access_token' => 'SHORT-TOKEN', 'expires_in' => 3600])];
};
$tok = AdsMeta::exchangeCode('CODE123', 'https://admin.example.com/admin/ads/meta/oauth/callback', $http);
ok('exchangeCode 成功', !empty($tok['ok']) && $tok['token'] === 'LONG-TOKEN' && $tok['expires_in'] === 5184000);
ok('先换令牌再换长期令牌', count($calls) === 2 && str_contains($calls[0], 'code=CODE123') && str_contains($calls[1], 'fb_exchange_token'));

$httpLongFail = function (string $u): array {
    if (str_contains($u, 'fb_exchange_token')) {
        return [500, '{"error":{"message":"exchange failed"}}'];
    }
    return [200, json_encode(['access_token' => 'SHORT-ONLY', 'expires_in' => 3600])];
};
$tok2 = AdsMeta::exchangeCode('CODE123', 'https://x/cb', $httpLongFail);
ok('长期令牌失败回退短效令牌', !empty($tok2['ok']) && $tok2['token'] === 'SHORT-ONLY');

$httpBad = fn(string $u): array => [400, '{"error":{"message":"Invalid OAuth access token."}}'];
$tok3 = AdsMeta::exchangeCode('BAD', 'https://x/cb', $httpBad);
ok('换取失败返回错误信息', empty($tok3['ok']) && str_contains($tok3['error'], 'Invalid OAuth'));

echo "== 4. Pixel 自动发现 ==\n";
$httpPix = function (string $u): array {
    if (str_contains($u, '/me/adaccounts')) {
        return [200, json_encode(['data' => [[
            'id' => 'act_111', 'account_id' => '111', 'name' => 'Account One',
            'adspixels' => ['data' => [['id' => '9001', 'name' => 'Pixel One'], ['id' => '9002', 'name' => 'Pixel Two']]],
        ]]])];
    }
    return [200, '{"data":[]}'];
};
$pixels = AdsMeta::discoverPixels('TOKEN', $httpPix);
ok('内嵌 adspixels 发现 2 个 Pixel', count($pixels) === 2 && $pixels[0]['id'] === '9001' && $pixels[0]['account_name'] === 'Account One' && $pixels[0]['account_id'] === '111');

$httpPixFallback = function (string $u): array {
    if (str_contains($u, '/me/adaccounts')) {
        return [200, json_encode(['data' => [['id' => 'act_222', 'account_id' => '222', 'name' => 'Account Two']]])];
    }
    if (str_contains($u, '/act_222/adspixels')) {
        return [200, json_encode(['data' => [['id' => '9100', 'name' => 'Pixel Fallback']]])];
    }
    return [200, '{"data":[]}'];
};
$pixels2 = AdsMeta::discoverPixels('TOKEN', $httpPixFallback);
ok('无内嵌字段时按账户补查 Pixel', count($pixels2) === 1 && $pixels2[0]['id'] === '9100');

$httpBiz = function (string $u): array {
    if (str_contains($u, '/me/businesses')) {
        return [200, json_encode(['data' => [['id' => '333', 'name' => 'Biz Three', 'adspixels' => ['data' => [['id' => '9200', 'name' => 'Pixel Biz']]]]]])];
    }
    return [200, '{"data":[]}'];
};
$pixels3 = AdsMeta::discoverPixels('TOKEN', $httpBiz);
ok('账户无 Pixel 时兜底 business 下 Pixel', count($pixels3) === 1 && $pixels3[0]['id'] === '9200');

echo "== 5. 写入站点配置（一键接入结果） ==\n";
$pixel = ['id' => '9001', 'name' => 'Pixel One', 'account_id' => '111', 'account_name' => 'Account One'];
AdsMeta::applyConnection($sid, $pixel, 'LONG-TOKEN', 5184000);
$s = Settings::all($sid);
ok('写入 Pixel ID', (string) ($s['ads_meta_pixel_id'] ?? '') === '9001');
ok('写入 Pixel 名称', (string) ($s['ads_meta_pixel_name'] ?? '') === 'Pixel One');
ok('写入 CAPI 令牌', (string) ($s['ads_meta_capi_token'] ?? '') === 'LONG-TOKEN');
ok('开启 CAPI 转发', (string) ($s['ads_meta_capi_enabled'] ?? '') === '1');
ok('开启广告跟踪', (string) ($s['ads_tracking_enabled'] ?? '') === '1');
ok('标记已连接', AdsMeta::isConnected($sid) === true);
$cfg = Ads::config($sid);
ok('Ads::config 读到新配置', $cfg['meta_pixel_id'] === '9001' && $cfg['meta_capi_token'] === 'LONG-TOKEN' && $cfg['meta_capi_enabled'] === true && $cfg['enabled'] === true);

echo "== 6. 多 Pixel 选择（pending 暂存） ==\n";
AdsMeta::savePending($sid, 'PENDING-TOKEN', 5184000, $pixels, 1000);
$pend = AdsMeta::pending($sid, 1000);
ok('pending 可读', is_array($pend) && $pend['token'] === 'PENDING-TOKEN' && count($pend['pixels']) === 2);
ok('pending 过期返回 null', AdsMeta::pending($sid, 1000 + AdsMeta::PENDING_TTL + 1) === null);
AdsMeta::savePending($sid, 'T2', 100, $pixels);
ok('savePending 重置已连接标记', AdsMeta::isConnected($sid) === false);

echo "== 7. 断开接入 ==\n";
AdsMeta::disconnect($sid);
$s2 = Settings::all($sid);
ok('断开后 Pixel 清空', trim((string) ($s2['ads_meta_pixel_id'] ?? '')) === '');
ok('断开后 CAPI 令牌清空', trim((string) ($s2['ads_meta_capi_token'] ?? '')) === '');
ok('断开后 CAPI 转发关闭', (string) ($s2['ads_meta_capi_enabled'] ?? '') === '0');
ok('断开后 isConnected=false', AdsMeta::isConnected($sid) === false);

echo "== 8. CAPI user_data 深度字段（fbp/fbc/IP/UA） ==\n";
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 TestBrowser/1.0';
$mu = Ads::metaUserData(['email' => 'User@Example.COM', 'fbp' => 'fb.1.1700000000.12345', 'fbc' => 'fb.1.1700000000.IwAR123']);
ok('fbp 透传（不哈希）', ($mu['fbp'] ?? '') === 'fb.1.1700000000.12345');
ok('fbc 透传（不哈希）', ($mu['fbc'] ?? '') === 'fb.1.1700000000.IwAR123');
ok('email 仍 sha256', ($mu['em'] ?? '') === hash('sha256', 'user@example.com'));
ok('服务端补 client_ip_address', ($mu['client_ip_address'] ?? '') === '203.0.113.9');
ok('服务端补 client_user_agent', ($mu['client_user_agent'] ?? '') === 'Mozilla/5.0 TestBrowser/1.0');
$mu2 = Ads::metaUserData(['fbp' => 'bad format', 'fbc' => 'not-a-fbc']);
ok('非法 fbp/fbc 被丢弃', !isset($mu2['fbp']) && !isset($mu2['fbc']));

echo "== 9. 令牌有效期状态 ==\n";
$siteT = Sites::create('u_adsmeta2', 'adsmeta-t2-' . bin2hex(random_bytes(3)));
$sidT = (string) $siteT['id'];
$t0 = 1700000000;
AdsMeta::applyConnection($sidT, ['id' => '9001', 'name' => 'Pixel One'], 'T', 5184000, $t0);
$ts1 = AdsMeta::tokenState($sidT, $t0 + 10 * 86400);
ok('令牌未到期且不告警', $ts1['expired'] === false && $ts1['soon'] === false && $ts1['expires_at'] !== '');
$ts2 = AdsMeta::tokenState($sidT, $t0 + 56 * 86400);
ok('令牌 7 天内到期 → soon', $ts2['soon'] === true && $ts2['expired'] === false && $ts2['days_left'] <= 7);
$ts3 = AdsMeta::tokenState($sidT, $t0 + 61 * 86400);
ok('令牌已过期 → expired', $ts3['expired'] === true);
$siteT2 = Sites::create('u_adsmeta3', 'adsmeta-t3-' . bin2hex(random_bytes(3)));
$ts4 = AdsMeta::tokenState((string) $siteT2['id']);
ok('无到期信息（系统用户令牌）不告警', $ts4['expires_at'] === '' && $ts4['expired'] === false && $ts4['soon'] === false);

@unlink($tmp);
fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
