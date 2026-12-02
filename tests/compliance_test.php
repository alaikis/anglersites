<?php
/**
 * P0 合规底座回归测试：php tests/compliance_test.php [base_url]
 *
 * 覆盖三件事：
 *   1) 分级 × 部署模式的硬校验——受限内容不允许落在共享 SaaS 层
 *   2) 地理门禁——指定地区放行、其他地区 451、位置未知按最严格处理
 *   3) 审计——只记非放行决策，IP 只留 HMAC 摘要，门页不吐真实内容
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

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8100', '/');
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
    $failures[] = $name . ($detail !== '' ? ' —— ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

function skip(string $name, string $why): void
{
    fwrite(STDOUT, "SKIP  {$name}  （{$why}）\n");
}

/** 说 HTTP 拿了什么回来 */
function http(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $h = $headers;
    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $h),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }
    $ctx = stream_context_create($opts);
    $res = @file_get_contents($url, false, $ctx);
    $status = 0;
    $hdrs = [];
    if (isset($http_response_header)) {
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $hdrs[strtolower(trim($k))] = trim($v);
            }
        }
    }
    return ['status' => $status, 'headers' => $hdrs, 'body' => is_string($res) ? $res : ''];
}

// ---------------------------------------------------------------- 1. 结构
$siteCols = Db::columns('sites');
ok('sites 有 rating 列', in_array('rating', $siteCols, true));
ok('sites 有 deployment_mode 列', in_array('deployment_mode', $siteCols, true));
ok('sites 有 geo_mode 列', in_array('geo_mode', $siteCols, true));

$entryCols = Db::columns('entries');
ok('entries 有 rating 列', in_array('rating', $entryCols, true));

foreach (['geo_rules', 'compliance_log'] as $t) {
    $exists = Db::one("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$t]);
    ok('存在表 ' . $t, $exists !== null);
}
foreach (['idx_geo_rules_site', 'idx_geo_rules_entry', 'idx_compliance_log_site', 'idx_compliance_log_month'] as $idx) {
    $exists = Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = ?", [$idx]);
    ok('存在索引 ' . $idx, $exists !== null);
}

// ------------------------------------------------- 2. 分级 × 部署模式硬校验
$threw = false;
try {
    Rating::assert(Rating::RESTRICTED, Deployment::SAAS_SHARED);
} catch (ComplianceException $e) {
    $threw = true;
}
ok('restricted + saas_shared 被拒绝', $threw);

$threw = false;
try {
    Rating::assert(Rating::RESTRICTED, Deployment::TENANT_DOMAIN);
    Rating::assert(Rating::RESTRICTED, Deployment::SELF_HOSTED);
} catch (ComplianceException $e) {
    $threw = true;
}
ok('restricted + 隔离部署被允许', !$threw);

$threw = false;
try {
    Rating::assert(Rating::GENERAL, Deployment::SAAS_SHARED);
} catch (ComplianceException $e) {
    $threw = true;
}
ok('general + saas_shared 被允许', !$threw);

// sensitive（要年龄门/地区限制）同样必须隔离部署，不能落在共享层
$threw = false;
try {
    Rating::assert(Rating::SENSITIVE, Deployment::SAAS_SHARED);
} catch (ComplianceException $e) {
    $threw = true;
}
ok('sensitive + saas_shared 被拒绝', $threw);

// 造一个隔离部署的测试站点
$stamp = date('His') . substr((string) mt_rand(), 0, 4);
$ownerId = (string) (Db::val('SELECT id FROM users LIMIT 1') ?: 'u-compliance-test');
$siteId = Str::ulid();
$slug = 'compliance-test-' . $stamp;
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => $slug,
    'name' => '合规测试站点 ' . $stamp,
    'locale' => 'zh-CN',
    'status' => 'active',
    'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL,
    'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
$site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);
ok('新站点默认 general / saas_shared / geo off',
    (string) $site['rating'] === Rating::GENERAL
    && (string) $site['deployment_mode'] === Deployment::SAAS_SHARED
    && (string) $site['geo_mode'] === GeoPolicy::OFF);

// 共享层改受限：必须抛，且不落库
$threw = false;
try {
    Sites::updateCompliance($siteId, ['rating' => Rating::RESTRICTED]);
} catch (ComplianceException $e) {
    $threw = true;
}
ok('共享层直接改 restricted 被拒绝', $threw);
$after = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);
ok('被拒绝时库里分级没被改掉', (string) $after['rating'] === Rating::GENERAL);

// 先切部署模式再改分级：正常
Sites::updateCompliance($siteId, ['deployment_mode' => Deployment::TENANT_DOMAIN]);
$after = Sites::updateCompliance($siteId, ['rating' => Rating::RESTRICTED, 'geo_mode' => GeoPolicy::ALLOWLIST]);
ok('切到租户域名后可设 restricted', (string) $after['rating'] === Rating::RESTRICTED);
ok('geo_mode 写入成功', (string) $after['geo_mode'] === GeoPolicy::ALLOWLIST);

// 条目级：共享层站点不许把条目设成 restricted
$sharedId = Str::ulid();
Db::insert('sites', [
    'id' => $sharedId,
    'owner_id' => $ownerId,
    'slug' => 'compliance-shared-' . $stamp,
    'name' => '共享层测试站点 ' . $stamp,
    'locale' => 'zh-CN',
    'status' => 'active',
    'quota_media_bytes' => 1048576,
    'rating' => Rating::GENERAL,
    'deployment_mode' => Deployment::SAAS_SHARED,
    'geo_mode' => GeoPolicy::OFF,
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
$collectionId = Str::ulid();
Db::insert('collections', [
    'id' => $collectionId,
    'site_id' => $sharedId,
    'slug' => 'posts',
    'name' => '文章',
    'kind' => 'collection',
    'url_pattern' => '/post/{slug}',
    'created_at' => Str::now(),
]);
$entryId = Str::ulid();
Db::insert('entries', [
    'id' => $entryId,
    'site_id' => $sharedId,
    'collection_id' => $collectionId,
    'slug' => 'secret-post-' . $stamp,
    'status' => 'published',
    'locale' => 'zh-CN',
    'data_json' => json_encode(['title' => 'SECRET-PAYLOAD-XYZ']),
    'draft_json' => json_encode(['title' => 'SECRET-PAYLOAD-XYZ']),
    'rev' => 1,
    'published_at' => Str::now(),
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
$threw = false;
try {
    Entries::setRating($sharedId, $entryId, Rating::RESTRICTED);
} catch (ComplianceException $e) {
    $threw = true;
}
ok('共享层站点不许把条目设成 restricted', $threw);
$e2 = Db::one('SELECT rating FROM entries WHERE id = ?', [$entryId]);
ok('被拒绝时条目分级仍为空（继承站点）', $e2['rating'] === null);

// ------------------------------------------------------- 3. 地理门禁
$caRule = GeoRules::add($siteId, [
    'effect' => 'allow',
    'country' => 'US',
    'region' => 'CA',
]);
$utRule = GeoRules::add($siteId, [
    'effect' => 'block',
    'country' => 'US',
    'region' => 'UT',
    'title' => '该地区暂不提供此内容',
    'message' => '当地法规限制，本站内容不对该州开放。',
]);
$site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);

$dCA = Gate::forSite($site, ['country' => 'US', 'region' => 'CA', 'city' => null, 'source' => 'test']);
ok('US-CA 放行', $dCA['decision'] === 'allow' && $dCA['status'] === 200, json_encode($dCA['decision'] ?? ''));

$dUT = Gate::forSite($site, ['country' => 'US', 'region' => 'UT', 'city' => null, 'source' => 'test']);
ok('US-UT 返回 block', $dUT['decision'] === 'block');
ok('block 用 451 状态码', $dUT['status'] === 451);
ok('命中 Utah 那条规则', $dUT['rule_id'] === $utRule['id']);

$dCA2 = Gate::forSite($site, ['country' => 'US', 'region' => 'TX', 'city' => null, 'source' => 'test']);
ok('白名单模式下无命中的地区被挡住', $dCA2['decision'] === 'block');

$dUnknown = Gate::forSite($site, ['country' => 'ZZ', 'region' => null, 'city' => null, 'source' => 'test']);
ok('位置未知按最严格处理（block）', $dUnknown['decision'] === 'block');
ok('位置未知原因是 unknown_geo', $dUnknown['reason'] === 'unknown_geo');

// 条目级规则优先
$entryOwn = Str::ulid();
Db::insert('entries', [
    'id' => $entryOwn,
    'site_id' => $siteId,
    'collection_id' => $collectionId,
    'slug' => 'entry-rule-' . $stamp,
    'status' => 'published',
    'locale' => 'zh-CN',
    'data_json' => json_encode(['title' => 'Entry level rule']),
    'draft_json' => json_encode(['title' => 'Entry level rule']),
    'rev' => 1,
    'published_at' => Str::now(),
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
GeoRules::add($siteId, ['effect' => 'allow', 'country' => 'US', 'region' => 'UT'], $entryOwn);
$entryRow = Db::one('SELECT * FROM entries WHERE id = ?', [$entryOwn]);
$dEntry = Gate::forEntry($site, $entryRow, ['country' => 'US', 'region' => 'UT', 'city' => null, 'source' => 'test']);
ok('条目级 allow 覆盖站点级 block', $dEntry['decision'] === 'allow');

// 年龄门
$gateRule = GeoRules::add($siteId, ['effect' => 'age_gate', 'country' => 'NL', 'min_age' => 18, 'title' => '年龄确认']);
$dNL = Gate::forSite($site, ['country' => 'NL', 'region' => null, 'city' => null, 'source' => 'test']);
ok('NL 命中年龄门', $dNL['decision'] === 'age_gate' && $dNL['min_age'] === 18);

// ------------------------------------------------------- 4. 门页内容
$pageHtml = Gate::page($site, $dUT);
ok('门页不含真实内容', !str_contains($pageHtml, 'SECRET-PAYLOAD-XYZ'));
ok('门页带 noindex', stripos($pageHtml, 'noindex') !== false);
ok('门页展示规则自定义文案', str_contains($pageHtml, '当地法规限制'));
ok('门页不引用站点模板资源', !str_contains($pageHtml, '<link rel="stylesheet"'));

// ------------------------------------------------------- 5. 审计记录
$before = (int) Db::val('SELECT COUNT(*) FROM compliance_log WHERE site_id = ?', [$siteId]);
ComplianceLog::record($site, $dUT, null, '/post/secret');
$logged = Db::one('SELECT * FROM compliance_log WHERE site_id = ? ORDER BY created_at DESC, id DESC LIMIT 1', [$siteId]);
$afterCount = (int) Db::val('SELECT COUNT(*) FROM compliance_log WHERE site_id = ?', [$siteId]);
ok('block 决策写了一条审计', $afterCount === $before + 1);
ok('审计记录 decision=block', (string) $logged['decision'] === 'block');
ok('审计的 IP 是摘要不是明文',
    preg_match('/^[0-9a-f]{32}$/', (string) ($logged['ip_hash'] ?? '')) === 1,
    'ip_hash=' . var_export($logged['ip_hash'] ?? null, true));
ok('审计带月份分区字段',
    preg_match('/^\d{4}-\d{2}$/', (string) ($logged['month'] ?? '')) === 1,
    'month=' . var_export($logged['month'] ?? null, true));

ComplianceLog::record($site, $dCA, null, '/post/secret');
$afterAllow = (int) Db::val('SELECT COUNT(*) FROM compliance_log WHERE site_id = ?', [$siteId]);
ok('allow 决策不写审计', $afterAllow === $afterCount);

// ------------------------------------------------------- 6. HTTP 层
$alive = http('GET', $base . '/healthz');
if ($alive['status'] !== 200) {
    skip('HTTP 前台回归', '服务未启动（' . $base . '）');
} else {
    $home = http('GET', $base . '/');
    ok('未配置规则的主站首页仍 200', $home['status'] === 200, 'status=' . $home['status']);
}

// ------------------------------------------------------- 清理测试数据
Db::q('DELETE FROM compliance_log WHERE site_id IN (?, ?)', [$siteId, $sharedId]);
Db::q('DELETE FROM geo_rules WHERE site_id IN (?, ?)', [$siteId, $sharedId]);
Db::q('DELETE FROM entries WHERE site_id IN (?, ?)', [$siteId, $sharedId]);
Db::q('DELETE FROM collections WHERE site_id IN (?, ?)', [$siteId, $sharedId]);
Db::q('DELETE FROM sites WHERE id IN (?, ?)', [$siteId, $sharedId]);

fwrite(STDOUT, "\nPASS {$pass}  FAIL {$fail}\n");
if ($fail > 0) {
    fwrite(STDOUT, "失败项：\n");
    foreach ($failures as $f) {
        fwrite(STDOUT, '  - ' . $f . "\n");
    }
    exit(1);
}
fwrite(STDOUT, "COMPLIANCE PASSED\n");
exit(0);
