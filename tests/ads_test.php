<?php
/**
 * 广告跟踪测试：php tests/ads_test.php
 * 覆盖：配置门控（总开关/同意）、事件持久化、Meta CAPI / GA4 MP 载荷构造（event_id 去重、
 *       user_data SHA-256、test_event_code）、PII 哈希归一、令牌打码（source）、未启用不收集。
 * 退出码 0 全通过。转发用注入假 transport，不真联网。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Auth', 'Access', 'Render', 'Templates', 'Ads'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require $root . '/app/' . $f . '.php';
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
$tmp = $tmpDir . '/ads_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();

// 造站点 + 开启跟踪 + 填入 Meta/GA4/Google Ads 配置
$site = Sites::create('u_ads', 'ads-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];
Settings::set($sid, 'ads_tracking_enabled', '1');
Settings::set($sid, 'ads_require_consent', '1');
Settings::set($sid, 'ads_meta_pixel_id', '123456789');
Settings::set($sid, 'ads_meta_capi_token', 'EAAG-test-token');
Settings::set($sid, 'ads_meta_capi_enabled', '1');
Settings::set($sid, 'ads_meta_test_event_code', 'TEST123');
Settings::set($sid, 'ads_ga4_id', 'G-ABCDEF');
Settings::set($sid, 'ads_ga4_api_secret', 'secret-xyz');
Settings::set($sid, 'ads_google_ads_id', 'AW-987654321');
Settings::set($sid, 'ads_google_ads_label', 'abcDEF');

echo "== 配置读取 / 门控 ==\n";
$cfg = Ads::config($sid);
ok('isEnabled 开', Ads::isEnabled($sid) === true);
ok('consentRequired 开', Ads::consentRequired($sid) === true);
ok('config 读取 pixel/token/ga4/aw', $cfg['meta_pixel_id'] === '123456789' && $cfg['meta_capi_token'] === 'EAAG-test-token' && $cfg['ga4_id'] === 'G-ABCDEF' && $cfg['google_ads_id'] === 'AW-987654321');

// 总开关关闭
Settings::set($sid, 'ads_tracking_enabled', '0');
ok('总开关关 → isEnabled false', Ads::isEnabled($sid) === false);
Settings::set($sid, 'ads_tracking_enabled', '1');

echo "== event_id 生成 ==\n";
$e1 = Ads::newEventId('app_download');
$e2 = Ads::newEventId('app_download');
ok('event_id 前缀含事件名', str_starts_with($e1, 'app_download-'));
ok('event_id 唯一', $e1 !== $e2);

echo "== PII 哈希归一 ==\n";
$h = Ads::hashUser(['email' => ' User@Example.COM ', 'phone' => '+86 138 0013 8000']);
ok('email 归一小写后 sha256', $h['em'] === hash('sha256', 'user@example.com'));
ok('phone 去非数字后 sha256', $h['ph'] === hash('sha256', '8613800138000'));
ok('哈希输出不含明文', !str_contains(json_encode($h), '@') && !str_contains(json_encode($h), '138'));
$hn = Ads::hashUser([]);
ok('空 user_data 为空', $hn === []);

echo "== Meta CAPI 转发载荷（假 transport） ==\n";
$captured = null;
$fake = function (string $url, array $headers, string $body) use (&$captured): array {
    $captured = ['url' => $url, 'body' => json_decode($body, true)];
    return [200, '{"events_received":1}'];
};
$eventId = Ads::newEventId('purchase');
$rowId = Ads::record($sid, 'meta', 'purchase', $eventId, ['value' => 9.9, 'currency' => 'JPY'], Ads::hashUser(['email' => 'Buyer@Test.COM']));
$row = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId]);
[$okc] = Ads::forwardAndMark($row, $fake);
$data = $captured['body']['data'][0] ?? [];
ok('CAPI HTTP 200', $okc === true && $captured['url'] !== '');
ok('CAPI URL 指向 graph.facebook.com + pixel_id', str_contains($captured['url'], 'graph.facebook.com/v19.0/123456789/events'));
ok('CAPI 带 access_token', str_contains($captured['url'], 'access_token=EAAG-test-token'));
ok('CAPI event_name=purchase', ($data['event_name'] ?? '') === 'purchase');
ok('CAPI event_id 与客户端一致（去重）', ($data['event_id'] ?? '') === $eventId);
ok('CAPI action_source=website', ($data['action_source'] ?? '') === 'website');
ok('CAPI user_data.em 为 sha256（无明文）', ($data['user_data']['em'] ?? '') === hash('sha256', 'buyer@test.com'));
ok('CAPI custom_data 透传', ($data['custom_data']['value'] ?? null) === 9.9);
ok('CAPI 带 test_event_code', ($captured['body']['test_event_code'] ?? '') === 'TEST123');
ok('转发成功后 status=sent', Db::val('SELECT status FROM ads_events WHERE id=?', [$rowId]) === 'sent');

echo "== CAPI event_source_url + fbp/fbc 透传 ==\n";
$captured = null;
$rowId2 = Ads::record($sid, 'meta', 'Lead', 'lead-1', ['_event_source_url' => 'https://example.com/pricing', 'value' => 1], Ads::metaUserData(['email' => 'a@b.com', 'fbp' => 'fb.1.1.2', 'fbc' => 'fb.1.1.abc']));
$row2 = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId2]);
Ads::forwardAndMark($row2, $fake);
$d2 = $captured['body']['data'][0] ?? [];
ok('CAPI 带 event_source_url', ($d2['event_source_url'] ?? '') === 'https://example.com/pricing');
ok('custom_data 不含保留键 _event_source_url', !isset($d2['custom_data']['_event_source_url']) && ($d2['custom_data']['value'] ?? null) === 1);
ok('CAPI user_data 带 fbp/fbc', ($d2['user_data']['fbp'] ?? '') === 'fb.1.1.2' && ($d2['user_data']['fbc'] ?? '') === 'fb.1.1.abc');

echo "== GA4 MP 转发载荷 ==\n";
$captured = null;
$gEventId = Ads::newEventId('app_download');
$gRowId = Ads::record($sid, 'ga4', 'app_download', $gEventId, ['_client_id' => 'cid-1', 'source' => 'landing'], []);
$gRow = Db::one('SELECT * FROM ads_events WHERE id = ?', [$gRowId]);
Ads::forwardAndMark($gRow, $fake);
$gb = $captured['body'];
ok('GA4 URL 指向 mp/collect + measurement_id', str_contains($captured['url'], 'mp/collect') && str_contains($captured['url'], 'measurement_id=G-ABCDEF'));
ok('GA4 带 api_secret', str_contains($captured['url'], 'api_secret=secret-xyz'));
ok('GA4 client_id 透传', ($gb['client_id'] ?? '') === 'cid-1');
ok('GA4 event 带 event_id', ($gb['events'][0]['params']['event_id'] ?? '') === $gEventId);
ok('GA4 event name 正确', ($gb['events'][0]['name'] ?? '') === 'app_download');

echo "== 未启用 / 禁用时转发跳过 ==\n";
$cfgOff = Ads::config($sid);
$cfgOff['meta_capi_enabled'] = false;
$capNoop = function (string $u, array $h, string $b) use (&$called) { $called = true; return [200, '{}']; };
$called = false;
$r = Ads::forward(['platform' => 'meta', 'event_name' => 'x', 'event_id' => 'e', 'payload_json' => '{}', 'user_json' => '{}'], $cfgOff, $capNoop);
ok('CAPI 关闭时不发请求', $called === false && $r[0] === 0);

echo "== 令牌打码（source） ==\n";
$settingsView = (string) file_get_contents($root . '/views/pages/settings.php');
ok('CAPI 令牌用 type=password 回显', str_contains($settingsView, 'name="ads_meta_capi_token"') && str_contains($settingsView, 'type="password"'));
$adminSrc = (string) file_get_contents($root . '/app/Controllers/Admin.php');
ok('settingsSave 有 ads_form 门控（避免基本设置复位 ads_*）', str_contains($adminSrc, "'ads_form'"));

echo "\npass=$pass fail=$fail\n";
if ($fail) { fwrite(STDOUT, "FAILURES:\n" . implode("\n", $failures) . "\n"); }
exit($fail === 0 ? 0 : 1);
