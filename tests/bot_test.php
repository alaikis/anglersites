<?php
/**
 * 机器流量判定回归测试：php tests/bot_test.php
 *
 * 这个功能只有一条底线，测试就围着它写：
 *   **判定结果可以看，不能用来决定内容。**
 *
 * 覆盖五件事：
 *   1) 档位——真人 / 已验证爬虫 / 声明爬虫 / 伪装嫌疑各自落到正确的 kind
 *   2) 自证——UA 自称 Googlebot 但 IP 证明不了的，只给 search_bot，不给 verified
 *   3) 隔离——is_bot 不在条件白名单，条件里写 is_bot / bot_kind 会明确报错
 *   4) 落库——事件流水带上 bot_kind / bot_score / bot_platform / bot_reason
 *   5) 口径——botStats 能把真人跟机器分开算，recentEvents(true) 只吐真人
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

function skip(string $name, string $why): void
{
    fwrite(STDOUT, "SKIP  {$name}  ({$why})\n");
}

/** 真人的一份"完整得像人"的请求头，用来跟伪装流量做对照 */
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
        'REQUEST_METHOD' => 'GET',
        'SERVER_PROTOCOL' => 'HTTP/2.0',
        'REMOTE_ADDR' => '88.201.14.63',
    ];
}

const UA_CHROME = 'Mozilla/5.0 (Linux; Android 14; SM-A546B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
const UA_GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
const UA_HEADLESS = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36';
const UA_CURL = 'curl/8.4.0';

// ---------------------------------------------------------- 1. 表结构
foreach (['bot_kind', 'bot_score', 'bot_reason', 'bot_platform'] as $col) {
    $hit = false;
    foreach (Db::all('PRAGMA table_info(response_events)') as $c) {
        if ((string) $c['name'] === $col) {
            $hit = true;
        }
    }
    ok('事件表有观测列 ' . $col, $hit);
}
$idx = Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = 'idx_response_events_bot'");
ok('有机器人统计索引', $idx !== null);

// ---------------------------------------------------------- 2. 档位判定
Bot::flush();
$r = Bot::detect('', ['HTTP_USER_AGENT' => ''], null, false);
ok('空 UA 判成机器', $r['kind'] === 'declared_bot', $r['kind']);
ok('空 UA 不给真人身份', Bot::isMachine($r['kind']));

Bot::flush();
$r = Bot::detect(UA_CHROME, human_server(UA_CHROME), '88.201.14.63', false);
ok('正常手机 Chrome 判成真人', $r['kind'] === 'human', Bot::explain($r));
ok('真人不会被算进剔流', !Bot::isMachine($r['kind']));
ok('真人理由里有"没有可疑信号"的痕迹', $r['reasons'] !== [], implode(',', $r['reasons']));

Bot::flush();
$r = Bot::detect(UA_GOOGLEBOT, ['HTTP_USER_AGENT' => UA_GOOGLEBOT], '', false);
ok('Googlebot 判成搜索引擎', $r['kind'] === 'search_bot', Bot::explain($r));
ok('Googlebot 认出了平台', $r['platform'] === 'google', $r['platform']);
ok('IP 证明不了就不算已验证', $r['verified'] === false);
ok('声明型爬虫可信度低于已验证', $r['score'] < 99);

Bot::flush();
$r = Bot::detect(UA_CURL, ['HTTP_USER_AGENT' => UA_CURL], null, false);
ok('curl 判成机器流量', $r['kind'] === 'declared_bot', Bot::explain($r));

Bot::flush();
$r = Bot::detect(UA_HEADLESS, human_server(UA_HEADLESS), '88.201.14.63', false);
ok('HeadlessChrome 判成机器', Bot::isMachine($r['kind']), Bot::explain($r));

// 伪装：UA 说自己是 Chrome，但请求头一点都不像浏览器
$fake = ['HTTP_USER_AGENT' => UA_CHROME, 'REQUEST_METHOD' => 'HEAD', 'SERVER_PROTOCOL' => 'HTTP/1.0', 'REMOTE_ADDR' => '45.9.148.31'];
Bot::flush();
$r = Bot::detect(UA_CHROME, $fake, '45.9.148.31', false);
ok('浏览器 UA 但行为不像人，判成疑似伪装', Bot::isMachine($r['kind']), Bot::explain($r));
ok('伪装嫌疑带得出理由', $r['reasons'] !== [] && $r['reasons'][0] !== 'no_signal', implode(',', $r['reasons']));

// explain 是对外口径，必须是人话
$line = Bot::explain(Bot::detect(UA_GOOGLEBOT, ['HTTP_USER_AGENT' => UA_GOOGLEBOT], '', false));
ok('explain 输出中文档位说明', str_contains($line, '搜索引擎'), $line);

// ---------------------------------------------------------- 3. 条件隔离（核心）
ok('is_bot 不在条件白名单', !in_array('is_bot', Context::FIELDS, true));
ok('bot_kind 不在条件白名单', !in_array('bot_kind', Context::FIELDS, true));
ok('knownField 直接否掉 is_bot', Conditions::knownField('is_bot') === false);
ok('knownField 仍认 device', Conditions::knownField('device') === true);

$errs = Conditions::validate(['all' => [['field' => 'is_bot', 'op' => 'eq', 'value' => 'human']]]);
ok('条件里写 is_bot 被拒', $errs !== [], '居然通过了');
ok('拒绝理由说清楚是机器判定', $errs !== [] && str_contains(implode('；', $errs), '机器判定'), implode('；', $errs));

$errs = Conditions::validate(['all' => [['field' => 'bot_kind', 'op' => 'in', 'value' => ['human']]]]);
ok('条件里写 bot_kind 被拒', $errs !== []);

foreach (['bot_score', 'bot_reason', 'bot_platform', 'is_reviewer', 'is_auditor'] as $f) {
    $errs = Conditions::validate(['all' => [['field' => $f, 'op' => 'eq', 'value' => 'x']]]);
    ok('条件里写 ' . $f . ' 被拒', $errs !== [], $f . ' 居然能进条件');
}

$thrown = false;
try {
    Conditions::assert(['all' => [['field' => 'is_bot', 'op' => 'eq', 'value' => 'human']]]);
} catch (ConditionsException $e) {
    $thrown = str_contains($e->getMessage(), '机器判定');
}
ok('assert 会抛异常拦住写入', $thrown);

$errs = Conditions::validate(['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]]);
ok('正常字段照样能写条件', $errs === [], implode('；', $errs));

$errs = Conditions::validate(['all' => [['field' => 'query.app', 'op' => 'eq', 'value' => '1']]]);
ok('query.* 照样能写条件', $errs === []);

// ---------------------------------------------------------- 4. 落库
$site = Db::one('SELECT * FROM sites LIMIT 1');
if ($site === null) {
    skip('事件流水写入机器判定', '库里还没有站点');
    skip('流量构成统计', '库里还没有站点');
    skip('只看真人的流水', '库里还没有站点');
} else {
    $marker = '/__bot_test__' . substr((string) time(), -5);
    $_SERVER['HTTP_USER_AGENT'] = UA_GOOGLEBOT;
    $_SERVER['REMOTE_ADDR'] = '';
    $_SERVER['REQUEST_METHOD'] = 'GET';

    $m = new ReflectionMethod(ResponsePool::class, 'recordEvent');
    $m->setAccessible(true);
    $ctx = [
        'device' => 'desktop',
        'os' => 'linux',
        'browser' => 'other',
        'country' => 'US',
        'region' => '',
    ];
    $m->invoke(null, $site, ['id' => ''], null, 'miss', 404, $marker, $ctx);
    $row = Db::one('SELECT * FROM response_events WHERE site_id = ? AND path = ? ORDER BY created_at DESC LIMIT 1', [(string) $site['id'], $marker]);
    ok('事件写进去了', $row !== null);
    ok('流水带上了机器档位', $row !== null && (string) $row['bot_kind'] === 'search_bot', (string) ($row['bot_kind'] ?? ''));
    ok('流水带上了平台', $row !== null && (string) $row['bot_platform'] === 'google', (string) ($row['bot_platform'] ?? ''));
    ok('流水带上了命中原因', $row !== null && (string) $row['bot_reason'] !== '', (string) ($row['bot_reason'] ?? ''));
    ok('流水带上了分数', $row !== null && (int) $row['bot_score'] > 0, (string) ($row['bot_score'] ?? ''));

    // 再补两条真人 + 一条伪装流量，验证统计口径
    $ins = static function (string $kind, string $platform) use ($site, $marker): void {
        Db::insert('response_events', [
            'id' => Str::ulid(),
            'site_id' => (string) $site['id'],
            'slot_id' => '',
            'response_id' => null,
            'type' => 'html',
            'decision' => 'hit',
            'status' => 200,
            'path' => $marker,
            'country' => 'ES',
            'region' => '',
            'device' => 'mobile',
            'browser_env' => 'android/chrome',
            'ip_hash' => 'test',
            'day' => Str::day(),
            'bot_kind' => $kind,
            'bot_score' => $kind === 'human' ? 0 : 80,
            'bot_reason' => 'test:' . $kind,
            'bot_platform' => $platform,
        ]);
    };
    $ins('human', '');
    $ins('human', '');
    $ins('suspect_bot', '');

    $stats = ResponsePool::botStats((string) $site['id'], 1);
    ok('统计能给出总访问', $stats['total'] >= 4, (string) $stats['total']);
    ok('统计能数出机器流量', $stats['machine'] >= 2, (string) $stats['machine']);
    ok('统计能数出真人', $stats['human'] >= 2, (string) $stats['human']);
    ok('真人占比在 0 到 1 之间', $stats['human_ratio'] >= 0 && $stats['human_ratio'] <= 1, (string) $stats['human_ratio']);
    ok('按档位能分开列', isset($stats['kinds']['human']) && isset($stats['kinds']['search_bot']), json_encode($stats['kinds'], JSON_UNESCAPED_UNICODE));
    ok('按抓取方能列出 Google', isset($stats['platforms']['google']), json_encode(array_keys($stats['platforms']), JSON_UNESCAPED_UNICODE));

    $humanRows = ResponsePool::recentEvents((string) $site['id'], 50, true);
    $onlyHuman = true;
    foreach ($humanRows as $hr) {
        if ((string) $hr['bot_kind'] !== 'human') {
            $onlyHuman = false;
        }
    }
    ok('只看真人的流水不含机器', $onlyHuman);
    $hasMarkerHuman = false;
    foreach ($humanRows as $hr) {
        if ((string) $hr['path'] === $marker) {
            $hasMarkerHuman = true;
        }
    }
    ok('只看真人时机器那条被滤掉', $hasMarkerHuman, '至少应剩本轮的真人记录');

    // 清理：只删本测试插进去的行
    Db::q('DELETE FROM response_events WHERE site_id = ? AND path = ?', [(string) $site['id'], $marker]);
    $left = Db::one('SELECT COUNT(*) AS n FROM response_events WHERE site_id = ? AND path = ?', [(string) $site['id'], $marker]);
    ok('测试数据已清理', (int) ($left['n'] ?? -1) === 0);
}

// ---------------------------------------------------------- 汇总
fwrite(STDOUT, "\n-----------------------------\n");
fwrite(STDOUT, 'PASS ' . $pass . ' / FAIL ' . $fail . "\n");
if ($fail > 0) {
    fwrite(STDOUT, "\n失败项：\n");
    foreach ($failures as $f) {
        fwrite(STDOUT, '  - ' . $f . "\n");
    }
    exit(1);
}
fwrite(STDOUT, "BOT PASSED\n");
