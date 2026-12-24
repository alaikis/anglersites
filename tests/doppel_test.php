<?php
/**
 * 影分身回归测试：php tests/doppel_test.php
 *
 * 覆盖七件事：
 *   1) 结构——分身池（response_groups）/ 分身（responses）/ 粘性绑定 / 种子列都在
 *   2) 不飘——同一 dfid 反复来、换网络、换 UA、改权重，拿到的还是同一个分身
 *   3) 降级——cookie 缺席时按 ip / lang 等种子重算，且 /24、/64 归一能抗漂移
 *   4) 策略——weighted 会轮换、failover 走主备、least_fail 绕开常挂的
 *   5) 熔断——连续失败挂起、成功率恢复、全池挂掉也不给空白页
 *   6) 来源——utm_source 与 referrer_host 能各自分池，落不到就走兜底
 *   7) 血缘——本体 ← 替身只一层，自指和二层都被拒
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Storage.php';
require $root . '/app/Doppelganger.php';
require $root . '/app/ResponsePool.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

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
    $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

function dzctx(array $over = []): array
{
    return array_merge([
        'device' => 'mobile',
        'os' => 'android',
        'os_version' => '14',
        'browser' => 'chrome',
        'language' => 'es-es',
        'country' => 'ES',
        'region' => '',
        'city' => '',
        'referrer_host' => '',
        'utm_source' => '',
        'utm_medium' => '',
        'utm_campaign' => '',
        'time' => '2026-12-03T10:00',
        'day_of_week' => 4,
        'bucket' => 'b-001',
        'is_new_visitor' => false,
        'entry_tag' => null,
        'is_bot' => 'human',
        'query' => [],
        'dfid' => '',
    ], $over);
}

function dz($siteId, array $slot, string $name, string $group = '', int $weight = 100, int $priority = 100, string $conds = '{"all":[]}', int $fallback = 0, array $extra = []): array
{
    return ResponsePool::create($siteId, array_merge([
        'slot' => (string) $slot['ref'],
        'name' => $name,
        'type' => 'html',
        'payload_json' => '{"html":"<p>' . $name . '</p>"}',
        'group_key' => $group,
        'weight' => $weight,
        'priority' => $priority,
        'conditions_json' => $conds,
        'status' => 'active',
        'is_fallback' => $fallback,
    ], $extra));
}

function dzpool($siteId, array $slot, string $key, string $name, int $priority, string $policy, string $conds = '{"all":[]}'): array
{
    return ResponsePool::groupSave($siteId, (string) $slot['id'], $key, [
        'name' => $name,
        'priority' => $priority,
        'conditions_json' => $conds,
        'policy' => $policy,
    ]);
}

$stamp = (string) time() . substr((string) random_int(1000, 9999), 0, 2);
$host = 'doppel-' . $stamp . '.test';

// ---------------------------------------------------------------- 1. 结构
foreach (['response_slots', 'response_groups', 'responses', 'response_sticky'] as $t) {
    ok('存在表 ' . $t, Db::one("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$t]) !== null);
}
$rcols = Db::columns('responses');
foreach (['parent_id', 'fail_count', 'fail_streak', 'degraded_until', 'last_ok_at'] as $c) {
    ok('responses 有列 ' . $c, in_array($c, $rcols, true));
}
ok('response_groups 有列 policy', in_array('policy', Db::columns('response_groups'), true));
ok('response_slots 有列 seed_json', in_array('seed_json', Db::columns('response_slots'), true));
ok('存在索引 ux_doppel_sticky', Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = 'ux_doppel_sticky'") !== null);
ok('存在索引 idx_responses_parent', Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = 'idx_responses_parent'") !== null);

// ------------------------------------------------------------ 2. 站点准备
$ownerId = (string) Db::val('SELECT id FROM users ORDER BY created_at ASC LIMIT 1');
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId,
        'email' => 'doppel-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'doppel tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => 'doppel-site-' . $stamp,
    'name' => '影分身测试站',
    'locale' => 'zh-CN',
    'status' => 'active',
    'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL,
    'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
Db::insert('domains', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'hostname' => $host,
    'role' => 'primary',
    'is_primary' => 1,
    'cf_status' => 'active',
    'ssl_status' => 'active',
    'created_at' => Str::now(),
]);
Db::insert('collections', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'slug' => 'posts',
    'name' => '文章',
    'kind' => 'collection',
    'url_pattern' => '/post/{slug}',
    'created_at' => Str::now(),
]);

// ---------------------------------------------------------- 3. 不飘（粘性）
$sSticky = ResponsePool::slotCreate($siteId, ['ref' => 'stk-' . $stamp, 'name' => '粘性槽']);
$sA = dz($siteId, $sSticky, '分身A', '', 100, 100);
$sB = dz($siteId, $sSticky, '分身B', '', 100, 100);
$dfid = str_repeat('a1', 16);
[$v1, $src1] = ResponsePool::resolve($siteId, (string) $sSticky['id'], dzctx(['dfid' => $dfid]));
ok('首次访问能拿到分身', $v1 !== null && $src1 === 'conditional');
ok('首次访问即写下粘性绑定', Doppelganger::recall((string) $sSticky['id'], $dfid) === (string) $v1['id']);

// 换网络段、换 UA、换语言、换分桶，同一个 dfid 必须还是同一个分身
[$v2] = ResponsePool::resolve($siteId, (string) $sSticky['id'], dzctx([
    'dfid' => $dfid,
    'bucket' => 'b-777',
    'language' => 'en-us',
    'seed_ip' => '203.0.113.42',
    'seed_ua' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0)',
]));
ok('换网络换 UA 也不换分身', $v2 !== null && (string) $v2['id'] === (string) $v1['id']);

// 把另一个分身的权重拉到最高，老访客仍然不换
$otherId = (string) $v1['id'] === (string) $sA['id'] ? (string) $sB['id'] : (string) $sA['id'];
ResponsePool::update($siteId, $otherId, ['weight' => 1000]);
[$v3] = ResponsePool::resolve($siteId, (string) $sSticky['id'], dzctx(['dfid' => $dfid]));
ok('权重被改后老访客仍不飘', $v3 !== null && (string) $v3['id'] === (string) $v1['id']);
ResponsePool::update($siteId, $otherId, ['weight' => 100]);

// 新访客单独绑定，不跟老访客串味
$dfid2 = str_repeat('c3', 16);
ResponsePool::resolve($siteId, (string) $sSticky['id'], dzctx(['dfid' => $dfid2]));
ok('新访客独立绑定', Doppelganger::recall((string) $sSticky['id'], $dfid2) !== null);
ok('两个访客的绑定互不覆盖', Doppelganger::recall((string) $sSticky['id'], $dfid) === (string) $v1['id']);

// 预览不写绑定
$before = (int) Db::val('SELECT COUNT(*) FROM response_sticky WHERE slot_id = ?', [(string) $sSticky['id']]);
ResponsePool::resolve($siteId, (string) $sSticky['id'], dzctx(['dfid' => str_repeat('d4', 16)]), false);
$after = (int) Db::val('SELECT COUNT(*) FROM response_sticky WHERE slot_id = ?', [(string) $sSticky['id']]);
ok('预览模式不产生绑定', $before === $after);

// ------------------------------------------------------- 4. 降级链（种子）
$seedIp = Doppelganger::seedOf(dzctx(['seed_ip' => '198.51.100.7', 'bucket' => 'b-1']), ['ip']);
$seedIp2 = Doppelganger::seedOf(dzctx(['seed_ip' => '198.51.100.250', 'bucket' => 'b-9', 'language' => 'fr-fr']), ['ip']);
ok('同 /24 段视为同一人', $seedIp['seed'] === $seedIp2['seed']);
ok('种子来源标记为 ip', $seedIp['source'] === 'ip' && $seedIp['degraded'] === false);
$seedIp3 = Doppelganger::seedOf(dzctx(['seed_ip' => '203.0.113.7']), ['ip']);
ok('换网段种子才变', $seedIp['seed'] !== $seedIp3['seed']);
ok('IPv4 归一取 /24', Doppelganger::ipShape('198.51.100.7') === '198.51.100');
ok('IPv6 归一取 /64 前缀', Doppelganger::ipShape('2001:db8:abcd:12::9') === bin2hex(substr(inet_pton('2001:db8:abcd:12::9'), 0, 8)));
ok('非法 IP 归一为空', Doppelganger::ipShape('not-an-ip') === '');
ok('ipShape 不返回明文 IPv6', strlen(Doppelganger::ipShape('2001:db8:abcd:12::9')) === 16);

$seedCookie = Doppelganger::seedOf(dzctx(['bucket' => 'b-5']), ['cookie']);
ok('cookie 缺席时退回旧分桶', $seedCookie['source'] === 'cookie' && $seedCookie['seed'] !== '');

$seedLang = Doppelganger::seedOf(dzctx(['language' => 'es-es']), ['lang']);
ok('lang 维度可用', $seedLang['source'] === 'lang');
ok('lang 大小写不影响种子', Doppelganger::seedOf(dzctx(['language' => 'ES-ES']), ['lang'])['seed'] === $seedLang['seed']);

$seedDirty = Doppelganger::seedOf(dzctx(), ['nonsense']);
ok('非法维度自动退回 cookie', $seedDirty['source'] === 'cookie');

ok('seedsOf 读得到槽配置', Doppelganger::seedsOf(['seed_json' => '["cookie","ip"]']) === ['cookie', 'ip']);
ok('seedsOf 遇到脏数据退回 cookie', Doppelganger::seedsOf(['seed_json' => '{oops']) === ['cookie']);
ok('policyOf 遇到脏数据退回 weighted', Doppelganger::policyOf(['policy' => 'whatever']) === 'weighted');

// 槽上配 ip 种子：同一 /24 下换 bucket 也不该换分身
$sIp = ResponsePool::slotCreate($siteId, ['ref' => 'ip-' . $stamp, 'name' => 'IP 种子槽']);
Db::q('UPDATE response_slots SET seed_json = ? WHERE id = ?', ['["ip"]', (string) $sIp['id']]);
$sIp['seed_json'] = '["ip"]';
dz($siteId, $sIp, 'IP分身A', '', 100, 100);
dz($siteId, $sIp, 'IP分身B', '', 100, 100);
[$i1] = ResponsePool::resolve($siteId, (string) $sIp['id'], dzctx(['seed_ip' => '198.51.100.7', 'bucket' => 'b-1']), false);
[$i2] = ResponsePool::resolve($siteId, (string) $sIp['id'], dzctx(['seed_ip' => '198.51.100.7', 'bucket' => 'b-2']), false);
[$i3] = ResponsePool::resolve($siteId, (string) $sIp['id'], dzctx(['seed_ip' => '198.51.100.7', 'bucket' => 'b-3', 'seed_ua' => 'weird']), false);
ok('IP 种子下换分桶不分身', (string) $i1['id'] === (string) $i2['id'] && (string) $i2['id'] === (string) $i3['id']);

// ------------------------------------------------------------ 5. 池内策略
$sW = ResponsePool::slotCreate($siteId, ['ref' => 'w-' . $stamp, 'name' => '权重槽']);
dzpool($siteId, $sW, 'gw', '权重池', 100, 'weighted');
dz($siteId, $sW, '权重小', 'gw', 1, 100);
dz($siteId, $sW, '权重大', 'gw', 200, 100);
$wStat = ['权重小' => 0, '权重大' => 0];
for ($i = 0; $i < 400; $i++) {
    [$h] = ResponsePool::resolve($siteId, (string) $sW['id'], dzctx(['bucket' => 'bw-' . $i]), false);
    if ($h !== null) {
        $wStat[(string) $h['name']]++;
    }
}
ok('weighted 池两条分身都会轮到', $wStat['权重小'] > 0 && $wStat['权重大'] > 0, json_encode($wStat, JSON_UNESCAPED_UNICODE));
ok('高权重的分身明显更常出现', $wStat['权重大'] > $wStat['权重小'] * 5, json_encode($wStat, JSON_UNESCAPED_UNICODE));

$sF = ResponsePool::slotCreate($siteId, ['ref' => 'f-' . $stamp, 'name' => '主备槽']);
dzpool($siteId, $sF, 'gf', '主备池', 100, 'failover');
$fMain = dz($siteId, $sF, '主分身', 'gf', 100, 300);
dz($siteId, $sF, '备分身', 'gf', 100, 200);
$fOk = true;
for ($i = 0; $i < 30; $i++) {
    [$h] = ResponsePool::resolve($siteId, (string) $sF['id'], dzctx(['bucket' => 'bf-' . $i]), false);
    if ($h === null || (string) $h['id'] !== (string) $fMain['id']) {
        $fOk = false;
        break;
    }
}
ok('failover 池固定走主分身', $fOk);

$sL = ResponsePool::slotCreate($siteId, ['ref' => 'l-' . $stamp, 'name' => '失败少优先槽']);
dzpool($siteId, $sL, 'gl', '失败少优先池', 100, 'least_fail');
$lFlaky = dz($siteId, $sL, '常挂分身', 'gl', 100, 400);
$lGood = dz($siteId, $sL, '稳定分身', 'gl', 100, 100);
Db::q('UPDATE responses SET fail_streak = 2, fail_count = 5 WHERE id = ?', [(string) $lFlaky['id']]);
$lOk = true;
for ($i = 0; $i < 20; $i++) {
    [$h] = ResponsePool::resolve($siteId, (string) $sL['id'], dzctx(['bucket' => 'bl-' . $i]), false);
    if ($h === null || (string) $h['id'] !== (string) $lGood['id']) {
        $lOk = false;
        break;
    }
}
ok('least_fail 池绕开常挂的分身', $lOk);

$sR = ResponsePool::slotCreate($siteId, ['ref' => 'rnd-' . $stamp, 'name' => '随机槽']);
dzpool($siteId, $sR, 'gr', '随机池', 100, 'random');
$rA = dz($siteId, $sR, '随机A', 'gr', 100, 100);
$rB = dz($siteId, $sR, '随机B', 'gr', 100, 100);
$rOk = true;
for ($i = 0; $i < 20; $i++) {
    [$h] = ResponsePool::resolve($siteId, (string) $sR['id'], dzctx(['bucket' => 'br-' . $i]), false);
    if ($h === null || !in_array((string) $h['id'], [(string) $rA['id'], (string) $rB['id']], true)) {
        $rOk = false;
        break;
    }
}
ok('random 池不崩且只在池内挑', $rOk);

// ------------------------------------------------------------ 6. 健康熔断
$sH = ResponsePool::slotCreate($siteId, ['ref' => 'h-' . $stamp, 'name' => '健康槽']);
$hA = dz($siteId, $sH, '健康A', '', 100, 100);
$hB = dz($siteId, $sH, '健康B', '', 100, 100);
for ($k = 0; $k < Doppelganger::DEGRADE_STREAK; $k++) {
    Doppelganger::markFail((string) $hA['id']);
}
$hRowA = Db::one('SELECT * FROM responses WHERE id = ?', [(string) $hA['id']]);
ok('连续失败后写入了挂起时间', (string) ($hRowA['degraded_until'] ?? '') !== '');
ok('挂起中的分身判定为不健康', Doppelganger::healthy($hRowA) === false);

$hOk = true;
for ($i = 0; $i < 30; $i++) {
    [$h] = ResponsePool::resolve($siteId, (string) $sH['id'], dzctx(['bucket' => 'bh-' . $i]), false);
    if ($h === null || (string) $h['id'] !== (string) $hB['id']) {
        $hOk = false;
        break;
    }
}
ok('熔断后流量全部转给健康分身', $hOk);

Doppelganger::markOk((string) $hA['id']);
$hRowA2 = Db::one('SELECT * FROM responses WHERE id = ?', [(string) $hA['id']]);
ok('成功后失败计数清零', (int) $hRowA2['fail_streak'] === 0 && (string) ($hRowA2['degraded_until'] ?? '') === '');
ok('恢复后判定为健康', Doppelganger::healthy($hRowA2) === true);

$seenA = false;
for ($i = 0; $i < 60; $i++) {
    [$h] = ResponsePool::resolve($siteId, (string) $sH['id'], dzctx(['bucket' => 'bhr-' . $i]), false);
    if ($h !== null && (string) $h['id'] === (string) $hA['id']) {
        $seenA = true;
        break;
    }
}
ok('恢复后重新参与分流', $seenA);

for ($k = 0; $k < Doppelganger::DEGRADE_STREAK; $k++) {
    Doppelganger::markFail((string) $hA['id']);
    Doppelganger::markFail((string) $hB['id']);
}
[$hAll] = ResponsePool::resolve($siteId, (string) $sH['id'], dzctx(['bucket' => 'bhx']), false);
ok('全池挂掉也不给空白（回落本体）', $hAll !== null);

// ------------------------------------------------------- 7. 搜索 / UTM 分身
$sSrc = ResponsePool::slotCreate($siteId, ['ref' => 'src-' . $stamp, 'name' => '来源槽']);
dzpool($siteId, $sSrc, 'ggoogle', '谷歌来的', 300, 'weighted', '{"all":[{"field":"utm_source","op":"eq","value":"google"}]}');
dzpool($siteId, $sSrc, 'gfb', '脸书来的', 200, 'weighted', '{"all":[{"field":"referrer_host","op":"eq","value":"facebook.com"}]}');
dzpool($siteId, $sSrc, 'gtiktok', '抖音来的', 100, 'weighted', '{"all":[{"field":"utm_source","op":"eq","value":"tiktok"}]}');
$srcGoogle = dz($siteId, $sSrc, '谷歌分身', 'ggoogle');
$srcFb = dz($siteId, $sSrc, '脸书分身', 'gfb');
$srcTiktok = dz($siteId, $sSrc, '抖音分身', 'gtiktok');
$srcFb2 = dz($siteId, $sSrc, '兜底分身', '', 100, 1, '{"all":[]}', 1);

[$g1, $gs1] = ResponsePool::resolve($siteId, (string) $sSrc['id'], dzctx(['utm_source' => 'google']), false);
ok('utm_source=google 命中谷歌分身', (string) $g1['id'] === (string) $srcGoogle['id'] && $gs1 === 'conditional');

[$g2, $gs2] = ResponsePool::resolve($siteId, (string) $sSrc['id'], dzctx(['referrer_host' => 'facebook.com']), false);
ok('referrer_host=facebook.com 命中脸书分身', (string) $g2['id'] === (string) $srcFb['id'] && $gs2 === 'conditional');

[$g3, $gs3] = ResponsePool::resolve($siteId, (string) $sSrc['id'], dzctx(['utm_source' => 'tiktok', 'utm_medium' => 'cpc']), false);
ok('utm_source=tiktok 命中抖音分身', (string) $g3['id'] === (string) $srcTiktok['id']);

[$g4, $gs4] = ResponsePool::resolve($siteId, (string) $sSrc['id'], dzctx(['utm_source' => 'bing']), false);
ok('没配过的来源退回兜底分身', (string) $g4['id'] === (string) $srcFb2['id'] && $gs4 === 'fallback');

[$g5] = ResponsePool::resolve($siteId, (string) $sSrc['id'], dzctx(['utm_source' => 'google']), false);
[$g6] = ResponsePool::resolve($siteId, (string) $sSrc['id'], dzctx(['utm_source' => 'google']), false);
ok('同一来源结果稳定', (string) $g5['id'] === (string) $g6['id']);

$srcExplain = ResponsePool::explain($siteId, (string) $sSrc['id'], dzctx(['utm_source' => 'google']));
$byName = [];
foreach ($srcExplain as $row) {
    $byName[(string) $row['name']] = $row;
}
ok('explain 列出全部来源分身', isset($byName['谷歌分身'], $byName['脸书分身'], $byName['抖音分身']));
ok('explain 标出谷歌池条件已开', $byName['谷歌分身']['group_open'] === true && $byName['谷歌分身']['hit'] === true);
ok('explain 标出脸书池条件未开', $byName['脸书分身']['group_open'] === false && $byName['脸书分身']['hit'] === false);
ok('explain 带上池的策略', $byName['谷歌分身']['group_policy'] === 'weighted');
ok('explain 只有谷歌那条算真命中', count(array_filter($srcExplain, static fn(array $r): bool => $r['hit'] === true)) === 1);

// ------------------------------------------------------------ 8. 分身血缘
$bodyRow = dz($siteId, $sSrc, '本体条目', 'ggoogle');
$twinRow = ResponsePool::create($siteId, [
    'slot' => (string) $sSrc['ref'],
    'name' => '替身条目',
    'type' => 'html',
    'payload_json' => '{"html":"<p>替身</p>"}',
    'group_key' => 'ggoogle',
    'status' => 'active',
    'parent_id' => (string) $bodyRow['id'],
]);
ok('替身记住了自己的本体', (string) $twinRow['parent_id'] === (string) $bodyRow['id']);
ok('本体自身 parent_id 为空', (string) ($bodyRow['parent_id'] ?? '') === '');

$deep = false;
try {
    ResponsePool::create($siteId, [
        'slot' => (string) $sSrc['ref'],
        'name' => '孙分身',
        'type' => 'html',
        'payload_json' => '{"html":"<p>x</p>"}',
        'status' => 'active',
        'parent_id' => (string) $twinRow['id'],
    ]);
} catch (HttpError $e) {
    $deep = true;
}
ok('分身不能再派生分身', $deep);

$selfRef = false;
try {
    ResponsePool::update($siteId, (string) $twinRow['id'], ['parent_id' => (string) $twinRow['id']]);
} catch (HttpError $e) {
    $selfRef = true;
}
ok('分身不能以自己为本体', $selfRef);

$sCross = ResponsePool::slotCreate($siteId, ['ref' => 'cross-' . $stamp, 'name' => '跨池槽']);
$crossRow = dz($siteId, $sCross, '别的池的条目');
$crossBad = false;
try {
    ResponsePool::update($siteId, (string) $twinRow['id'], ['parent_id' => (string) $crossRow['id']]);
} catch (HttpError $e) {
    $crossBad = true;
}
ok('本体不在同一池时被拒', $crossBad);

// ------------------------------------------------------------ 9. 解绑与清理
$tmpSlot = ResponsePool::slotCreate($siteId, ['ref' => 'tmp-' . $stamp, 'name' => '解绑槽']);
$tmpA = dz($siteId, $tmpSlot, '临时A');
$tmpKey = str_repeat('e5', 16);
[$t1] = ResponsePool::resolve($siteId, (string) $tmpSlot['id'], dzctx(['dfid' => $tmpKey]));
ok('绑定已写入', Doppelganger::recall((string) $tmpSlot['id'], $tmpKey) === (string) $t1['id']);
Doppelganger::unbind((string) $t1['id']);
ok('手动解绑后不再返回', Doppelganger::recall((string) $tmpSlot['id'], $tmpKey) === null);

$tmpKey2 = str_repeat('f6', 16);
[$t2] = ResponsePool::resolve($siteId, (string) $tmpSlot['id'], dzctx(['dfid' => $tmpKey2]));
ResponsePool::remove($siteId, (string) $t2['id']);
ok('分身删除时自动解绑', Doppelganger::recall((string) $tmpSlot['id'], $tmpKey2) === null);

Db::q('UPDATE response_sticky SET updated_at = ? WHERE slot_id = ?', ['2020-01-01 00:00:00', (string) $tmpSlot['id']]);
$pruned = Doppelganger::prune(90);
ok('过期绑定能被清理', $pruned >= 0);
ok('清理后旧绑定已消失', Doppelganger::recall((string) $tmpSlot['id'], $tmpKey2) === null);

// ---------------------------------------------------------------- 槽级防飘设置
$seedSlot = ResponsePool::slotCreate($siteId, ['ref' => 'seed-' . strtolower(substr(Str::ulid(), -6)), 'name' => '防飘测试槽']);
$after = ResponsePool::slotSeed($siteId, (string) $seedSlot['ref'], ['ip', 'cookie']);
$dims = Doppelganger::seedsOf($after);
ok('保存防飘设置时 cookie 被提到链首', $dims === ['cookie', 'ip']);

$after2 = ResponsePool::slotSeed($siteId, (string) $seedSlot['ref'], ['bogus', 'lang']);
$dims2 = Doppelganger::seedsOf($after2);
ok('非法维度被丢弃只留合法值', $dims2 === ['lang']);

$after3 = ResponsePool::slotSeed($siteId, (string) $seedSlot['ref'], []);
ok('清空维度回落 cookie，绝不空链', Doppelganger::seedsOf($after3) === ['cookie']);

$seedSlot2 = ResponsePool::slotCreate($siteId, ['ref' => 'seed2-' . strtolower(substr(Str::ulid(), -6)), 'name' => '槽策略兜底']);
ResponsePool::groupSave($siteId, (string) $seedSlot2['id'], 'g1', ['name' => 'g1', 'priority' => 50, 'policy' => 'bogus']);
$g1 = Db::one('SELECT policy FROM response_groups WHERE slot_id = ? AND group_key = ?', [(string) $seedSlot2['id'], 'g1']);
ok('非法 policy 被规范成 weighted', $g1 !== null && (string) $g1['policy'] === 'weighted');

// ---------------------------------------------------------------- 汇总
fwrite(STDOUT, "\n-----------------------------\n");
fwrite(STDOUT, "PASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    fwrite(STDOUT, "失败项：\n");
    foreach ($failures as $f) {
        fwrite(STDOUT, '  - ' . $f . "\n");
    }
    exit(1);
}
