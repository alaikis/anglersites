<?php
/**
 * 严格信任信号单元测试：php tests/trust_signals_test.php
 * 覆盖：Context 采集 is_human / timezone / tz_country / tz_match；
 *       缺失 cookie、时区与 IP 国家不一致、时区偏移不一致、webdriver、爬虫 UA 一律不通过；
 *       Conditions 允许这些字段、仍拒绝 is_bot 等机器观测字段。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Bot'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require_once $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? '  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$ANDROID = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
function ctxWith(array $cookies, string $ua, string $country = 'GB'): array
{
    $_COOKIE = $cookies;
    $_SERVER['HTTP_USER_AGENT'] = $ua;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.21';
    $_GET = [];
    Geo::preset(['country' => $country, 'region' => '', 'city' => '', 'source' => 'test']);
    Context::reset();
    return Context::collect(['id' => 's_test', 'name' => 'Test', 'timezone' => 'UTC'], true);
}

echo "== 1. 正常 Android/GB + 时区一致 ==\n";
$good = ['client_tz' => 'Europe/London', 'client_tz_offset' => '0', 'client_wd' => '0'];
$ctx = ctxWith($good, $ANDROID);
ok('os=android country=GB', ($ctx['os'] ?? '') === 'android' && ($ctx['country'] ?? '') === 'GB');
ok('is_human=1（真人 UA + webdriver=0）', ($ctx['is_human'] ?? '') === '1');
ok('timezone 采集正确', ($ctx['timezone'] ?? '') === 'Europe/London');
ok('tz_country=GB', ($ctx['tz_country'] ?? '') === 'GB');
ok('tz_match=1（国家 + 偏移一致）', ($ctx['tz_match'] ?? '') === '1');

$strict = ['all' => [
    ['field' => 'is_human', 'op' => 'eq', 'value' => '1'],
    ['field' => 'tz_match', 'op' => 'eq', 'value' => '1'],
]];
ok('严格条件命中', Conditions::matches($strict, $ctx));
ok('validate 接受 is_human / tz_match / tz_country / timezone', Conditions::validate(['all' => [
    ['field' => 'is_human', 'op' => 'eq', 'value' => '1'],
    ['field' => 'tz_match', 'op' => 'eq', 'value' => '1'],
    ['field' => 'tz_country', 'op' => 'eq', 'value' => 'GB'],
    ['field' => 'timezone', 'op' => 'eq', 'value' => 'Europe/London'],
]]) === []);

echo "== 2. 缺失 / 不一致 一律不通过 ==\n";
$ctxNo = ctxWith([], $ANDROID);
ok('无时区 cookie：timezone 空且 tz_match=0', ($ctxNo['timezone'] ?? 'x') === '' && ($ctxNo['tz_match'] ?? '') === '0');
ok('无 cookie 严格条件不命中', !Conditions::matches($strict, $ctxNo));

$ctxMismatch = ctxWith(['client_tz' => 'America/New_York', 'client_tz_offset' => '-300', 'client_wd' => '0'], $ANDROID, 'GB');
ok('时区国家 US ≠ IP GB：tz_country=US, tz_match=0', ($ctxMismatch['tz_country'] ?? '') === 'US' && ($ctxMismatch['tz_match'] ?? '') === '0');
ok('国家不一致严格条件不命中', !Conditions::matches($strict, $ctxMismatch));

$ctxOff = ctxWith(['client_tz' => 'Europe/London', 'client_tz_offset' => '-300', 'client_wd' => '0'], $ANDROID, 'GB');
ok('时区偏移不一致（London + -300）：tz_match=0', ($ctxOff['tz_match'] ?? '') === '0');

$ctxNoOff = ctxWith(['client_tz' => 'Europe/London', 'client_wd' => '0'], $ANDROID, 'GB');
ok('缺偏移 cookie：tz_match=0', ($ctxNoOff['tz_match'] ?? '') === '0');

$ctxBadTz = ctxWith(['client_tz' => 'Mars/Olympus', 'client_tz_offset' => '0', 'client_wd' => '0'], $ANDROID, 'GB');
ok('非法时区名：timezone 空、tz_match=0', ($ctxBadTz['timezone'] ?? 'x') === '' && ($ctxBadTz['tz_match'] ?? '') === '0');

$ctxWd = ctxWith(['client_tz' => 'Europe/London', 'client_tz_offset' => '0', 'client_wd' => '1'], $ANDROID, 'GB');
ok('navigator.webdriver=1 → is_human=0', ($ctxWd['is_human'] ?? '') === '0');
ok('webdriver 严格条件不命中', !Conditions::matches($strict, $ctxWd));

$ctxBot = ctxWith($good, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'GB');
ok('爬虫 UA → is_human=0', ($ctxBot['is_human'] ?? '') === '0', 'bot_kind=' . ($ctxBot['bot_kind'] ?? ''));
ok('爬虫严格条件不命中', !Conditions::matches($strict, $ctxBot));

echo "== 3. 机器观测字段仍禁止进条件 ==\n";
$threw = false;
try {
    Conditions::assert(['all' => [['field' => 'is_bot', 'op' => 'eq', 'value' => 'human']]]);
} catch (Throwable $e) {
    $threw = true;
}
ok('is_bot 仍在 MACHINE_FIELDS 被拒绝', $threw);
$threw2 = false;
try {
    Conditions::assert(['all' => [['field' => 'risk_score', 'op' => 'gte', 'value' => '10']]]);
} catch (Throwable $e) {
    $threw2 = true;
}
ok('risk_score 仍被拒绝', $threw2);
ok('knownField: is_human/tz_match/timezone 允许', Conditions::knownField('is_human') && Conditions::knownField('tz_match') && Conditions::knownField('timezone') && Conditions::knownField('tz_country'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) { fwrite(STDOUT, "  x {$f}\n"); }
    exit(1);
}
exit(0);
