<?php
/**
 * 合规底座的命令行入口：php bin/compliance.php <动作> [--参数=值]
 *
 * 动作：
 *   site:set    站点分级/部署模式/地理策略      --site=<slug|id> --rating= --mode= --geo=
 *   site:show   查看站点合规配置与规则数        --site=<slug|id>
 *   rule:add    加一条地理规则                  --site= --effect= --country= [--region=] [--city=] [--entry=] [--min-age=] [--title=] [--message=]
 *   rule:list   列出规则                        --site=
 *   rule:on     启用规则                        --site= --id=
 *   rule:off    停用规则                        --site= --id=
 *   rule:rm     逻辑删除规则                    --site= --id=
 *   log         查看最近的合规决策              --site= [--limit=20]
 *   prune       清理 90 天前的决策记录          [--days=90]
 *   check       对给定定位算一次决策（不上线）  --site= --country=US [--region=CA] [--city=] [--path=/]
 *
 * 为什么要有这个 CLI：分级与部署模式的组合、地区放行与否，必须在命令行就能复现和断言，
 * 不能只靠点后台看效果。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);

/** @return array{0:string,1:array<string,string>} */
function cli_parse(array $argv): array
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

/** 站点定位：slug 或 id */
function cli_site(array $opts): array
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

[$action, $opts] = cli_parse($argv);

switch ($action) {
    case 'site:set':
        $site = cli_site($opts);
        $patch = [];
        if (isset($opts['rating'])) {
            $patch['rating'] = $opts['rating'];
        }
        if (isset($opts['mode'])) {
            $patch['deployment_mode'] = $opts['mode'];
        }
        if (isset($opts['geo'])) {
            $patch['geo_mode'] = $opts['geo'];
        }
        if ($patch === []) {
            fail('至少给一个：--rating / --mode / --geo');
        }
        try {
            $after = Sites::updateCompliance((string) $site['id'], $patch);
        } catch (ComplianceException $e) {
            fail('拒绝写入：' . $e->getMessage());
        }
        out('已更新站点 ' . $site['slug']);
        out('  分级：' . Rating::label((string) $after['rating']));
        out('  部署模式：' . Deployment::label((string) $after['deployment_mode']));
        out('  地理策略：' . ((string) $after['geo_mode'] === GeoPolicy::ALLOWLIST ? '白名单' : '关闭'));
        break;

    case 'site:show':
        $site = cli_site($opts);
        $rules = GeoRules::listOf((string) $site['id']);
        out('站点 ' . $site['slug'] . '（' . $site['id'] . '）');
        out('  分级：' . Rating::label((string) ($site['rating'] ?? '')));
        out('  部署模式：' . Deployment::label((string) ($site['deployment_mode'] ?? '')));
        out('  地理策略：' . ((string) ($site['geo_mode'] ?? '') === GeoPolicy::ALLOWLIST ? '白名单' : '关闭'));
        out('  地理规则：' . count($rules) . ' 条');
        $err = Rating::check((string) ($site['rating'] ?? ''), (string) ($site['deployment_mode'] ?? ''));
        out('  组合校验：' . ($err === null ? '通过' : '不通过 —— ' . $err));
        break;

    case 'rule:add':
        $site = cli_site($opts);
        $entryId = (string) ($opts['entry'] ?? '');
        if ($entryId !== '') {
            $ok = Db::one('SELECT id FROM entries WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$entryId, (string) $site['id']]);
            if (!$ok) {
                fail('条目不存在或不属于该站点：' . $entryId);
            }
        }
        try {
            $rule = GeoRules::add((string) $site['id'], [
                'effect' => (string) ($opts['effect'] ?? 'block'),
                'country' => (string) ($opts['country'] ?? '*'),
                'region' => (string) ($opts['region'] ?? ''),
                'city' => (string) ($opts['city'] ?? ''),
                'min_age' => (string) ($opts['min-age'] ?? '0'),
                'title' => (string) ($opts['title'] ?? ''),
                'message' => (string) ($opts['message'] ?? ''),
            ], $entryId === '' ? null : $entryId);
        } catch (ComplianceException $e) {
            fail('规则不合法：' . $e->getMessage());
        }
        out('已添加规则 ' . $rule['id']);
        out('  作用域：' . ($rule['entry_id'] ? '条目 ' . $rule['entry_id'] : '整个站点'));
        out('  效果：' . (GeoRules::effects()[(string) $rule['effect']] ?? $rule['effect']));
        out('  位置：' . trim((string) $rule['country'] . ' ' . (string) ($rule['region'] ?? '') . ' ' . (string) ($rule['city'] ?? '')));
        break;

    case 'rule:list':
        $site = cli_site($opts);
        $rules = GeoRules::listOf((string) $site['id']);
        if ($rules === []) {
            out('（没有规则）');
            break;
        }
        foreach ($rules as $r) {
            $scope = $r['entry_id'] ? 'entry:' . $r['entry_id'] : 'site';
            out(sprintf(
                '%s  %-9s %-6s %-4s%-5s%-12s %s%s',
                $r['id'],
                (string) $r['effect'],
                $scope,
                (string) $r['country'],
                (string) ($r['region'] ?? ''),
                (string) ($r['city'] ?? ''),
                ((int) $r['enabled'] === 1 ? 'enabled' : 'disabled'),
                ((int) ($r['min_age'] ?? 0) > 0 ? ' min_age=' . (int) $r['min_age'] : '')
            ));
        }
        break;

    case 'rule:on':
    case 'rule:off':
        $site = cli_site($opts);
        $id = (string) ($opts['id'] ?? '');
        if ($id === '') {
            fail('缺少 --id=<规则ID>');
        }
        GeoRules::setEnabled((string) $site['id'], $id, $action === 'rule:on');
        out('规则 ' . $id . ' 已' . ($action === 'rule:on' ? '启用' : '停用'));
        break;

    case 'rule:rm':
        $site = cli_site($opts);
        $id = (string) ($opts['id'] ?? '');
        if ($id === '') {
            fail('缺少 --id=<规则ID>');
        }
        GeoRules::remove((string) $site['id'], $id);
        out('规则 ' . $id . ' 已删除（逻辑删除）');
        break;

    case 'log':
        $site = cli_site($opts);
        $rows = ComplianceLog::recent((string) $site['id'], (int) ($opts['limit'] ?? 20));
        if ($rows === []) {
            out('（没有决策记录）');
            break;
        }
        foreach ($rows as $r) {
            out(sprintf(
                '%s  %-9s %-24s %-3s%-4s%-10s %s',
                (string) $r['created_at'],
                (string) $r['decision'],
                (string) $r['reason'],
                (string) $r['country'],
                (string) ($r['region'] ?? ''),
                (string) ($r['city'] ?? ''),
                (string) $r['path']
            ));
        }
        break;

    case 'prune':
        $n = ComplianceLog::prune((int) ($opts['days'] ?? 90));
        out('已清理 ' . $n . ' 条过期决策记录');
        break;

    case 'check':
        $site = cli_site($opts);
        $country = strtoupper((string) ($opts['country'] ?? ''));
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            fail('--country 需要两位 ISO 代码，例如 --country=US');
        }
        $geo = [
            'country' => $country,
            'region' => isset($opts['region']) ? Geo::normRegion($opts['region']) : null,
            'city' => isset($opts['city']) ? Geo::normCity($opts['city']) : null,
            'source' => 'cli',
        ];
        $d = Gate::forSite($site, $geo);
        $entryId = (string) ($opts['entry'] ?? '');
        if ($entryId !== '') {
            $entry = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ?', [$entryId, (string) $site['id']]);
            if (!$entry) {
                fail('条目不存在或不属于该站点：' . $entryId);
            }
            $d = Gate::forEntry($site, $entry, $geo);
        }
        out('站点：' . $site['slug'] . '（' . Rating::label((string) ($site['rating'] ?? '')) . ' / ' . Deployment::label((string) ($site['deployment_mode'] ?? '')) . '）');
        out('定位：' . $country . (isset($opts['region']) ? ' · ' . Geo::normRegion($opts['region']) : '') . (isset($opts['city']) ? ' · ' . Geo::normCity($opts['city']) : ''));
        out('决策：' . $d['decision'] . '（HTTP ' . $d['status'] . '，' . $d['reason'] . '）');
        if ($d['rule_id'] !== null) {
            out('命中规则：' . $d['rule_id']);
        }
        break;

    default:
        out('用法：php bin/compliance.php <动作> [--参数=值]');
        out('');
        out('  site:set    --site=<slug|id> [--rating=general|sensitive|restricted] [--mode=saas_shared|tenant_domain|self_hosted] [--geo=off|allowlist]');
        out('  site:show   --site=<slug|id>');
        out('  rule:add    --site= --effect=allow|block|age_gate|notice --country=US [--region=CA] [--city=] [--entry=] [--min-age=] [--title=] [--message=]');
        out('  rule:list   --site=<slug|id>');
        out('  rule:on|rule:off|rule:rm  --site=<slug|id> --id=<规则ID>');
        out('  log         --site=<slug|id> [--limit=20]');
        out('  prune       [--days=90]');
        out('  check       --site=<slug|id> --country=US [--region=CA] [--entry=<条目ID>]');
        exit(0);
}
