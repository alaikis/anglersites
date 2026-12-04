<?php
/**
 * 后台访问控制（登录地区 / IP / 时段）+ 前台测试面板回归：php tests/access_test.php
 *
 * 覆盖：
 *   1) 规则录入校验：空条件、国家码、CIDR、时段格式、按账号限制必须选账号
 *   2) 判定矩阵：白名单 / 黑名单 / 账号级优先 / 停用规则 / CIDR / 时段
 *   3) 模式切换（off / record / enforce）与急救开关
 *   4) 一次性解锁码：只能消费一次、错误码拒绝
 *   5) 测试面板：签名往返、篡改拒绝、角色准入、诊断不写统计不写审计
 *   6) 站点守卫：关闭校验放行、owner 放行
 */
declare(strict_types=1);

$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Souls', 'Variants', 'Auth', 'Access', 'Preview'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');

// 用临时库副本跑，不碰开发库
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$dbCopy = $tmpDir . '/access_test.sqlite';
$src = $root . '/data/app.sqlite';
if (!is_file($src)) {
    fwrite(STDERR, "缺少开发库 {$src}，先跑迁移\n");
    exit(1);
}
copy($src, $dbCopy);
Db::init($dbCopy);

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

function throwsCode(string $name, callable $fn, string $code): void
{
    try {
        $fn();
        ok($name, false, '没有抛异常');
    } catch (AccessException $e) {
        ok($name, $e->errorCode === $code, '错误码 ' . $e->errorCode);
    } catch (Throwable $e) {
        ok($name, false, get_class($e) . ': ' . $e->getMessage());
    }
}

// ---------- 测试数据 ----------
$ownerId = Str::ulid();
$memberId = Str::ulid();
foreach ([
    [$ownerId, 'access-owner@test.local', 'Owner', 'owner'],
    [$memberId, 'access-member@test.local', 'Member', 'member'],
] as [$uid, $mail, $nm, $role]) {
    Db::insert('users', [
        'id' => $uid,
        'email' => $mail,
        'name' => $nm,
        'password_hash' => password_hash('Passw0rd!test', PASSWORD_DEFAULT),
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
}
$site = null;
foreach (Db::all("SELECT * FROM sites WHERE name = ?", ['access-test-site']) as $row) {
    $site = $row;
}
if ($site === null) {
    Sites::create($ownerId, 'access-test-site');
    $site = Db::one("SELECT * FROM sites WHERE name = ?", ['access-test-site']);
}
$siteId = (string) $site['id'];
Db::insert('site_members', ['site_id' => $siteId, 'user_id' => $memberId, 'role' => 'member', 'created_at' => Str::now()]);
$owner = ['id' => $ownerId, 'email' => 'access-owner@test.local', 'role' => 'owner'];
$member = ['id' => $memberId, 'email' => 'access-member@test.local', 'role' => 'member'];

// ---------- 1. 规则录入校验 ----------
throwsCode('空条件规则被拒', fn() => Access::create($siteId, ['effect' => 'deny']), 'AUTH_RULE_EMPTY');
throwsCode('非法国家码被拒', fn() => Access::create($siteId, ['effect' => 'deny', 'country' => 'CHN']), 'AUTH_RULE_INVALID');
throwsCode('非法网段被拒', fn() => Access::create($siteId, ['effect' => 'deny', 'ip_cidr' => '10.0.0.0/99']), 'AUTH_RULE_INVALID');
throwsCode('时段格式被拒', fn() => Access::create($siteId, ['effect' => 'deny', 'time_from' => '9:00', 'time_to' => '18:00']), 'AUTH_RULE_INVALID');
throwsCode('时段倒置被拒', fn() => Access::create($siteId, ['effect' => 'deny', 'time_from' => '18:00', 'time_to' => '09:00']), 'AUTH_RULE_INVALID');
throwsCode('按账号限制必须选账号', fn() => Access::create($siteId, ['effect' => 'deny', 'scope' => 'user', 'country' => 'CN']), 'AUTH_RULE_INVALID');
throwsCode('非法模式被拒', fn() => Access::setMode($siteId, 'block'), 'AUTH_MODE_INVALID');

$lowerRule = Access::create($siteId, ['effect' => 'deny', 'country' => 'cn,jp']);
ok('国家码自动转大写', ($lowerRule['country'] ?? '') === 'CN,JP', (string) ($lowerRule['country'] ?? ''));
Access::remove($siteId, (string) $lowerRule['id']);

// ---------- 2. 判定矩阵 ----------
$ctxCN = ['country' => 'CN', 'region' => 'Fujian', 'city' => 'Fuzhou'];
$ctxUS = ['country' => 'US', 'region' => 'California', 'city' => 'San Francisco'];

ok('没有规则时放行', Access::decide($ctxCN, '1.1.1.1', [])['decision'] === 'allow');

$denyCN = Access::create($siteId, ['effect' => 'deny', 'country' => 'CN', 'note' => '测试黑名单']);
$rules = Access::rulesOf($siteId, $memberId, true);
ok('黑名单命中即拒绝', Access::decide($ctxCN, '1.1.1.1', $rules)['decision'] === 'deny');
ok('黑名单未命中放行', Access::decide($ctxUS, '1.1.1.1', $rules)['decision'] === 'allow');
Access::remove($siteId, (string) $denyCN['id']);

$allowUS = Access::create($siteId, ['effect' => 'allow', 'country' => 'US', 'note' => '测试白名单']);
$rules = Access::rulesOf($siteId, $memberId, true);
$d = Access::decide($ctxCN, '1.1.1.1', $rules);
ok('白名单未命中按拒绝处理', $d['decision'] === 'deny', (string) $d['reason']);
ok('白名单命中放行', Access::decide($ctxUS, '1.1.1.1', $rules)['decision'] === 'allow');
$denySF = Access::create($siteId, ['effect' => 'deny', 'city' => 'San Francisco', 'note' => '测试城市黑名单']);
$rules = Access::rulesOf($siteId, $memberId, true);
ok('白名单命中但黑名单也命中时以拒绝优先', Access::decide($ctxUS, '1.1.1.1', $rules)['decision'] === 'deny');
foreach ([$allowUS, $denySF] as $r) {
    Access::remove($siteId, (string) $r['id']);
}

$cidrRule = Access::create($siteId, ['effect' => 'deny', 'ip_cidr' => '10.0.0.0/8,192.168.1.0/24']);
$rules = Access::rulesOf($siteId, $memberId, true);
ok('网段命中即拒绝', Access::decide($ctxUS, '10.11.12.13', $rules)['decision'] === 'deny');
ok('网段外放行', Access::decide($ctxUS, '8.8.8.8', $rules)['decision'] === 'allow');
ok('IPv6 网段判定', Access::ipInCidr('2001:db8::1', '2001:db8::/32') && !Access::ipInCidr('2001:db9::1', '2001:db8::/32'));
Access::remove($siteId, (string) $cidrRule['id']);

$siteDeny = Access::create($siteId, ['effect' => 'deny', 'country' => 'CN']);
$userAllow = Access::create($siteId, ['effect' => 'allow', 'scope' => 'user', 'user_id' => $memberId, 'country' => 'CN']);
$rules = Access::rulesOf($siteId, $memberId, true);
ok('账号级规则优先于站点级', Access::decide($ctxCN, '1.1.1.1', $rules)['decision'] === 'allow');
Access::toggle($siteId, (string) $userAllow['id']);
$rules = Access::rulesOf($siteId, $memberId, true);
ok('停用后回落到站点级规则', Access::decide($ctxCN, '1.1.1.1', $rules)['decision'] === 'deny');
foreach ([$siteDeny, $userAllow] as $r) {
    Access::toggle($siteId, (string) $r['id']);
    Access::remove($siteId, (string) $r['id']);
}

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
$dow = (int) $now->format('N');
$win = ['from' => '00:00', 'to' => '23:59', 'days' => [$dow]];
ok('时段内命中', Access::inWindow($win, 'Asia/Shanghai')['hit'] === true);
ok('星期不在允许范围时不命中', Access::inWindow(['from' => '00:00', 'to' => '23:59', 'days' => [$dow % 7 + 1]], 'Asia/Shanghai')['hit'] === false);

// ---------- 3. 模式 ----------
Access::setMode($siteId, 'record');
ok('模式可切到只记录', Access::mode($siteId) === 'record');
Access::setMode($siteId, 'off');
ok('模式可切回关闭', Access::mode($siteId) === 'off');

// ---------- 4. 解锁码 ----------
$u = Access::issueUnlock($memberId);
ok('解锁码为 12 位', strlen((string) $u['code']) === 12, (string) $u['code']);
ok('解锁码首次可用', Access::consumeUnlock((string) $u['code'], $memberId) === true);
ok('解锁码只能用一次', Access::consumeUnlock((string) $u['code'], $memberId) === false);
ok('别人的解锁码无效', Access::consumeUnlock((string) Access::issueUnlock($ownerId)['code'], $memberId) === false);
ok('错误解锁码无效', Access::consumeUnlock('ZZZZZZZZZZZZ', $memberId) === false);

// ---------- 5. 测试面板 ----------
$pv = Preview::encode(['country' => 'JP', 'device' => 'mobile', 'is_new_visitor' => true]);
ok('预览载荷带签名', isset($pv['pv'], $pv['sig']) && $pv['pv'] !== '' && strlen((string) $pv['sig']) === 64);
$pay = Preview::decode((string) $pv['pv'], (string) $pv['sig']);
ok('签名校验通过后能取回覆盖值', is_array($pay) && ($pay['country'] ?? '') === 'JP', json_encode($pay, JSON_UNESCAPED_UNICODE));
ok('篡改签名被拒绝', Preview::decode((string) $pv['pv'], 'deadbeef') === null);
ok('篡改载荷被拒绝', Preview::decode((string) $pv['pv'] . 'x', (string) $pv['sig']) === null);
$presets = Preview::presets();
ok('预设包含桌面与 iPhone', isset($presets['desktop'], $presets['iphone']));
ok('预览默认关闭', Preview::enabled($siteId) === false);
ok('关闭时所有人都不能预览', Preview::canPreview($siteId, $owner) === false);
Preview::setEnabled($siteId, true);
ok('开启后 owner 可预览', Preview::canPreview($siteId, $owner) === true);
ok('开启后普通成员不可预览', Preview::canPreview($siteId, $member) === false);

$analyticsBefore = (int) Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ?', [$siteId]);
$auditBefore = (int) Db::val('SELECT COUNT(*) FROM audit_logs WHERE site_id = ?', [$siteId]);
$diag = Preview::diagnose($site, Preview::ctxPreview($site, ['country' => 'US', 'device' => 'mobile']), '/');
$analyticsAfter = (int) Db::val('SELECT COUNT(*) FROM analytics_events WHERE site_id = ?', [$siteId]);
$auditAfter = (int) Db::val('SELECT COUNT(*) FROM audit_logs WHERE site_id = ?', [$siteId]);
ok('诊断返回分层结构', isset($diag['gate'], $diag['souls'], $diag['entry'], $diag['block'], $diag['tag']), implode(',', array_keys($diag)));
ok('诊断不写访问统计', $analyticsBefore === $analyticsAfter, "{$analyticsBefore} -> {$analyticsAfter}");
ok('诊断不写审计', $auditBefore === $auditAfter, "{$auditBefore} -> {$auditAfter}");
ok('预览 URL 走同源后台通道', str_starts_with(Preview::urlFor($site, '/', ['country' => 'US']), '/preview/'), Preview::urlFor($site, '/', ['country' => 'US']));
Preview::setEnabled($siteId, false);

// ---------- 6. 站点守卫 ----------
Access::setMode($siteId, 'off');
ok('关闭校验时 owner 放行', Access::guardSite($siteId, $owner)['decision'] === 'allow');
Access::setMode($siteId, 'enforce');
ok('真实拦截下 owner 仍放行', Access::guardSite($siteId, $owner)['decision'] === 'allow');
Access::setMode($siteId, 'off');
ok('站点角色可查', Access::roleOf($siteId, $ownerId) === 'owner' && Access::roleOf($siteId, $memberId) === 'member');
ok('成员列表包含测试账号', count(Access::membersOf($siteId)) >= 2);

fwrite(STDOUT, "\n---- 结果 ----\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    fwrite(STDOUT, implode("\n", $failures) . "\n");
    exit(1);
}
exit(0);
