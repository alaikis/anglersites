<?php
/**
 * 媒体资产与动态暗响应的命令行入口：php bin/response.php <动作> [--参数=值]
 *
 * 资产：
 *   asset:add    新建资产    --site= --name= [--ref=] [--kind=apk|image|video|file] [--media=] [--url=] [--version=] [--entry=]
 *   asset:list   列出资产    --site= [--kind=]
 *   mirror:add   加镜像      --site= --asset=<ref|id> --url= [--weight=100]
 *   mirror:list  列镜像      --site= --asset=<ref|id>
 *   url          打印对外签名地址  --site= --asset=<ref|id> [--ttl=3600]
 *   target       打印真实落地地址  --site= --asset=<ref|id> [--bucket=]
 *
 * 响应槽：
 *   slot:add     新建槽      --site= --name= [--ref=] [--note=]
 *   slot:list    列出槽      --site=
 *   add          新建响应    --site= --slot= --name= --type=download|html|image|video|redirect [--payload='{}'] [--conditions='{"all":[]}'] [--priority=100] [--weight=100] [--status=draft|active|paused] [--fallback]
 *   list         列出响应    --site= --slot=
 *   on/off       启用 / 暂停  --site= --id=
 *   rm           逻辑删除    --site= --id=
 *   test         算一次命中（不上线）  --site= --slot= [--device=] [--os=] [--browser=] [--country=] [--region=] [--language=] [--referrer=] [--bucket=] [--hour=] [--q.k=v ...]
 *   log          最近响应流水  --site= [--limit=30]
 *
 * 为什么要有 CLI：暗响应的命中与否必须能在命令行复现，不能只靠投放到线上去猜。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Doppelganger.php';
require $root . '/app/ResponsePool.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

function out(string $s = ''): void
{
    fwrite(STDOUT, $s . "\n");
}

function fail(string $s): never
{
    fwrite(STDERR, $s . "\n");
    exit(1);
}

/** @return array{0:string,1:array<string,string>} */
function rp_parse(array $argv): array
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

function rp_site(array $opts): array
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

function rp_asset(array $site, array $opts): array
{
    $key = (string) ($opts['asset'] ?? '');
    if ($key === '') {
        fail('缺少 --asset=<ref|id>');
    }
    $asset = Asset::byRef((string) $site['id'], $key) ?? Asset::get((string) $site['id'], $key);
    if ($asset === null) {
        fail('找不到资产：' . $key);
    }
    return $asset;
}

function rp_ctx(array $opts): array
{
    $ctx = [
        'device' => (string) ($opts['device'] ?? 'desktop'),
        'os' => (string) ($opts['os'] ?? 'Windows'),
        'os_version' => (string) ($opts['os-version'] ?? ''),
        'browser' => (string) ($opts['browser'] ?? 'Chrome'),
        'language' => (string) ($opts['language'] ?? 'zh-CN'),
        'country' => (string) ($opts['country'] ?? ''),
        'region' => (string) ($opts['region'] ?? ''),
        'city' => (string) ($opts['city'] ?? ''),
        'referrer_host' => (string) ($opts['referrer'] ?? ''),
        'utm_source' => (string) ($opts['utm-source'] ?? ''),
        'utm_medium' => (string) ($opts['utm-medium'] ?? ''),
        'utm_campaign' => (string) ($opts['utm-campaign'] ?? ''),
        'time' => (string) ($opts['hour'] ?? '12') . ':00',
        'day_of_week' => (int) ($opts['dow'] ?? 1),
        'bucket' => (string) ($opts['bucket'] ?? 'b-000'),
        'is_new_visitor' => (bool) ($opts['new'] ?? false),
        'entry_tag' => null,
        // is_bot 不再进上下文：机器判定只做统计剔除与排查，不能作为分流条件
        'query' => [],
    ];
    foreach ($opts as $k => $v) {
        if (str_starts_with($k, 'q.')) {
            $ctx['query'][substr($k, 2)] = $v;
        }
    }
    return $ctx;
}

[$action, $opts] = rp_parse($argv);

switch ($action) {
    case 'asset:add':
        $site = rp_site($opts);
        $in = [
            'name' => (string) ($opts['name'] ?? ''),
            'ref' => (string) ($opts['ref'] ?? ''),
            'kind' => (string) ($opts['kind'] ?? 'file'),
            'media_id' => ($opts['media'] ?? null) ?: null,
            'external_url' => ($opts['url'] ?? null) ?: null,
            'version_label' => ($opts['version'] ?? null) ?: null,
            'entry_id' => ($opts['entry'] ?? null) ?: null,
        ];
        $row = Asset::create((string) $site['id'], $in);
        out('资产已创建：' . $row['ref'] . ' (' . $row['id'] . ') kind=' . $row['kind'] . ' mime=' . $row['mime'] . ' size=' . $row['size']);
        out('对外地址：' . Asset::publicUrl($row));
        break;

    case 'asset:list':
        $site = rp_site($opts);
        $rows = Asset::listOf((string) $site['id'], (string) ($opts['kind'] ?? ''));
        if ($rows === []) {
            out('（暂无资产）');
            break;
        }
        printf("%-8s %-18s %-8s %-34s %s\n", 'REF', 'ID', 'KIND', 'NAME', 'STATUS');
        foreach ($rows as $r) {
            printf("%-8s %-18s %-8s %-34s %s\n", (string) $r['ref'], (string) $r['id'], (string) $r['kind'], mb_substr((string) $r['name'], 0, 16), (string) $r['status']);
        }
        break;

    case 'mirror:add':
        $site = rp_site($opts);
        $asset = rp_asset($site, $opts);
        $row = Asset::addMirror((string) $site['id'], (string) $asset['id'], (string) ($opts['url'] ?? ''), (int) ($opts['weight'] ?? 100));
        out('镜像已加入：' . $row['url'] . ' weight=' . $row['weight']);
        break;

    case 'mirror:list':
        $site = rp_site($opts);
        $asset = rp_asset($site, $opts);
        $rows = Asset::mirrors((string) $asset['id'], false);
        if ($rows === []) {
            out('（暂无镜像，走站内媒体或外部地址）');
            break;
        }
        foreach ($rows as $r) {
            out(sprintf('%-10s w=%-4d fails=%-2d %s', (string) $r['status'], (int) $r['weight'], (int) $r['fail_count'], (string) $r['url']));
        }
        break;

    case 'url':
        $site = rp_site($opts);
        $asset = rp_asset($site, $opts);
        out(Asset::publicUrl($asset, '', (int) ($opts['ttl'] ?? 3600)));
        break;

    case 'target':
        $site = rp_site($opts);
        $asset = rp_asset($site, $opts);
        try {
            out(Asset::targetUrl($asset, (string) ($opts['bucket'] ?? '')));
        } catch (Throwable $e) {
            fail('没有可用地址：' . $e->getMessage());
        }
        break;

    case 'slot:add':
        $site = rp_site($opts);
        $row = ResponsePool::slotCreate((string) $site['id'], [
            'ref' => (string) ($opts['ref'] ?? ''),
            'name' => (string) ($opts['name'] ?? ''),
            'note' => ($opts['note'] ?? null) ?: null,
        ]);
        out('响应槽已创建：' . $row['ref'] . '，对外入口 /r/' . $row['ref']);
        break;

    case 'slot:list':
        $site = rp_site($opts);
        $rows = ResponsePool::slots((string) $site['id']);
        if ($rows === []) {
            out('（暂无响应槽）');
            break;
        }
        foreach ($rows as $r) {
            $n = Db::val("SELECT COUNT(*) FROM responses WHERE slot_id = ? AND deleted_at IS NULL", [(string) $r['id']]);
            out(sprintf('%-16s %-10s entries=%-3d %s', (string) $r['ref'], (string) $r['status'], (int) $n, (string) $r['name']));
        }
        break;

    case 'add':
        $site = rp_site($opts);
        $in = [
            'slot' => (string) ($opts['slot'] ?? ''),
            'name' => (string) ($opts['name'] ?? ''),
            'type' => (string) ($opts['type'] ?? 'html'),
            'payload_json' => (string) ($opts['payload'] ?? '{}'),
            'conditions_json' => (string) ($opts['conditions'] ?? '{"all":[]}'),
            'priority' => (int) ($opts['priority'] ?? 100),
            'weight' => (int) ($opts['weight'] ?? 100),
            'status' => (string) ($opts['status'] ?? 'draft'),
            'is_fallback' => isset($opts['fallback']) ? 1 : 0,
        ];
        $row = ResponsePool::create((string) $site['id'], $in);
        out('响应已创建：' . $row['id'] . ' type=' . $row['type'] . ' status=' . $row['status'] . ' fallback=' . $row['is_fallback']);
        break;

    case 'list':
        $site = rp_site($opts);
        $slot = ResponsePool::slot((string) $site['id'], (string) ($opts['slot'] ?? ''));
        if ($slot === null) {
            fail('找不到响应槽：' . (string) ($opts['slot'] ?? ''));
        }
        $rows = ResponsePool::listOf((string) $site['id'], (string) $slot['id']);
        if ($rows === []) {
            out('（该槽暂无响应）');
            break;
        }
        foreach ($rows as $r) {
            out(sprintf(
                '%-18s %-9s %-6s %-8s p=%-5d w=%-4d hits=%-5d %s',
                (string) $r['id'],
                (string) $r['type'],
                (string) $r['status'],
                (int) $r['is_fallback'] === 1 ? 'FALLBACK' : 'COND',
                (int) $r['priority'],
                (int) $r['weight'],
                (int) $r['hit_count'],
                (string) $r['name']
            ));
        }
        break;

    case 'on':
    case 'off':
        $site = rp_site($opts);
        $id = (string) ($opts['id'] ?? '');
        if ($id === '') {
            fail('缺少 --id=');
        }
        ResponsePool::update((string) $site['id'], $id, ['status' => $action === 'on' ? 'active' : 'paused']);
        out('已' . ($action === 'on' ? '启用' : '暂停') . '：' . $id);
        break;

    case 'rm':
        $site = rp_site($opts);
        $id = (string) ($opts['id'] ?? '');
        if ($id === '') {
            fail('缺少 --id=');
        }
        ResponsePool::remove((string) $site['id'], $id);
        out('已删除：' . $id);
        break;

    case 'test':
        $site = rp_site($opts);
        $slot = ResponsePool::slot((string) $site['id'], (string) ($opts['slot'] ?? ''));
        if ($slot === null) {
            fail('找不到响应槽：' . (string) ($opts['slot'] ?? ''));
        }
        $ctx = rp_ctx($opts);
        Context::preset($ctx);
        $rows = ResponsePool::explain((string) $site['id'], (string) $slot['id'], $ctx);
        foreach ($rows as $r) {
            $mark = $r['is_fallback'] ? 'FALLBACK' : ($r['matched'] ? 'HIT' : 'miss');
            out(sprintf('%-8s %-9s p=%-5d %-8s %s', $mark, $r['type'], $r['priority'], $r['status'], $r['name']));
        }
        [$pick, $source] = ResponsePool::resolve((string) $site['id'], (string) $slot['id'], $ctx);
        out('---');
        if ($pick === null) {
            out('结果：无响应（none）');
        } else {
            out('结果：' . $source . ' → ' . (string) $pick['type'] . ' / ' . (string) $pick['name'] . ' (' . (string) $pick['id'] . ')');
        }
        break;

    case 'log':
        $site = rp_site($opts);
        $onlyHuman = (string) ($opts['human'] ?? '') === '1';
        $rows = ResponsePool::recentEvents((string) $site['id'], (int) ($opts['limit'] ?? 30), $onlyHuman);
        if ($rows === []) {
            out('（暂无流水）');
            break;
        }
        if ($onlyHuman) {
            out('口径：只看真人流量（--human=1）');
        }
        out('列：时间 / 决策 / 状态 / 地区 / 判定档位 / 风险分 / 路径 · 原因');
        foreach ($rows as $r) {
            $band = (string) ($r['risk_band'] ?? '');
            out(sprintf(
                '%s %-10s %-3d %-2s %-13s %-6s %s %s',
                (string) $r['created_at'],
                (string) $r['decision'],
                (int) $r['status'],
                (string) $r['country'],
                (string) ($r['bot_kind'] ?? '') === '' ? 'unknown' : (string) $r['bot_kind'],
                (int) ($r['risk_score'] ?? 0) . '/' . ($band === '' ? '-' : $band),
                (string) ($r['path'] ?? ''),
                (string) ($r['bot_reason'] ?? '') === '' ? '' : '· ' . (string) $r['bot_reason']
            ));
        }
        break;

    case 'bot:stats':
        $site = rp_site($opts);
        $s = ResponsePool::botStats((string) $site['id'], (int) ($opts['days'] ?? 7));
        out('站点：' . (string) $site['name'] . '（近 ' . $s['days'] . ' 天）');
        out('总访问 ' . $s['total'] . ' · 真人 ' . $s['human'] . ' · 机器 ' . $s['machine'] . ' · 真人占比 ' . round($s['human_ratio'] * 100, 1) . '%');
        if ($s['kinds'] !== []) {
            out('');
            out('按档位：');
            foreach ($s['kinds'] as $k => $n) {
                out(sprintf('  %-14s %d', $k, $n));
            }
        }
        if ($s['platforms'] !== []) {
            out('');
            out('按抓取方（最近一次）：');
            foreach ($s['platforms'] as $p => $info) {
                out(sprintf('  %-14s %-5d %s', $p, $info['count'], $info['last']));
            }
        }
        break;

    case 'bot:check':
        // 排查单条请求：给 UA 和 IP，看判定结果与命中原因
        $ua = (string) ($opts['ua'] ?? '');
        $ip = (string) ($opts['ip'] ?? '');
        if ($ua === '') {
            fail('用法：php bin/response.php bot:check --ua="Mozilla/5.0 ..." [--ip=1.2.3.4]');
        }
        Bot::flush();
        $r = Bot::detect($ua, [], $ip === '' ? null : $ip, (string) ($opts['rdns'] ?? '1') !== '0');
        out('判定：' . Bot::explain($r));
        out('档位：' . $r['kind'] . '（可信度 ' . $r['score'] . '/100）');
        out('自证：' . ($r['verified'] ? '已通过反向 DNS 校验' : '未通过校验，仅凭 UA 自报'));
        out('用途提醒：该结果只用于统计剔除与排查，不能作为内容分流条件。');
        break;

    case 'risk:stats':
        $site = rp_site($opts);
        $s = ResponsePool::riskStats((string) $site['id'], (int) ($opts['days'] ?? 7));
        out('站点：' . (string) $site['name'] . '（近 ' . $s['days'] . ' 天）');
        out('已评分 ' . $s['total'] . ' 条 · 平均 ' . $s['avg'] . ' 分 · 最高 ' . $s['max'] . ' 分');
        if ($s['total'] === 0) {
            out('（暂无流水）');
            break;
        }
        out('');
        out('按风险档：');
        foreach (['high', 'medium', 'low', 'unknown'] as $b) {
            $n = (int) ($s['bands'][$b] ?? 0);
            if ($n === 0) {
                continue;
            }
            out(sprintf('  %-8s %-6d %s', $b, $n, Risk::label($b)));
        }
        if ($s['top_parts'] !== []) {
            out('');
            out('高风险事件的加分来源（前 8）：');
            foreach (array_slice($s['top_parts'], 0, 8, true) as $k => $v) {
                out(sprintf('  %-34s +%d', (string) $k, (int) $v));
            }
        }
        out('');
        out('用途提醒：风险分只用于统计剔除与排查，不作为内容分流条件。');
        break;

    case 'risk:high':
        $site = rp_site($opts);
        $rows = ResponsePool::highRiskEvents((string) $site['id'], (int) ($opts['limit'] ?? 30), (int) ($opts['min'] ?? Risk::BAND_HIGH));
        if ($rows === []) {
            out('（没有达到阈值的流水）');
            break;
        }
        foreach ($rows as $r) {
            out(sprintf(
                '%s %-3d %-6s %-13s %s %s',
                (string) $r['created_at'],
                (int) ($r['risk_score'] ?? 0),
                (string) ($r['risk_band'] ?? ''),
                (string) ($r['bot_kind'] ?? ''),
                (string) ($r['path'] ?? ''),
                (string) ($r['risk_parts'] ?? '')
            ));
        }
        out('');
        out('用途提醒：高风险只用于排查，不能拿去做内容分流。');
        break;

    case 'risk:check':
        // 现场给一条请求打分，看分项构成（不读历史、不落库）
        $ua = (string) ($opts['ua'] ?? '');
        if ($ua === '') {
            fail('用法：php bin/response.php risk:check --ua="Mozilla/5.0 ..." [--ip=1.2.3.4] [--accept=text/html] [--lang=zh-CN] [--sec-fetch=1] [--ch-ua=1] [--rdns=0]');
        }
        $server = [
            'HTTP_USER_AGENT' => $ua,
            'REMOTE_ADDR' => (string) ($opts['ip'] ?? ''),
        ];
        if (isset($opts['accept'])) {
            $server['HTTP_ACCEPT'] = (string) $opts['accept'];
        }
        if (isset($opts['lang'])) {
            $server['HTTP_ACCEPT_LANGUAGE'] = (string) $opts['lang'];
        }
        if ((string) ($opts['sec-fetch'] ?? '') !== '') {
            $server['HTTP_SEC_FETCH_MODE'] = (string) $opts['sec-fetch'];
        }
        if ((string) ($opts['ch-ua'] ?? '') !== '') {
            $server['HTTP_SEC_CH_UA'] = (string) $opts['ch-ua'];
        }
        Bot::flush();
        $bot = Bot::detect($ua, $server, (string) ($opts['ip'] ?? ''), (string) ($opts['rdns'] ?? '1') !== '0');
        $risk = Risk::evaluate($bot, $server, '');
        out('判定：' . Bot::explain($bot));
        out('风险分：' . $risk['score'] . '/100（' . Risk::label($risk['band']) . '）');
        if ($risk['parts'] !== []) {
            out('分项：');
            foreach ($risk['parts'] as $k => $v) {
                out(sprintf('  %-34s +%d', (string) $k, (int) $v));
            }
        }
        out('弱指纹：' . $risk['fp_weak']);
        out('用途提醒：风险分只用于统计剔除与排查，不能作为内容分流条件。');
        break;

    case 'doppel:seed':
        $site = rp_site($opts);
        $slot = ResponsePool::slot((string) $site['id'], (string) ($opts['slot'] ?? ''));
        if ($slot === null) {
            fail('找不到响应槽：' . (string) ($opts['slot'] ?? ''));
        }
        $ctx = rp_ctx($opts);
        $dims = Doppelganger::seedsOf($slot);
        $seed = Doppelganger::seedOf($ctx, $dims);
        out('分身池：' . (string) $slot['ref'] . '（' . (string) $slot['id'] . '）');
        out('种子维度：' . implode(',', $dims));
        out('实际取值：' . $seed['source'] . ($seed['degraded'] ? '（已降级）' : ''));
        out('稳定种子：' . ($seed['seed'] === '' ? '（空，取池内首个）' : $seed['seed']));
        break;

    case 'doppel:sticky':
        $site = rp_site($opts);
        $slot = ResponsePool::slot((string) $site['id'], (string) ($opts['slot'] ?? ''));
        if ($slot === null) {
            fail('找不到响应槽：' . (string) ($opts['slot'] ?? ''));
        }
        $dfid = (string) ($opts['dfid'] ?? '');
        if ($dfid !== '') {
            $hit = Doppelganger::recall((string) $slot['id'], $dfid);
            out($hit === null ? '无绑定：' . $dfid : '绑定：' . $dfid . ' → ' . $hit);
            break;
        }
        $n = (int) Db::val('SELECT COUNT(*) FROM doppel_sticky WHERE slot_id = ?', [(string) $slot['id']]);
        out('粘性绑定条数：' . $n);
        $rows = Db::all(
            'SELECT * FROM doppel_sticky WHERE slot_id = ? ORDER BY updated_at DESC LIMIT 20',
            [(string) $slot['id']]
        );
        foreach ($rows as $r) {
            out(sprintf('%s  %s…  → %s', (string) $r['updated_at'], substr((string) $r['sticky_key'], 0, 10), (string) $r['response_id']));
        }
        break;

    case 'slot:seed':
        $site = rp_site($opts);
        $slot = ResponsePool::slot((string) $site['id'], (string) ($opts['slot'] ?? ''));
        if ($slot === null) {
            fail('找不到响应槽：' . (string) ($opts['slot'] ?? ''));
        }
        $raw = trim((string) ($opts['seeds'] ?? ''));
        if ($raw === '') {
            out('当前种子维度：' . implode(',', Doppelganger::seedsOf($slot)));
            out('可选维度：' . implode(', ', Doppelganger::SEEDS));
            break;
        }
        $dims = [];
        foreach (array_map('trim', explode(',', $raw)) as $d) {
            if (in_array($d, Doppelganger::SEEDS, true) && !in_array($d, $dims, true)) {
                $dims[] = $d;
            }
        }
        if ($dims === []) {
            fail('种子维度无效，可选：' . implode(', ', Doppelganger::SEEDS));
        }
        Db::update('response_slots', ['seed_json' => json_encode($dims, JSON_UNESCAPED_UNICODE)], 'id = :id', ['id' => (string) $slot['id']]);
        out('已更新种子维度：' . implode(',', $dims));
        break;

    case 'group:policy':
        $site = rp_site($opts);
        $slot = ResponsePool::slot((string) $site['id'], (string) ($opts['slot'] ?? ''));
        if ($slot === null) {
            fail('找不到响应槽：' . (string) ($opts['slot'] ?? ''));
        }
        $key = (string) ($opts['key'] ?? 'default');
        $g = Db::one(
            'SELECT * FROM response_groups WHERE slot_id = ? AND group_key = ? AND deleted_at IS NULL',
            [(string) $slot['id'], $key]
        );
        if ($g === null) {
            fail('分身池不存在：' . $key);
        }
        $policy = trim((string) ($opts['policy'] ?? ''));
        if ($policy === '') {
            out('分身池 ' . $key . ' 当前策略：' . Doppelganger::policyOf($g));
            out('可选策略：' . implode(', ', Doppelganger::POLICIES));
            break;
        }
        ResponsePool::groupSave((string) $site['id'], (string) $slot['id'], $key, [
            'name' => (string) $g['name'],
            'priority' => (int) $g['priority'],
            'conditions_json' => (string) $g['conditions_json'],
            'status' => (string) $g['status'],
            'policy' => $policy,
        ]);
        out('已切换策略：' . $key . ' → ' . Doppelganger::policyOf(['policy' => $policy]));
        break;

    default:
        out('用法：php bin/response.php <动作> [--参数=值]');
        out('动作：asset:add asset:list mirror:add mirror:list url target slot:add slot:list slot:seed add list on off rm test log');
        out('影分身：doppel:seed doppel:sticky group:policy');
        out('流量观测：');
        out('  log --site=标识 [--limit=30] [--human=1]   最近流水；--human=1 只看真人');
        out('  bot:stats --site=标识 [--days=7]           在某个站点看流量构成（真人/机器/档位/抓取平台）');
        out('  bot:check --ua="..." [--ip=x.x.x.x] [--rdns=0]  给一个 UA 现场判定，排查用');
        out('  risk:stats --site=标识 [--days=7]  看风险分档分布与高分来源');
        out('  risk:high --site=标识 [--limit=30] [--min=65]  看高风险流水');
        out('  risk:check --ua="..." [--ip=x.x.x.x]  现场给一条请求打分，排查用');
        out('注意：机器判定只用于统计剔除与流量排查，不作为内容分流条件。');
        break;
}
