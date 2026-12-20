<?php
/**
 * 广告跟踪测试：php tests/ads_test.php
 * 覆盖：配置门控（总开关/同意）、事件持久化、Meta CAPI / GA4 MP 载荷构造（event_id 去重、
 *       user_data SHA-256、test_event_code）、PII 哈希归一、令牌打码（source）、未启用不收集。
 * 多账户：site_ad_accounts 派生/增补、collect 逐账户 fan-out（同 event_id）、Google Ads 服务端转发、
 *       增强事件列（log_tag/referer/快照）。
 * 退出码 0 全通过。转发用注入假 transport，不真联网。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Auth', 'Access', 'Render', 'Templates', 'Ads', 'Consent'] as $f) {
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
Db::resetColumns();

// 造站点 + 开启跟踪 + 填入 Meta/GA4/Google Ads 配置
$site = Sites::create('u_ads', 'ads-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];
Settings::set($sid, 'ads_tracking_enabled', '1');
Settings::set($sid, 'ads_require_consent', '0');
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
ok('require_consent 关', Ads::consentRequired($sid) === false);
ok('config 读取 pixel/token/ga4/aw', $cfg['meta_pixel_id'] === '123456789' && $cfg['meta_capi_token'] === 'EAAG-test-token' && $cfg['ga4_id'] === 'G-ABCDEF' && $cfg['google_ads_id'] === 'AW-987654321');

// 总开关关闭
Settings::set($sid, 'ads_tracking_enabled', '0');
ok('总开关关 → isEnabled false', Ads::isEnabled($sid) === false);
Settings::set($sid, 'ads_tracking_enabled', '1');

echo "== 多账户增补（账户表行 + 旧 settings 回退） ==\n";
$accts = Ads::accounts($sid);
ok('仅 settings 配置的站点：accounts = 3 个 legacy 虚拟账户', count($accts) === 3);
$metaAll = Ads::accounts($sid, 'meta');
ok('meta legacy 账户读旧 pixel 配置', count($metaAll) === 1 && ($metaAll[0]['config']['pixel_id'] ?? '') === '123456789' && ($metaAll[0]['id'] ?? '') === 'legacy');
// 显式增补账户表行 → 同像素走更新（不新增），其他像素才新增
$ac2 = Ads::upsertAccount($sid, 'meta', ['pixel_id' => '999888777', 'capi_token' => 'EAAG-second', 'capi_enabled' => 1, 'label' => 'Pixel B']);
ok('增补新像素返回账户行', ($ac2['config']['pixel_id'] ?? '') === '999888777' && ($ac2['id'] ?? '') !== 'legacy');
ok('meta 现在 = legacy(123456789) + 表行(999888777)', count(Ads::accounts($sid, 'meta')) === 2);
$acDup = Ads::upsertAccount($sid, 'meta', ['pixel_id' => '123456789', 'capi_token' => 'EAAG-test-token', 'capi_enabled' => 1, 'label' => 'legacy 同名像素']);
ok('同像素重复增补走更新（不新增）', count(Ads::accounts($sid, 'meta')) === 2 && ($acDup['config']['capi_token'] ?? '') === 'EAAG-test-token');
$ga4Acct = Ads::upsertAccount($sid, 'ga4', ['ga4_id' => 'G-SECOND', 'api_secret' => 'secret-2', 'label' => 'GA4 B']);
ok('GA4 第二账户（表行 + legacy 回退）', count(Ads::accounts($sid, 'ga4')) === 2 && ($ga4Acct['config']['ga4_id'] ?? '') === 'G-SECOND');
$ga4LegacyKey = Db::val("SELECT account_key FROM site_ad_accounts WHERE site_id=? AND platform='ga4'", [$sid]);
ok('GA4 表行与 legacy 像素不同 key 才共存', $ga4LegacyKey !== 'ga4:G-ABCDEF');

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
$rowId = Ads::record($sid, 'meta', 'purchase', $eventId, ['value' => 9.9, 'currency' => 'JPY'], Ads::hashUser(['email' => 'Buyer@Test.COM']), 'legacy');
$row = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId]);
[$okc] = Ads::forwardAndMark($row, $fake);
$data = $captured['body']['data'][0] ?? [];
ok('CAPI HTTP 200', $okc === true && $captured['url'] !== '');
ok('CAPI URL 指向 graph.facebook.com + legacy pixel_id', str_contains($captured['url'], 'graph.facebook.com/v19.0/123456789/events'));
ok('CAPI 带 access_token', str_contains($captured['url'], 'access_token=EAAG-test-token'));
ok('CAPI event_name=purchase', ($data['event_name'] ?? '') === 'purchase');
ok('CAPI event_id 与客户端一致（去重）', ($data['event_id'] ?? '') === $eventId);
ok('CAPI action_source=website', ($data['action_source'] ?? '') === 'website');
ok('CAPI user_data.em 为 sha256（无明文）', ($data['user_data']['em'] ?? '') === hash('sha256', 'buyer@test.com'));
ok('CAPI custom_data 透传', ($data['custom_data']['value'] ?? null) === 9.9);
ok('CAPI 带 test_event_code', ($captured['body']['test_event_code'] ?? '') === 'TEST123');
ok('转发成功后 status=sent', Db::val('SELECT status FROM ads_events WHERE id=?', [$rowId]) === 'sent');

echo "== 多账户转发：按 account_id 选像素 ==\n";
$rowIdX = Ads::record($sid, 'meta', 'purchase', 'fanout-x', ['value' => 1], [], (string) $ac2['id']);
$rowX = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowIdX]);
$captured = null;
Ads::forwardAndMark($rowX, $fake);
ok('账户行转发用该账户 pixel（999888777）', str_contains($captured['url'], '/999888777/events') && str_contains($captured['url'], 'EAAG-second'));
ok('事件行落 account_id', Db::val('SELECT account_id FROM ads_events WHERE id=?', [$rowIdX]) === (string) $ac2['id']);

echo "== 增强事件列（log_tag / referer / 快照） ==\n";
$_SERVER['HTTP_REFERER'] = 'https://ref.example.com/landing';
Settings::set($sid, 'ads_log_tag', 'default-tag');
$rowId2b = Ads::record($sid, 'meta', 'Lead', 'lead-2b', ['_event_source_url' => 'https://example.com/pricing'], Ads::metaUserData(['email' => 'a@b.com']), null, 'custom-tag', ['id' => 'rev-123', 'type' => 'page']);
$row2b = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId2b]);
ok('log_tag 传入值落库', $row2b['log_tag'] === 'custom-tag');
$rowId2c = Ads::record($sid, 'meta', 'Lead', 'lead-2c', [], []);
$row2c = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId2c]);
ok('log_tag 缺省取站点默认值（ads_log_tag）', $row2c['log_tag'] === 'default-tag');
$wRowId = Ads::record($sid, 'google_ads', 'purchase', 'aw-tag', ['value' => 1], [], null, 'custom-tag');
$wRow = Db::one('SELECT * FROM ads_events WHERE id = ?', [$wRowId]);
ok('传入 log_tag 落库', $wRow['log_tag'] === 'custom-tag');
ok('referer 落库', (string) $row2b['referer'] === 'https://ref.example.com/landing');
ok('快照标记 + 关联（page=element_revisions.id）', (int) $row2b['is_snapshot'] === 1 && $row2b['snapshot_id'] === 'rev-123' && $row2b['snapshot_type'] === 'page');
ok('非快照事件 is_snapshot=0', (int) $row2c['is_snapshot'] === 0 && $row2c['snapshot_id'] === null);
ok('listEvents 按 log_tag 筛选', count(Ads::listEvents($sid, 50, ['log_tag' => 'custom-tag'])) === 2);
ok('listEvents 按快照筛选', count(Ads::listEvents($sid, 50, ['snapshot' => true])) === 1);
$_SERVER['HTTP_REFERER'] = '';

echo "== CAPI event_source_url + fbp/fbc 透传 ==\n";
$captured = null;
$rowId2 = Ads::record($sid, 'meta', 'Lead', 'lead-1', ['_event_source_url' => 'https://example.com/pricing', 'value' => 1], Ads::metaUserData(['email' => 'a@b.com', 'fbp' => 'fb.1.1.2', 'fbc' => 'fb.1.1.abc']), 'legacy');
$row2 = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId2]);
Ads::forwardAndMark($row2, $fake);
$d2 = $captured['body']['data'][0] ?? [];
ok('CAPI 带 event_source_url', ($d2['event_source_url'] ?? '') === 'https://example.com/pricing');
ok('custom_data 不含保留键 _event_source_url', !isset($d2['custom_data']['_event_source_url']) && ($d2['custom_data']['value'] ?? null) === 1);
ok('CAPI user_data 带 fbp/fbc', ($d2['user_data']['fbp'] ?? '') === 'fb.1.1.2' && ($d2['user_data']['fbc'] ?? '') === 'fb.1.1.abc');

echo "== GA4 MP 转发载荷 ==\n";
$captured = null;
$gEventId = Ads::newEventId('app_download');
$gRowId = Ads::record($sid, 'ga4', 'app_download', $gEventId, ['_client_id' => 'cid-1', 'source' => 'landing'], [], 'legacy');
$gRow = Db::one('SELECT * FROM ads_events WHERE id = ?', [$gRowId]);
Ads::forwardAndMark($gRow, $fake);
$gb = $captured['body'];
ok('GA4 URL 指向 mp/collect + measurement_id', str_contains($captured['url'], 'mp/collect') && str_contains($captured['url'], 'measurement_id=G-ABCDEF'));
ok('GA4 带 api_secret', str_contains($captured['url'], 'api_secret=secret-xyz'));
ok('GA4 client_id 透传', ($gb['client_id'] ?? '') === 'cid-1');
ok('GA4 event 带 event_id', ($gb['events'][0]['params']['event_id'] ?? '') === $gEventId);
ok('GA4 event name 正确', ($gb['events'][0]['name'] ?? '') === 'app_download');

echo "== Google Ads 服务端转发 ==\n";
$captured = null;
$wRowId = Ads::record($sid, 'google_ads', 'purchase', 'aw-1', ['value' => 42.5, 'currency' => 'USD', 'custom_k' => 'v1'], []);
$wRow = Db::one('SELECT * FROM ads_events WHERE id = ?', [$wRowId]);
Ads::forwardAndMark($wRow, $fake);
$wb = $captured['body'] ?? [];
ok('Google Ads 请求走 rpcs 转化端点', str_contains($captured['url'], 'google.com/rpcs/pagead/conversion'));
ok('Google Ads 带 conversion label', ($wb['google']['conversion']['label'] ?? '') === 'abcDEF');
ok('Google Ads 带 currency/value', ($wb['google']['conversion']['currency_code'] ?? '') === 'USD' && ($wb['google']['conversion']['value'] ?? 0.0) === 42.5);
ok('Google Ads event_id 与客户端一致', ($wb['google']['event_id'] ?? '') === 'aw-1');
ok('Google Ads 自定义参数透传', ($wb['google']['conversion']['parameters']['custom_k'] ?? '') === 'v1');
// 无凭据安全跳过
$cfgNoAw = Ads::config($sid);
$cfgNoAw['google_ads_id'] = '';
$called = false;
$r = Ads::forward(['platform' => 'google_ads', 'event_name' => 'x', 'event_id' => 'e', 'payload_json' => '{}', 'user_json' => '{}'], $cfgNoAw, function ($u, $h, $b) use (&$called) { $called = true; return [200, '{}']; });
ok('Google Ads 无凭据不发请求', $called === false && $r[0] === 0 && str_contains($r[1], 'disabled'));

echo "== 未启用 / 禁用时转发跳过 ==\n";
$cfgOff = Ads::config($sid);
$cfgOff['meta_capi_enabled'] = false;
$capNoop = function (string $u, array $h, string $b) use (&$called2) { $called2 = true; return [200, '{}']; };
$called2 = false;
$r = Ads::forward(['platform' => 'meta', 'event_name' => 'x', 'event_id' => 'e', 'payload_json' => '{}', 'user_json' => '{}'], $cfgOff, $capNoop);
ok('CAPI 关闭时不发请求', $called2 === false && $r[0] === 0);

echo "== 令牌打码（source） ==\n";
$settingsView = (string) file_get_contents($root . '/views/pages/settings.php');
ok('CAPI 令牌用 type=password 回显', str_contains($settingsView, 'name="ads_meta_capi_token"') && str_contains($settingsView, 'type="password"'));
$adminSrc = (string) file_get_contents($root . '/app/Controllers/Admin.php');
ok('settingsSave 有 ads_form 门控（避免基本设置复位 ads_*）', str_contains($adminSrc, "'ads_form'"));

echo "\npass=$pass fail=$fail\n";
if ($fail) { fwrite(STDOUT, "FAILURES:\n" . implode("\n", $failures) . "\n"); }
exit($fail === 0 ? 0 : 1);
