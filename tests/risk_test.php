<?php
/**
 * 风险分回归测试：php tests/risk_test.php
 *
 * 覆盖五件事：分档边界、打分可解释、弱指纹、条件隔离、落库与统计。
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
require_once $root . '/app/Risk.php';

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
    if ($cond) { $pass++; fwrite(STDOUT, "PASS  {$name}\n"); return; }
    $fail++; $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

function skip(string $name, string $why): void
{
    fwrite(STDOUT, "SKIP  {$name}  ({$why})\n");
}

function human_server(string $ua): array
{
    return [
        'HTTP_USER_AGENT' => $ua,
        'HTTP_SEC_FETCH_MODE' => 'navigate',
        'HTTP_SEC_FETCH_SITE' => 'same-origin',
        'HTTP_SEC_FETCH_DEST' => 'document',
        'HTTP_ACCEPT_LANGUAGE' => 'es-ES,es;q=0.9,en;q=0.8',
        'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'HTTP_ACCEPT_ENCODING' => 'gzip, deflate, br',
        'HTTP_SEC_CH_UA' => '"Chromium";v="131", "Not_A Brand";v="24"',
        'REQUEST_METHOD' => 'GET',
        'SERVER_PROTOCOL' => 'HTTP/2.0',
        'REMOTE_ADDR' => '88.201.14.63',
    ];
}

const UA_CHROME = 'Mozilla/5.0 (Linux; Android 14; SM-A546B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
const UA_GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
const UA_HEADLESS = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36';

/** 打分不读历史：ipHash 传空串，行为层与弱指纹层都跳过，结果可复现 */
function score_of(string $ua, array $server, bool $rdns = false): array
{
    Bot::flush();
    $bot = Bot::detect($ua, $server, (string) ($server['REMOTE_ADDR'] ?? ''), $rdns);
    return Risk::evaluate($bot, $server, '');
}

// ---------------------------------------------------------- 1. 表结构
$cols = [];
foreach (Db::all('PRAGMA table_info(response_events)') as $c) {
    $cols[] = (string) $c['name'];
}
foreach (['risk_score', 'risk_band', 'risk_parts', 'fp_weak'] as $col) {
    ok('事件表有风险列 ' . $col, in_array($col, $cols, true));
}
$idx = Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = 'idx_response_events_risk'");
ok('有风险统计索引', $idx !== null);
$idx2 = Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = 'idx_response_events_ip'");
ok('有按 IP 摘要查事件的索引', $idx2 !== null);

// ---------------------------------------------------------- 2. 分档边界
ok('0 分是低风险', Risk::band(0) === 'low', Risk::band(0));
ok('29 分还是低风险', Risk::band(29) === 'low', Risk::band(29));
ok('30 分进中风险', Risk::band(30) === 'medium', Risk::band(30));
ok('64 分还是中风险', Risk::band(64) === 'medium', Risk::band(64));
ok('65 分进高风险', Risk::band(65) === 'high', Risk::band(65));
ok('100 分是高风险', Risk::band(100) === 'high', Risk::band(100));
ok('档位有中文名', Risk::label('high') === '高风险', Risk::label('high'));
ok('老数据有单独口径', Risk::label('unknown') === '未评分（老数据）', Risk::label('unknown'));

// ---------------------------------------------------------- 3. 打分可解释
$r = score_of(UA_CHROME, human_server(UA_CHROME));
ok('正常手机浏览器是低风险', $r['band'] === 'low', json_encode($r['parts'], JSON_UNESCAPED_UNICODE));
ok('正常浏览器分数很低', $r['score'] < 15, (string) $r['score']);
ok('低分也给出理由字段', $r['reasons'] !== []);
ok('弱指纹算得出来', $r['fp_weak'] !== '' && strlen($r['fp_weak']) === 32, $r['fp_weak']);

$r = score_of(UA_GOOGLEBOT, ['HTTP_USER_AGENT' => UA_GOOGLEBOT, 'REMOTE_ADDR' => '']);
ok('Googlebot 不算低风险', $r['band'] !== 'low', (string) $r['score']);
ok('Googlebot 的判定层有计分', isset($r['parts']['bot']), json_encode($r['parts']));

$r = score_of('', ['HTTP_USER_AGENT' => '', 'REMOTE_ADDR' => '']);
ok('空 UA 中风险起步', $r['score'] >= 30, (string) $r['score']);
ok('空 UA 理由里有缺失说明', implode(',', $r['reasons']) !== 'no_signal', implode(',', $r['reasons']));

$r = score_of(UA_HEADLESS, human_server(UA_HEADLESS));
ok('HeadlessChrome 至少中风险', $r['band'] !== 'low', (string) $r['score']);
ok('HeadlessChrome 扣的是判定层', isset($r['parts']['bot']), json_encode($r['parts']));
ok('HeadlessChrome 分数封顶不超过 100', $r['score'] <= 100, (string) $r['score']);
ok('分项之和与总分对得上', array_sum($r['parts']) >= $r['score'] || $r['score'] === 100, json_encode($r['parts']));

// 自称 Chrome 却不带 sec-ch-ua：被记一条矛盾信号
$rBase = score_of(UA_CHROME, human_server(UA_CHROME));
$serverNoHints = human_server(UA_CHROME);
unset($serverNoHints['HTTP_SEC_CH_UA']);
$r2 = score_of(UA_CHROME, $serverNoHints);
ok('缺客户端提示会被记一笔', isset($r2['parts']['hdr:chromium_without_client_hints']), json_encode($r2['parts']));
ok('缺客户端提示会抬高分数', $r2['score'] > $rBase['score'], $rBase['score'] . ' -> ' . $r2['score']);

// 封顶：把所有可疑信号堆满
$bad = ['HTTP_USER_AGENT' => UA_HEADLESS, 'REMOTE_ADDR' => '45.9.148.31', 'REQUEST_METHOD' => 'HEAD', 'SERVER_PROTOCOL' => 'HTTP/1.0'];
Bot::flush();
$botBad = Bot::detect(UA_HEADLESS, $bad, '45.9.148.31', false);
$r = Risk::evaluate($botBad, $bad, '');
ok('分数不会超过 100', $r['score'] <= 100, (string) $r['score']);

// ---------------------------------------------------------- 4. 弱指纹
$s1 = human_server(UA_CHROME);
$s2 = human_server(UA_CHROME);
$s3 = human_server(UA_CHROME);
$s3['HTTP_USER_AGENT'] = UA_HEADLESS;
ok('同一请求弱指纹稳定', Risk::fingerprint($s1) === Risk::fingerprint($s2));
ok('不同 UA 弱指纹不同', Risk::fingerprint($s1) !== Risk::fingerprint($s3));
$s4 = human_server(UA_CHROME);
$s4['REMOTE_ADDR'] = '203.0.113.9';
ok('换网段弱指纹不同', Risk::fingerprint($s1) !== Risk::fingerprint($s4));
$s5 = human_server(UA_CHROME);
$s5['REMOTE_ADDR'] = '88.201.14.99';
ok('同 /24 内换 IP 弱指纹不变（服务端只能做到这个粒度）', Risk::fingerprint($s1) === Risk::fingerprint($s5));
ok('弱指纹不含 UA 明文', !str_contains(Risk::fingerprint($s1), 'Mozilla'), Risk::fingerprint($s1));

// ---------------------------------------------------------- 5. 条件隔离（核心）
foreach (['risk_score', 'risk_band', 'risk_parts', 'fp_weak'] as $f) {
    ok($f . ' 不在条件白名单', !in_array($f, Context::FIELDS, true));
    ok('knownField 否掉 ' . $f, Conditions::knownField($f) === false);
    $errs = Conditions::validate(['all' => [['field' => $f, 'op' => 'eq', 'value' => 'high']]]);
    ok('条件里写 ' . $f . ' 被拒', $errs !== [] && str_contains(implode('；', $errs), '机器判定'), implode('；', $errs));
}
$thrown = false;
try {
    Conditions::assert(['all' => [['field' => 'risk_band', 'op' => 'eq', 'value' => 'low']]]);
} catch (ConditionsException $e) {
    $thrown = str_contains($e->getMessage(), '机器判定');
}
ok('assert 会拦住按风险分分流', $thrown);

// ---------------------------------------------------------- 6. 落库与统计
$site = Db::one('SELECT * FROM sites LIMIT 1');
if ($site === null) {
    skip('事件流水写入风险分', '库里还没有站点');
    skip('风险构成统计', '库里还没有站点');
    skip('高风险流水过滤', '库里还没有站点');
    skip('行为层按 IP 摘要加分', '库里还没有站点');
} else {
    $marker = '/__risk_test__' . substr((string) time(), -5);
    $_SERVER['HTTP_USER_AGENT'] = UA_HEADLESS;
    $_SERVER['REMOTE_ADDR'] = '45.9.148.31';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
    unset($_SERVER['HTTP_SEC_FETCH_MODE']);
    unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);

    $m = new ReflectionMethod(ResponsePool::class, 'recordEvent');
    $m->setAccessible(true);
    $m->invoke(null, $site, ['id' => ''], null, 'miss', 404, $marker, ['device' => 'desktop', 'os' => 'linux', 'browser' => 'other', 'country' => 'US', 'region' => '']);

    $row = Db::one('SELECT * FROM response_events WHERE site_id = ? AND path = ? ORDER BY created_at DESC LIMIT 1', [(string) $site['id'], $marker]);
    ok('流水写进去了', $row !== null);
    ok('流水带上了风险分', $row !== null && (int) $row['risk_score'] > 0, (string) ($row['risk_score'] ?? ''));
    ok('流水带上了风险档', $row !== null && in_array((string) $row['risk_band'], ['low', 'medium', 'high'], true), (string) ($row['risk_band'] ?? ''));
    ok('流水带上了分项构成', $row !== null && json_decode((string) $row['risk_parts'], true) !== null, (string) ($row['risk_parts'] ?? ''));
    ok('流水带上了弱指纹', $row !== null && strlen((string) $row['fp_weak']) === 32, (string) ($row['fp_weak'] ?? ''));

    // 统计口径：分档计数之和应等于总条数
    $s = ResponsePool::riskStats((string) $site['id'], 7);
    ok('风险统计有总量', $s['total'] > 0, (string) $s['total']);
    ok('分档之和等于总量', array_sum($s['bands']) === $s['total'], json_encode($s['bands']) . ' vs ' . $s['total']);
    ok('高风险条数与分档一致', $s['high'] === (int) $s['bands']['high'], (string) $s['high']);
    ok('有平均分', $s['avg'] >= 0.0, (string) $s['avg']);

    // 高分流水过滤：min=65 时不该出现低分
    $high = ResponsePool::highRiskEvents((string) $site['id'], 20, 65);
    $bad = [];
    foreach ($high as $h) {
        if ((int) $h['risk_score'] < 65) {
            $bad[] = (int) $h['risk_score'];
        }
    }
    ok('高风险流水只给 >= 阈值', $bad === [], implode(',', $bad));

    // 行为层：同一 IP 摘要 10 分钟内刷 30 条，分数必须被抬高
    $ipHash = 'test-' . substr((string) time(), -6);
    for ($i = 0; $i < 30; $i++) {
        Db::insert('response_events', [
            'id' => Str::ulid(),
            'site_id' => (string) $site['id'],
            'slot_id' => '',
            'response_id' => null,
            'type' => 'html',
            'decision' => 'miss',
            'status' => 404,
            'path' => '/__risk_flood__/' . $i,
            'country' => 'US',
            'region' => '',
            'device' => 'desktop',
            'browser_env' => 'linux/other',
            'ip_hash' => $ipHash,
            'day' => Str::day(),
            'bot_kind' => 'human',
            'bot_score' => 0,
            'bot_reason' => 'no_signal',
            'bot_platform' => '',
            'risk_score' => 0,
            'risk_band' => 'low',
            'risk_parts' => '{}',
            'fp_weak' => '',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
    Bot::flush();
    $botHuman = Bot::detect(UA_CHROME, human_server(UA_CHROME), '88.201.14.63', false);
    $flood = Risk::evaluate($botHuman, human_server(UA_CHROME), $ipHash);
    ok('刷站行为被识别为突发', isset($flood['parts']['beh:burst_30']), json_encode($flood['parts']));
    ok('刷站行为被识别为发散扫站', isset($flood['parts']['beh:sweep']), json_encode($flood['parts']));
    ok('刷站行为被识别为错误密集', isset($flood['parts']['beh:error_heavy']), json_encode($flood['parts']));
    ok('刷站后分数明显抬高', $flood['score'] >= Risk::BAND_MEDIUM, (string) $flood['score']);
}

// ---------------------------------------------------------- 汇总
fwrite(STDOUT, "\n通过 {$pass}，失败 {$fail}\n");
if ($fail > 0) {
    fwrite(STDOUT, "失败项：\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
exit(0);
