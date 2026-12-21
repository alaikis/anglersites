<?php
/**
 * 广告转发渠道（DB 化）测试：php tests/ad_channels_test.php
 * 覆盖：迁移/服务类/视图/MCP 工具/管理路由（源码级）+ DB 级 CRUD（渠道表存在时）。
 * 退出码 0 全通过。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? '  ——  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

echo "== 源码级检查 ==\n";
ok('AdChannels.php 存在', is_file($root . '/app/AdChannels.php'));
ok('33 迁移文件存在', is_file($root . '/migrations/33_ad_forward_channels.sql'));
$mig = (string) @file_get_contents($root . '/migrations/33_ad_forward_channels.sql');
ok('迁移建 ad_forward_channels 表', str_contains($mig, 'CREATE TABLE IF NOT EXISTS ad_forward_channels'));
ok('迁移含 channel_id/channel_type/platform 增强列', str_contains($mig, 'ALTER TABLE ads_events ADD COLUMN channel_id') && str_contains($mig, 'ADD COLUMN channel_type') && str_contains($mig, 'ADD COLUMN platform'));
$ac = (string) @file_get_contents($root . '/app/AdChannels.php');
ok('AdChannels::listOf/create/update/delete/enabledFor/fanout 存在', str_contains($ac, 'function listOf') && str_contains($ac, 'function create') && str_contains($ac, 'function update') && str_contains($ac, 'function delete') && str_contains($ac, 'function enabledFor') && str_contains($ac, 'function fanout'));
ok('channel_type/platform 白名单校验', str_contains($ac, "CHANNEL_TYPES = ['official', 'app_proxy']") && str_contains($ac, "PLATFORMS = ['meta', 'ga4', 'google_ads', 'sprites_ai']"));
$idx = (string) @file_get_contents($root . '/public/index.php');
ok('管理路由 /ads/channels 注册', str_contains($idx, '/admin/s/{site}/ads/channels') && str_contains($idx, 'adChannels') && str_contains($idx, 'adChannelCreate') && str_contains($idx, 'adChannelUpdate') && str_contains($idx, 'adChannelDelete'));
$mcp = (string) @file_get_contents($root . '/app/Controllers/Mcp.php');
ok('MCP ads_channels_list 定义 + dispatch', str_contains($mcp, "'name' => 'ads_channels_list'") && str_contains($mcp, "case 'ads_channels_list'"));
ok('MCP ads_channel_create 定义 + dispatch', str_contains($mcp, "'name' => 'ads_channel_create'") && str_contains($mcp, "case 'ads_channel_create'"));
ok('MCP ads_channel_update 定义 + dispatch', str_contains($mcp, "'name' => 'ads_channel_update'") && str_contains($mcp, "case 'ads_channel_update'"));
ok('MCP ads_channel_delete 定义 + dispatch', str_contains($mcp, "'name' => 'ads_channel_delete'") && str_contains($mcp, "case 'ads_channel_delete'"));
ok('MCP ads_channel_test 定义 + dispatch', str_contains($mcp, "'name' => 'ads_channel_test'") && str_contains($mcp, "case 'ads_channel_test'"));
ok('视图 views/pages/ads_channels.php 存在', is_file($root . '/views/pages/ads_channels.php'));
$ads = (string) @file_get_contents($root . '/app/Ads.php');
ok('Ads::collect 优先走渠道 fanout、无渠道回退旧多账户', str_contains($ads, 'AdChannels::fanout') && str_contains($ads, 'channelPlatforms') && str_contains($ads, 'enabledAccounts'));
ok('转发不再读 META_APP_ID/META_APP_SECRET（仅 AdsMeta OAuth 用）', !str_contains($ads, 'META_APP_ID') && !str_contains($ads, 'META_APP_SECRET'));

echo "== DB 级 CRUD（渠道表可用时） ==\n";
foreach (['Support', 'Compliance', 'Repo', 'Auth', 'Access', 'Ads', 'AdChannels'] as $f) {
    $p = $root . '/app/' . $f . '.php';
    if (is_file($p)) {
        require_once $p;
    }
}
Env::load($root . '/.env');
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$tmp = $tmpDir . '/adch_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();
Db::resetColumns();

if (!AdChannels::tableExists()) {
    fwrite(STDOUT, "SKIP  DB 级测试：ad_forward_channels 表不可用（迁移未生效）\n");
    exit($fail === 0 ? 0 : 1);
}

$site = Sites::create('u_adch', 'adch-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];

echo "== 渠道 CRUD ==\n";
$ch = AdChannels::create($sid, [
    'name' => 'Test 主像素',
    'channel_type' => 'official',
    'platform' => 'meta',
    'auth_header' => 'Bearer unit-token',
    'dedup_key' => 'pixel-1',
    'priority' => 10,
]);
$chRaw = Db::one('SELECT * FROM ad_forward_channels WHERE id = ? AND site_id = ?', [(string) $ch['id'], $sid]);
ok('create 返回行', $ch !== null && (string) $ch['id'] !== '');
ok('create 字段落库', (string) $chRaw['name'] === 'Test 主像素' && (string) $chRaw['channel_type'] === 'official' && (string) $chRaw['platform'] === 'meta' && (int) $chRaw['priority'] === 10);
$list = AdChannels::listOf($sid);
ok('listOf 返回 1 条', count($list) === 1 && (string) $list[0]['id'] === (string) $ch['id']);
ok('listOf 按平台过滤', count(AdChannels::listOf($sid, 'meta')) === 1 && count(AdChannels::listOf($sid, 'ga4')) === 0);

$ch2 = AdChannels::create($sid, [
    'name' => 'sprites 代理',
    'channel_type' => 'app_proxy',
    'platform' => 'sprites_ai',
    'endpoint' => 'https://sprites.ai/api/ad-forward',
    'auth_header' => 'Bearer proxy-token',
    'dedup_key' => '',
]);
$ch2Raw = Db::one('SELECT * FROM ad_forward_channels WHERE id = ? AND site_id = ?', [(string) $ch2['id'], $sid]);
ok('app_proxy 渠道创建', (string) $ch2Raw['channel_type'] === 'app_proxy' && (string) $ch2Raw['endpoint'] === 'https://sprites.ai/api/ad-forward');
try {
    AdChannels::create($sid, ['name' => 'dup', 'channel_type' => 'app_proxy', 'platform' => 'sprites_ai', 'dedup_key' => '']);
    ok('UNIQUE 约束阻止重复渠道', false, '重复渠道未抛异常');
} catch (Throwable $e) {
    ok('UNIQUE 约束阻止重复渠道', true);
}
try {
    AdChannels::create($sid, ['name' => 'bad', 'channel_type' => 'weird']);
    ok('channel_type 白名单校验', false, '非法 channel_type 未拒绝');
} catch (InvalidArgumentException $e) {
    ok('channel_type 白名单校验', true);
}
try {
    AdChannels::create($sid, ['name' => 'bad', 'platform' => 'wechat']);
    ok('platform 白名单校验', false, '非法 platform 未拒绝');
} catch (InvalidArgumentException $e) {
    ok('platform 白名单校验', true);
}

$upd = AdChannels::update($sid, (string) $ch['id'], ['name' => 'Test 主像素 v2', 'enabled' => 0, 'priority' => 5]);
ok('update 部分字段', (string) $upd['name'] === 'Test 主像素 v2' && $upd['enabled'] === false && (int) $upd['priority'] === 5);
ok('update 保留 auth_header（留空不覆盖）', (string) $upd['auth_header'] === 'Bearer unit-token');
AdChannels::update($sid, (string) $ch['id'], ['enabled' => 1]);
$enabled = AdChannels::enabledFor($sid, 'meta');
ok('enabledFor 返回启用渠道', count($enabled) === 1 && (string) $enabled[0]['id'] === (string) $ch['id']);

echo "== fan-out 落 ads_events（假 sendFn，不联网） ==\n";
AdChannels::update($sid, (string) $ch['id'], ['enabled' => 1]);
$called = 0;
$results = AdChannels::fanout($sid, 'meta', [
    'event_name' => 'purchase',
    'event_id' => 'fanout-unit-1',
    'payload' => ['value' => 1],
    'user' => [],
], function (array $ch, array $ev) use (&$called): array {
    $called++;
    return ['ok' => true, 'code' => 200, 'body' => '{"events_received":1}'];
});
ok('fanout 调用每个启用渠道', $called === 1 && count($results) === 1 && $results[0]['ok'] === true);
$evRow = Db::one('SELECT * FROM ads_events WHERE site_id = ? AND event_id = ? ORDER BY created_at DESC LIMIT 1', [$sid, 'fanout-unit-1']);
ok('fanout 结果落 ads_events（channel_id/channel_type/platform/status）', $evRow !== null && (string) ($evRow['channel_id'] ?? '') === (string) $ch['id'] && (string) ($evRow['channel_type'] ?? '') === 'official' && (string) ($evRow['platform'] ?? '') === 'meta' && (string) ($evRow['status'] ?? '') === 'sent');

echo "== 删除 ==\n";
AdChannels::delete($sid, (string) $ch2['id']);
AdChannels::delete($sid, (string) $ch['id']);
ok('delete 清空渠道', count(AdChannels::listOf($sid)) === 0);
ok('enabledFor 无渠道返回空', AdChannels::enabledFor($sid, 'meta') === []);

echo "\npass=$pass fail=$fail\n";
if ($fail) {
    fwrite(STDOUT, "FAILURES:\n" . implode("\n", $failures) . "\n");
}
exit($fail === 0 ? 0 : 1);
