<?php
/**
 * P1 条件引擎回归测试：php tests/variant_test.php [base_url]
 *
 * 覆盖四件事：
 *   1) 条件 DSL——白名单、操作符、AND/OR 语义，脏字段一律拒绝
 *   2) 命中顺序——优先级高的先命中，平手按创建早的算，都不中就退兜底
 *   3) 兜底语义——没有变体时页面一个字节都不变（这是上线红线）
 *   4) 渲染接入——命中后正文换掉，X-Variant 头对得上
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Variants.php';
require $root . '/app/Render.php';
require $root . '/app/Templates.php';
require $root . '/app/Blocks.php';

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

function http(string $method, string $url, array $headers = []): array
{
    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ],
    ];
    $res = @file_get_contents($url, false, stream_context_create($opts));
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

/** 一个普通上下文，按需覆盖 */
function ctx(array $over = []): array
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
        'time' => '2026-12-02T10:00',
        'day_of_week' => 3,
        'bucket' => 'A',
        'is_new_visitor' => false,
        'entry_tag' => '',
        'is_bot' => 'human',
        'query' => [],
    ], $over);
}

$stamp = (string) time() . substr((string) random_int(1000, 9999), 0, 2);
$siteId = '';
$domain = 'variant-' . $stamp . '.test';

// ---------------------------------------------------------------- 1. 结构
$tbl = Db::one("SELECT name FROM sqlite_master WHERE type='table' AND name = 'variants'");
ok('存在表 variants', $tbl !== null);
foreach (['idx_variants_site', 'idx_variants_entry', 'idx_variants_priority'] as $idx) {
    $row = Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = ?", [$idx]);
    ok('存在索引 ' . $idx, $row !== null);
}
$vcol = Db::columns('variants');
foreach (['site_id', 'entry_id', 'target', 'target_ref', 'priority', 'status', 'is_fallback', 'conditions_json', 'payload_json', 'hit_count'] as $c) {
    ok('variants 有列 ' . $c, in_array($c, $vcol, true));
}

// ------------------------------------------------------- 2. 条件 DSL 校验
$good = ['all' => [
    ['field' => 'country', 'op' => 'in', 'value' => ['ES', 'PT']],
    ['field' => 'device', 'op' => 'eq', 'value' => 'mobile'],
]];
ok('合法条件通过校验', Conditions::validate($good) === []);

$bad1 = ['all' => [['field' => 'user_agent_raw', 'op' => 'contains', 'value' => 'okhttp']]];
ok('拒绝 UA 原文字段', Conditions::validate($bad1) !== []);

$bad2 = ['all' => [['field' => 'is_reviewer', 'op' => 'is_true']]];
ok('拒绝审核员字段', Conditions::validate($bad2) !== []);

$bad3 = ['all' => [['field' => 'device', 'op' => 'regex', 'value' => '.*']]];
ok('拒绝正则操作符', Conditions::validate($bad3) !== []);

$bad4 = ['any' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]];
ok('拒绝顶层 any', Conditions::validate($bad4) !== []);

ok('允许 query.* 字段', Conditions::validate(['all' => [['field' => 'query.ref', 'op' => 'eq', 'value' => 'ad1']]]) === []);

$threw = false;
try {
    Conditions::assert($bad1);
} catch (ConditionsException $e) {
    $threw = true;
}
ok('assert 遇到脏字段会抛异常', $threw);

// ----------------------------------------------------------- 3. 命中语义
ok('eq 命中', Conditions::matches(['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'mobile']]], ctx()));
ok('eq 不命中', !Conditions::matches(['all' => [['field' => 'device', 'op' => 'eq', 'value' => 'desktop']]], ctx()));
ok('in 命中', Conditions::matches(['all' => [['field' => 'country', 'op' => 'in', 'value' => ['ES', 'PT']]]], ctx()));
ok('not_in 命中', Conditions::matches(['all' => [['field' => 'country', 'op' => 'not_in', 'value' => ['DE']]]], ctx()));
ok('starts_with 命中', Conditions::matches(['all' => [['field' => 'language', 'op' => 'starts_with', 'value' => 'es']]], ctx()));
ok('contains 命中', Conditions::matches(['all' => [['field' => 'referrer_host', 'op' => 'contains', 'value' => 'facebook']]], ctx(['referrer_host' => 'm.facebook.com'])));
ok('between 命中（星期）', Conditions::matches(['all' => [['field' => 'day_of_week', 'op' => 'between', 'value' => [1, 5]]]], ctx()));
ok('between 不命中', !Conditions::matches(['all' => [['field' => 'day_of_week', 'op' => 'between', 'value' => [6, 7]]]], ctx()));
ok('query.* 命中', Conditions::matches(['all' => [['field' => 'query.ref', 'op' => 'eq', 'value' => 'ad1']]], ctx(['query' => ['ref' => 'ad1']])));
ok('AND：两条全中', Conditions::matches(['all' => [
    ['field' => 'country', 'op' => 'eq', 'value' => 'ES'],
    ['field' => 'device', 'op' => 'eq', 'value' => 'mobile'],
]], ctx()));
ok('AND：一条不中就整体不中', !Conditions::matches(['all' => [
    ['field' => 'country', 'op' => 'eq', 'value' => 'ES'],
    ['field' => 'device', 'op' => 'eq', 'value' => 'desktop'],
]], ctx()));
ok('OR：value 数组任一命中', Conditions::matches(['all' => [['field' => 'device', 'op' => 'eq', 'value' => ['desktop', 'mobile']]]], ctx()));
ok('空条件视为命中', Conditions::matches(['all' => []], ctx()));

$explain = Conditions::explain(['all' => [
    ['field' => 'country', 'op' => 'eq', 'value' => 'ES'],
    ['field' => 'device', 'op' => 'eq', 'value' => 'desktop'],
]], ctx());
ok('explain 逐条给 hit 标记', count($explain) === 2 && $explain[0]['hit'] === true && $explain[1]['hit'] === false);

// ------------------------------------------------- 4. 站点与数据（准备）
$ownerId = (string) Db::val('SELECT id FROM users ORDER BY created_at ASC LIMIT 1');
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId,
        'email' => 'variant-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'variant tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => 'variant-site-' . $stamp,
    'name' => '变体测试站',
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
    'hostname' => $domain,
    'role' => 'primary',
    'is_primary' => 1,
    'cf_status' => 'active',
    'ssl_status' => 'active',
    'created_at' => Str::now(),
]);
$collectionId = Str::ulid();
Db::insert('collections', [
    'id' => $collectionId,
    'site_id' => $siteId,
    'slug' => 'posts',
    'name' => '文章',
    'kind' => 'collection',
    'url_pattern' => '/post/{slug}',
    'created_at' => Str::now(),
]);
$slug = 'variant-post-' . $stamp;
$entryId = Str::ulid();
Db::insert('entries', [
    'id' => $entryId,
    'site_id' => $siteId,
    'collection_id' => $collectionId,
    'slug' => $slug,
    'status' => 'published',
    'locale' => 'zh-CN',
    'rating' => null,
    'data_json' => json_encode(['title' => 'ORIGINAL-TITLE', 'body' => 'ORIGINAL-BODY-TEXT']),
    'draft_json' => json_encode(['title' => 'ORIGINAL-TITLE', 'body' => 'ORIGINAL-BODY-TEXT']),
    'rev' => 1,
    'published_at' => Str::now(),
    'created_at' => Str::now(),
    'updated_at' => Str::now(),
]);
$site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);
$entry = Entries::decorate(Db::one('SELECT * FROM entries WHERE id = ?', [$entryId]));

// ------------------------------------------------------- 5. 无变体＝不变
[$v0, $from0] = Variants::forEntry($siteId, $entryId, ctx());
ok('没有变体时 resolve 返回 none', $v0 === null && $from0 === 'none');
$same = Variants::apply($entry, null);
ok('没有变体时 apply 原样返回', $same === $entry);

// ----------------------------------------------------------- 6. 命中顺序
$lowPri = Variants::create($siteId, [
    'entry_id' => $entryId,
    'target' => 'entry',
    'name' => '低优先级',
    'priority' => 10,
    'status' => 'active',
    'conditions_json' => '{"all":[]}',
    'payload_json' => '{"title":"LOW-PRIORITY-TITLE"}',
]);
$highPri = Variants::create($siteId, [
    'entry_id' => $entryId,
    'target' => 'entry',
    'name' => '高优先级',
    'priority' => 90,
    'status' => 'active',
    'conditions_json' => '{"all":[{"field":"language","op":"starts_with","value":"es"}]}',
    'payload_json' => '{"title":"HIGH-PRIORITY-TITLE","body":"VARIANT-BODY-TEXT"}',
]);
[$hit, $from] = Variants::forEntry($siteId, $entryId, ctx());
ok('优先级高的先命中', $hit !== null && (string) $hit['id'] === (string) $highPri['id'], $from);
ok('命中来源标记为 variant', $from === 'variant');
[$hit2, $from2] = Variants::forEntry($siteId, $entryId, ctx(['language' => 'de-de']));
ok('条件不满足时退到下一条命中', $hit2 !== null && (string) $hit2['id'] === (string) $lowPri['id']);
ok('降级后来源仍是 variant', $from2 === 'variant');

$applied = Variants::apply($entry, $highPri);
ok('apply 换掉标题', (string) $applied['data']['title'] === 'HIGH-PRIORITY-TITLE');
ok('apply 换掉正文', (string) $applied['data']['body'] === 'VARIANT-BODY-TEXT');
ok('apply 挂上变体标记', isset($applied['_variant']['id']) && $applied['_variant']['id'] === (string) $highPri['id']);
ok('apply 不改原条目', (string) $entry['data']['title'] === 'ORIGINAL-TITLE');

$fb = Variants::create($siteId, [
    'entry_id' => $entryId,
    'target' => 'entry',
    'name' => '兜底变体',
    'priority' => 1,
    'status' => 'active',
    'is_fallback' => 1,
    'conditions_json' => '{"all":[]}',
    'payload_json' => '{"title":"FALLBACK-TITLE"}',
]);
Variants::update($siteId, (string) $lowPri['id'], ['status' => 'paused']);
Variants::update($siteId, (string) $highPri['id'], ['status' => 'paused']);
Variants::flush();
[$hit3, $from3] = Variants::forEntry($siteId, $entryId, ctx());
ok('全暂停后走兜底变体', $hit3 !== null && (string) $hit3['id'] === (string) $fb['id']);
ok('兜底来源标记为 fallback', $from3 === 'fallback');

Variants::update($siteId, (string) $fb['id'], ['status' => 'paused']);
Variants::flush();
[$hit4, $from4] = Variants::forEntry($siteId, $entryId, ctx());
ok('兜底也暂停后彻底回退原内容', $hit4 === null && $from4 === 'none');

// --------------------------------------------------------- 7. 写入校验
$threw = false;
try {
    Variants::create($siteId, ['entry_id' => $entryId, 'target' => 'entry', 'name' => '', 'status' => 'active']);
} catch (HttpError $e) {
    $threw = true;
}
ok('拒绝空名称', $threw);

$threw = false;
try {
    Variants::create($siteId, ['entry_id' => $entryId, 'target' => 'block', 'name' => '块变体', 'status' => 'active']);
} catch (HttpError $e) {
    $threw = true;
}
ok('block 变体必须给 target_ref', $threw);

$threw = false;
try {
    Variants::create($siteId, [
        'entry_id' => $entryId,
        'target' => 'entry',
        'name' => '脏条件',
        'status' => 'active',
        'conditions_json' => '{"all":[{"field":"user_agent_raw","op":"eq","value":"x"}]}',
    ]);
} catch (ConditionsException $e) {
    $threw = true;
}
ok('写入时挡掉 UA 原文字段', $threw);

// ---------------------------------------------------------- 8. 块级变体
$blk = Variants::create($siteId, [
    'entry_id' => $entryId,
    'target' => 'block',
    'target_ref' => 'promo-1',
    'name' => '促销块',
    'priority' => 50,
    'status' => 'active',
    'conditions_json' => '{"all":[{"field":"device","op":"eq","value":"mobile"}]}',
    'payload_json' => '{"body":"BLOCK-VARIANT-TEXT"}',
]);
[$bv, $bf] = Variants::forBlock($siteId, $entryId, 'promo-1', ctx());
ok('块级变体按 ref 命中', $bv !== null && (string) $bv['id'] === (string) $blk['id'], $bf);
[$bv2] = Variants::forBlock($siteId, $entryId, 'promo-1', ctx(['device' => 'desktop']));
ok('块级变体条件不满足时不命中', $bv2 === null);
[$bv3] = Variants::forBlock($siteId, $entryId, 'promo-2', ctx());
ok('别的 ref 不串门', $bv3 === null);

$bodyEntry = $entry;
$bodyEntry['data']['body'] = [
    ['type' => 'p', 'text' => 'BLOCK-ORIGINAL'],
    ['type' => 'variant-slot', 'ref' => 'promo-1'],
];
$htmlMobile = Render::entryBody($bodyEntry, ctx());
ok('块级变体在渲染层生效', str_contains($htmlMobile, 'BLOCK-VARIANT-TEXT'), substr($htmlMobile, 0, 120));
$htmlDesk = Render::entryBody($bodyEntry, ctx(['device' => 'desktop']));
ok('未命中时块位置留空且保留原内容', str_contains($htmlDesk, 'BLOCK-ORIGINAL') && !str_contains($htmlDesk, 'BLOCK-VARIANT-TEXT'));
$plainEntry = $entry;
ok('纯文本正文不受影响', str_contains(Render::entryBody($plainEntry, ctx()), 'ORIGINAL-BODY-TEXT'));

// ------------------------------------------------------------ 9. HTTP
$alive = http('GET', $base . '/healthz');
if ($alive['status'] !== 200) {
    skip('HTTP 前台回归', '服务未启动（' . $base . '）');
} else {
    // 全部停掉 → 页面必须和原内容一致，并且明确告诉你是 none
    $r1 = http('GET', $base . '/post/' . $slug, ['Host: ' . $domain]);
    ok('无变体时详情页 200', $r1['status'] === 200, 'status=' . $r1['status']);
    ok('无变体时返回 X-Variant: none', ($r1['headers']['x-variant'] ?? '') === 'none', $r1['headers']['x-variant'] ?? 'missing');
    ok('无变体时正文保持原样', str_contains($r1['body'], 'ORIGINAL-BODY-TEXT') && !str_contains($r1['body'], 'HIGH-PRIORITY-TITLE'));

    // 上一条命中变体 → 正文换掉
    Variants::update($siteId, (string) $highPri['id'], ['status' => 'active']);
    Variants::flush();
    $r2 = http('GET', $base . '/post/' . $slug, ['Host: ' . $domain, 'Accept-Language: es-ES']);
    ok('命中变体后详情页 200', $r2['status'] === 200, 'status=' . $r2['status']);
    ok('命中变体时返回变体 ID', ($r2['headers']['x-variant'] ?? '') === (string) $highPri['id'], $r2['headers']['x-variant'] ?? 'missing');
    ok('命中变体后标题换掉', str_contains($r2['body'], 'HIGH-PRIORITY-TITLE'));
    ok('命中变体后正文换掉', str_contains($r2['body'], 'VARIANT-BODY-TEXT'));
    ok('命中变体后原始正文不出现', !str_contains($r2['body'], 'ORIGINAL-BODY-TEXT'));

    // 命中后 hit_count 有动静（默认开）
    $hits = (int) Db::val('SELECT hit_count FROM variants WHERE id = ?', [(string) $highPri['id']]);
    ok('命中计数有累计', $hits >= 1, 'hit_count=' . $hits);

    // 变体只对 ES 生效，换国家就回退
    Variants::update($siteId, (string) $highPri['id'], [
        'conditions_json' => '{"all":[{"field":"language","op":"starts_with","value":"zz-nowhere"}]}',
        'status' => 'active',
    ]);
    Variants::flush();
    $r3 = http('GET', $base . '/post/' . $slug, ['Host: ' . $domain]);
    ok('条件不满足时回退原内容', str_contains($r3['body'], 'ORIGINAL-BODY-TEXT'));
    ok('条件不满足时不带变体 ID', ($r3['headers']['x-variant'] ?? '') === 'none', $r3['headers']['x-variant'] ?? 'missing');
}

// ------------------------------------------------------------- 10. 清理
Db::q('DELETE FROM variants WHERE site_id = ?', [$siteId]);
Db::q('DELETE FROM entries WHERE site_id = ?', [$siteId]);
Db::q('DELETE FROM collections WHERE site_id = ?', [$siteId]);
Db::q('DELETE FROM domains WHERE site_id = ?', [$siteId]);
Db::q('DELETE FROM sites WHERE id = ?', [$siteId]);

fwrite(STDOUT, "\nPASS {$pass}  FAIL {$fail}\n");
if ($fail > 0) {
    fwrite(STDOUT, "失败项：\n");
    foreach ($failures as $f) {
        fwrite(STDOUT, '  - ' . $f . "\n");
    }
    exit(1);
}
fwrite(STDOUT, "VARIANT PASSED\n");
exit(0);
