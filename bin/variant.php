<?php
/**
 * 条件变体的命令行入口：php bin/variant.php <动作> [--参数=值]
 *
 * 动作：
 *   add      新建变体        --site= --entry= --name= [--target=entry|block|field] [--ref=] [--conditions='{"all":[]}'] [--payload='{}'] [--priority=100] [--status=draft|active|paused] [--fallback]
 *   list     列出变体        --site= [--entry=]
 *   on/off   启用 / 暂停      --site= --id=
 *   rm       逻辑删除        --site= --id=
 *   test     对给定上下文算一次命中（不上线）  --site= --entry= [--country=] [--region=] [--city=] [--device=] [--os=] [--browser=] [--language=] [--referrer=] [--utm-source=] [--utm-medium=] [--utm-campaign=] [--day=] [--hour=] [--bucket=] [--q.k=v ...]
 *   check    校验一段条件表达式  --conditions='{"all":[...]}'
 *
 * 为什么要 CLI：条件命中必须能在命令行复现和断言，不能只靠点后台看效果。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Variants.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

/** @return array{0:string,1:array<string,string>} */
function vb_parse(array $argv): array
{
    $action = $argv[1] ?? 'help';
    $opts = [];
    foreach (array_slice($argv, 2) as $a) {
        if (str_starts_with($a, '--')) {
            $kv = substr($a, 2);
            if (str_contains($kv, '=')) {
                [$k, $v] = explode('=', $kv, 2);
                $opts[$k] = $v;
            } else {
                $opts[$kv] = '1';
            }
        }
    }
    return [$action, $opts];
}

function out(string $s = ''): void
{
    fwrite(STDOUT, $s . "\n");
}

function fail(string $s): never
{
    fwrite(STDERR, $s . "\n");
    exit(1);
}

function vb_site(array $opts): array
{
    $key = (string) ($opts['site'] ?? '');
    if ($key === '') {
        fail('缺少 --site=<slug|id>');
    }
    $site = Db::one('SELECT * FROM sites WHERE (slug = ? OR id = ?) AND deleted_at IS NULL', [$key, $key]);
    if (!$site) {
        fail('找不到站点：' . $key);
    }
    return $site;
}

function vb_entry(array $site, array $opts): array
{
    $key = (string) ($opts['entry'] ?? '');
    if ($key === '') {
        fail('缺少 --entry=<id|slug>');
    }
    $e = Db::one(
        'SELECT * FROM entries WHERE site_id = ? AND (id = ? OR slug = ?) AND deleted_at IS NULL',
        [(string) $site['id'], $key, $key]
    );
    if (!$e) {
        fail('找不到条目：' . $key);
    }
    return $e;
}

/** 用命令行参数拼一个上下文，没给的走默认值 */
function vb_ctx(array $opts): array
{
    $day = (int) ($opts['day'] ?? date('N'));
    $ctx = [
        'device' => (string) ($opts['device'] ?? 'desktop'),
        'os' => (string) ($opts['os'] ?? 'windows'),
        'os_version' => (string) ($opts['os-version'] ?? ''),
        'browser' => (string) ($opts['browser'] ?? 'chrome'),
        'language' => (string) ($opts['language'] ?? 'zh-cn'),
        'country' => strtoupper((string) ($opts['country'] ?? '')),
        'region' => strtoupper((string) ($opts['region'] ?? '')),
        'city' => (string) ($opts['city'] ?? ''),
        'referrer_host' => (string) ($opts['referrer'] ?? ''),
        'utm_source' => (string) ($opts['utm-source'] ?? ''),
        'utm_medium' => (string) ($opts['utm-medium'] ?? ''),
        'utm_campaign' => (string) ($opts['utm-campaign'] ?? ''),
        'time' => sprintf('%sT%02d:00', (string) ($opts['date'] ?? date('Y-m-d')), (int) ($opts['hour'] ?? date('H'))),
        'day_of_week' => $day,
        'bucket' => strtoupper((string) ($opts['bucket'] ?? 'A')),
        'is_new_visitor' => (($opts['new'] ?? '0') === '1'),
        'entry_tag' => (string) ($opts['tag'] ?? ''),
        // is_bot 不放进上下文：机器判定只做统计与排查，不参与变体选择。
        // --bot 参数保留只为兼容老脚本，这里显式忽略并提示（见 vb_parse 后的告警）。
        'query' => [],
    ];
    foreach ($opts as $k => $v) {
        if (str_starts_with($k, 'q.')) {
            $ctx['query'][substr($k, 2)] = $v;
        }
    }
    return $ctx;
}

[$action, $opts] = vb_parse($argv);

switch ($action) {
    case 'add':
        $site = vb_site($opts);
        $entry = vb_entry($site, $opts);
        $condsRaw = (string) ($opts['conditions'] ?? '{"all":[]}');
        $payloadRaw = (string) ($opts['payload'] ?? '{}');
        try {
            $v = Variants::create((string) $site['id'], [
                'entry_id' => (string) $entry['id'],
                'collection_id' => (string) ($entry['collection_id'] ?? '') ?: null,
                'target' => (string) ($opts['target'] ?? 'entry'),
                'target_ref' => (string) ($opts['ref'] ?? '') ?: null,
                'name' => (string) ($opts['name'] ?? ''),
                'priority' => (int) ($opts['priority'] ?? 100),
                'status' => (string) ($opts['status'] ?? 'draft'),
                'is_fallback' => isset($opts['fallback']) ? 1 : 0,
                'conditions_json' => $condsRaw,
                'payload_json' => $payloadRaw,
            ]);
        } catch (ConditionsException $e) {
            fail('条件不合法：' . $e->getMessage());
        } catch (HttpError $e) {
            fail('写入失败：' . $e->getMessage());
        }
        out('已创建变体 ' . $v['id']);
        out('  名称：' . $v['name']);
        out('  目标：' . $v['target'] . ($v['target_ref'] ? ' / ' . $v['target_ref'] : ''));
        out('  状态：' . $v['status'] . '，优先级 ' . $v['priority'] . ((int) $v['is_fallback'] === 1 ? '，兜底' : ''));
        break;

    case 'list':
        $site = vb_site($opts);
        $entryId = null;
        if ((string) ($opts['entry'] ?? '') !== '') {
            $entryId = (string) vb_entry($site, $opts)['id'];
        }
        $rows = Variants::listOf((string) $site['id'], $entryId);
        if ($rows === []) {
            out('（没有变体）');
            break;
        }
        out(sprintf('%-28s %-6s %-8s %-6s %-4s %s', 'ID', '目标', '状态', '优先级', '兜底', '名称'));
        foreach ($rows as $r) {
            out(sprintf(
                '%-28s %-6s %-8s %-6s %-4s %s',
                (string) $r['id'],
                (string) $r['target'],
                (string) $r['status'],
                (string) $r['priority'],
                (int) $r['is_fallback'] === 1 ? '是' : '否',
                (string) $r['name']
            ));
        }
        break;

    case 'on':
    case 'off':
        $site = vb_site($opts);
        $id = (string) ($opts['id'] ?? '');
        if ($id === '') {
            fail('缺少 --id=');
        }
        $v = Variants::update((string) $site['id'], $id, ['status' => $action === 'on' ? 'active' : 'paused']);
        out('变体 ' . $v['id'] . ' 现在是 ' . $v['status']);
        break;

    case 'rm':
        $site = vb_site($opts);
        $id = (string) ($opts['id'] ?? '');
        if ($id === '') {
            fail('缺少 --id=');
        }
        Variants::remove((string) $site['id'], $id);
        out('已删除变体 ' . $id);
        break;

    case 'check':
        $raw = (string) ($opts['conditions'] ?? '');
        if ($raw === '') {
            fail('缺少 --conditions={\'all\':[...]}');
        }
        $conds = json_decode($raw, true);
        if (!is_array($conds)) {
            fail('条件不是合法 JSON');
        }
        $errs = Conditions::validate($conds);
        if ($errs === []) {
            out('条件表达式合法，共 ' . count($conds['all'] ?? []) . ' 条');
        } else {
            foreach ($errs as $e) {
                out('× ' . $e);
            }
            exit(1);
        }
        break;

    case 'test':
        $site = vb_site($opts);
        $entry = vb_entry($site, $opts);
        $ctx = vb_ctx($opts);
        [$v, $from] = Variants::forEntry((string) $site['id'], (string) $entry['id'], $ctx);
        out('上下文：');
        foreach (['device', 'os', 'browser', 'language', 'country', 'region', 'city', 'referrer_host', 'utm_source', 'time', 'day_of_week', 'bucket'] as $k) {
            out(sprintf('  %-14s %s', $k, (string) $ctx[$k]));
        }
        if (isset($opts['bot'])) {
            out('  （提示）--bot 已不参与变体选择：机器判定只用于统计剔除，不能决定内容。');
        }
        if ($ctx['query'] !== []) {
            out('  query          ' . json_encode($ctx['query'], JSON_UNESCAPED_UNICODE));
        }
        out('');
        if ($v === null) {
            out('结果：none —— 没有变体命中，前台使用原内容');
            break;
        }
        out('结果：' . $from . ' —— 命中变体 ' . $v['id'] . '（' . $v['name'] . '）');
        $conds = Variants::conditions($v);
        if (($conds['all'] ?? []) !== []) {
            out('条件逐条：');
            foreach (Conditions::explain($conds, $ctx) as $row) {
                out(sprintf(
                    '  %s %-14s %-12s 期望 %s / 实际 %s',
                    $row['hit'] ? '✓' : '×',
                    $row['field'],
                    $row['op'],
                    json_encode($row['want'], JSON_UNESCAPED_UNICODE),
                    json_encode($row['got'], JSON_UNESCAPED_UNICODE)
                ));
            }
        } else {
            out('条件逐条：（无条件，直接命中）');
        }
        break;

    default:
        out('用法：php bin/variant.php <add|list|on|off|rm|test|check> [--参数=值]');
        out('');
        out('  add     --site= --entry= --name= [--target=entry|block|field] [--ref=] [--conditions=] [--payload=] [--priority=] [--status=] [--fallback]');
        out('  list    --site= [--entry=]');
        out('  on/off  --site= --id=');
        out('  rm      --site= --id=');
        out('  test    --site= --entry= [--country=] [--region=] [--city=] [--device=] [--os=] [--browser=] [--language=] [--referrer=] [--utm-source=] [--day=] [--hour=] [--bucket=] [--q.名字=值]');
        out('  check   --conditions={\'all\':[...]}');
        break;
}
