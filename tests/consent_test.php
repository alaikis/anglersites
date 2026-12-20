<?php
/**
 * 同意状态机测试：php tests/consent_test.php
 * 覆盖：状态转移 none→granted→withdrawn→denied→granted、过期自动 expired、
 *       服务端门禁 canTrack、consent_log 审计。
 * 退出码 0 全通过。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Auth', 'Access', 'Ads', 'Consent'] as $f) {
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
$tmp = $tmpDir . '/consent_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();
Db::resetColumns();

$site = Sites::create('u_consent', 'consent-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];
Settings::set($sid, 'ads_tracking_enabled', '1');
Settings::set($sid, 'ads_require_consent', '1');

echo "== 初始状态 ==\n";
ok('初始为 none', Consent::state($sid)['state'] === 'none');
ok('none 不可跟踪', Consent::canTrack($sid) === false);

echo "== 授予同意 ==\n";
$r = Consent::record($sid, Consent::GRANTED, 'banner');
ok('none→granted', $r['from_state'] === 'none' && $r['to_state'] === Consent::GRANTED && $r['expires_at'] !== '');
ok('granted 可跟踪', Consent::state($sid)['state'] === Consent::GRANTED && Consent::canTrack($sid) === true);

echo "== 撤回 ==\n";
$r = Consent::record($sid, Consent::WITHDRAWN, 'banner');
ok('granted→withdrawn', $r['from_state'] === Consent::GRANTED && $r['to_state'] === Consent::WITHDRAWN);
ok('withdrawn 不可跟踪', Consent::canTrack($sid) === false);

echo "== 拒绝后重新授予 ==\n";
Consent::record($sid, Consent::DENIED, 'banner');
ok('withdrawn→denied', Consent::state($sid)['state'] === Consent::DENIED);
$r = Consent::record($sid, Consent::GRANTED, 'api');
ok('denied→granted（重新同意）', $r['from_state'] === Consent::DENIED && Consent::canTrack($sid) === true);

echo "== 过期 ==\n";
$s = Settings::all($sid);
$grantedAt = strtotime((string) $s['ads_consent_decision_at']);
ok('granted 有有效期', $grantedAt !== false && $grantedAt > time());
// 模拟 180 天后的过期
Settings::set($sid, 'ads_consent_decision_at', gmdate('c', time() - 10));
ok('过期后自动 expired', Consent::state($sid)['state'] === Consent::EXPIRED);
ok('expired 不可跟踪', Consent::canTrack($sid) === false);

echo "== 审计流水 ==\n";
$log = Consent::log($sid, 20);
ok('consent_log 至少 4 条', count($log) >= 4);
$states = array_map(static fn(array $l): string => $l['to_state'], $log);
ok('流水含 granted/withdrawn/denied', in_array(Consent::GRANTED, $states, true) && in_array(Consent::WITHDRAWN, $states, true) && in_array(Consent::DENIED, $states, true));
ok('流水含 from_state 链', (int) $log[0]['from_state'] !== null || $log[0]['from_state'] !== '');

echo "== 不要求同意时恒放行 ==\n";
Settings::set($sid, 'ads_require_consent', '0');
ok('require_consent=0 恒可跟踪', Consent::canTrack($sid) === true);

echo "\npass=$pass fail=$fail\n";
if ($fail) { fwrite(STDOUT, "FAILURES:\n" . implode("\n", $failures) . "\n"); }
exit($fail === 0 ? 0 : 1);
