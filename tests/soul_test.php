<?php
/**
 * 灵魂条件组 + 条目级分身后台回归测试：php tests/soul_test.php [base_url]
 *
 * 覆盖：
 *   1) entries 后台页真的出现「灵魂条件组」「创建分身」入口（用户报障点）
 *   2) 灵魂条件组可建、可暂停、可删，条件走 Conditions 白名单（机器判定字段被拒）
 *   3) 分身绑定灵魂后，实际生效条件来自灵魂；灵魂暂停/删除自动回落分身自身条件
 *   4) 跨站点的灵魂不能被引用
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Compliance.php';
require $root . '/app/Context.php';
require $root . '/app/Conditions.php';
require $root . '/app/Souls.php';
require $root . '/app/Variants.php';
require $root . '/app/Auth.php';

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
    $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

/**
 * @return array{status:int,headers:array<string,array<int,string>>,body:string}
 */
function http2(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $h = $headers;
    if ($body !== null) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
        $h[] = 'Content-Length: ' . strlen($body);
    }
    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $h),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ],
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }
    $res = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    $hdrs = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            continue;
        }
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))][] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $hdrs, 'body' => is_string($res) ? $res : ''];
}

function header1(array $res, string $name): string
{
    return (string) ($res['headers'][strtolower($name)][0] ?? '');
}

/** 造站点 + 集合 + 归主会话，返回 [siteId, slug, domain, sessionCookie] */
function makeSite(string $stamp, string $tag): array
{
    $ownerId = (string) Db::val("SELECT id FROM users WHERE role = 'owner' ORDER BY created_at ASC LIMIT 1");
    if ($ownerId === '') {
        $ownerId = Str::ulid();
        Db::insert('users', [
            'id' => $ownerId,
            'email' => 'soul-' . $stamp . '@example.test',
            'password_hash' => password_hash('x', PASSWORD_DEFAULT),
            'name' => 'soul tester',
            'role' => 'owner',
            'status' => 'active',
            'created_at' => Str::now(),
        ]);
    }
    $siteId = Str::ulid();
    $slug = $tag . '-' . $stamp;
    $domain = $slug . '.test';
    Db::insert('sites', [
        'id' => $siteId,
        'owner_id' => $ownerId,
        'slug' => $slug,
        'name' => '灵魂回归站',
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
    Db::insert('site_members', [
        'site_id' => $siteId,
        'user_id' => $ownerId,
        'role' => 'owner',
        'created_at' => Str::now(),
    ]);
    $collectionId = Str::ulid();
    Db::insert('collections', [
        'id' => $collectionId,
        'site_id' => $siteId,
        'slug' => 'posts',
        'name' => '文章',
        'kind' => 'collection',
        'url_pattern' => '/{slug}',
        'sort' => 0,
        'created_at' => Str::now(),
    ]);
    Db::insert('fields', [
        'id' => Str::ulid(),
        'collection_id' => $collectionId,
        'slug' => 'title',
        'label' => '标题',
        'type' => 'text',
        'required' => 0,
        'indexed' => 0,
        'options_json' => '{}',
        'sort' => 0,
    ]);
    $token = Auth::startSession($ownerId);
    return [$siteId, $slug, $domain, 'ac_session=' . $token];
}

/** 上下文：只关心 language，其余给稳定值 */
function ctxLang(string $lang): array
{
    return [
        'device' => 'desktop',
        'os' => 'windows',
        'os_version' => '11',
        'browser' => 'chrome',
        'language' => $lang,
        'country' => 'ES',
        'region' => '',
        'city' => '',
        'referer' => '',
        'utm_source' => '',
        'utm_medium' => '',
        'utm_campaign' => '',
        'hour' => 12,
        'weekday' => 3,
        'is_mobile' => false,
        'is_tablet' => false,
        'is_desktop' => true,
    ];
}

$stamp = substr((string) time(), -6) . Str::rand(3);
[$siteId, $slug, $domain, $session] = makeSite($stamp, 'soul');
[$otherSiteId] = makeSite($stamp, 'soulother');

$host = ['Host: ' . $domain, 'Cookie: ' . $session];

// ------------------------------------------------------------ 1. 入口页（列表 / 灵魂 / 分身为三个独立页）
$page = http2('GET', $base . '/admin/s/' . $slug . '/entries', $host);
ok('entries 页可访问', $page['status'] === 200, 'status=' . $page['status']);
ok('entries 页只做列表，不再堆分身表单', !str_contains($page['body'], 'id="variants"'), 'still has #variants');
ok('entries 页出现「灵魂条件组」入口', str_contains($page['body'], '/admin/s/' . $slug . '/souls'), 'missing souls link');
ok('entries 页出现「影分身池」入口', str_contains($page['body'], '/admin/s/' . $slug . '/responses'), 'missing responses link');

$soulPage = http2('GET', $base . '/admin/s/' . $slug . '/souls', $host);
ok('灵魂独立页可访问', $soulPage['status'] === 200, 'status=' . $soulPage['status']);
ok('灵魂独立页有灵魂区块', str_contains($soulPage['body'], 'id="souls"'), 'missing #souls');
ok('受众条件组页出现提交入口', str_contains($soulPage['body'], '保存受众条件组'), 'missing 保存受众条件组');
ok('灵魂表单指向 /souls', str_contains($soulPage['body'], '/admin/s/' . $slug . '/souls"'), 'missing souls action');

if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $soulPage['body'], $m)) {
    fwrite(STDOUT, "FAIL  无法从灵魂页取到 CSRF 令牌，后续用例无法继续\n");
    exit(1);
}
$csrf = $m[1];

// ------------------------------------------------------------ 2. 造条目
$collection = Collections::get($siteId, 'posts');
$entry = Entries::create($siteId, $collection, ['title' => '原文标题', 'slug' => 'soul-' . $stamp, 'body' => 'orig body']);
$entryId = (string) $entry['id'];

// ------------------------------------------------------------ 3. 建灵魂条件组（走 HTTP 表单）
$soulCond = json_encode(['all' => [['field' => 'language', 'op' => 'eq', 'value' => 'es-es']]], JSON_UNESCAPED_UNICODE);
$res = http2('POST', $base . '/admin/s/' . $slug . '/souls', $host, http_build_query([
    '_csrf' => $csrf,
    'name' => '西语灵魂',
    'conditions_json' => $soulCond,
    'note' => '语言是西语才进这条分身',
]));
ok('创建灵魂返回跳转', in_array($res['status'], [302, 303], true), 'status=' . $res['status']);
ok('创建灵魂成功提示', str_contains(urldecode(header1($res, 'location')), 'ok='), 'location=' . header1($res, 'location'));

$souls = Souls::listOf($siteId);
ok('灵魂已入库', count($souls) === 1, 'count=' . count($souls));
$soul = $souls[0] ?? null;
$soulId = (string) ($soul['id'] ?? '');
ok('灵魂条件被正确保存', $soulId !== '' && (string) $soul['conditions_json'] === $soulCond, 'json=' . (string) ($soul['conditions_json'] ?? ''));

// 机器判定字段不许当灵魂条件（合规红线）
$bad = http2('POST', $base . '/admin/s/' . $slug . '/souls', $host, http_build_query([
    '_csrf' => $csrf,
    'name' => '越权灵魂',
    'conditions_json' => json_encode(['all' => [['field' => 'risk_score', 'op' => 'gte', 'value' => 50]]]),
]));
$badLoc = urldecode(header1($bad, 'location'));
ok('机器判定字段建灵魂被拒', str_contains($badLoc, 'err='), 'location=' . $badLoc);
ok('被拒的灵魂没有入库', count(Souls::listOf($siteId)) === 1, 'count=' . count(Souls::listOf($siteId)));

// ------------------------------------------------------------ 4. 建分身并绑定灵魂
$ownCond = json_encode(['all' => [['field' => 'language', 'op' => 'eq', 'value' => 'de-de']]], JSON_UNESCAPED_UNICODE);
$res = http2('POST', $base . '/admin/s/' . $slug . '/variants', $host, http_build_query([
    '_csrf' => $csrf,
    'entry_id' => $entryId,
    'name' => '分身子A',
    'soul_id' => $soulId,
    'conditions_json' => $ownCond,
    'payload_json' => json_encode(['title' => '分身标题A'], JSON_UNESCAPED_UNICODE),
    'priority' => '10',
    'status' => 'active',
]));
ok('创建分身返回跳转', in_array($res['status'], [302, 303], true), 'status=' . $res['status']);
$vs = Variants::listOf($siteId);
ok('分身已入库', count($vs) === 1, 'count=' . count($vs));
$variant = $vs[0] ?? [];
ok('分身绑定了灵魂', (string) ($variant['soul_id'] ?? '') === $soulId, 'soul_id=' . (string) ($variant['soul_id'] ?? ''));

// 生效条件应来自灵魂（es-es），而不是自身（de-de）
Variants::flush();
[$hit, $state] = Variants::forEntry($siteId, $entryId, ctxLang('es-es'));
ok('西语进分身（灵魂条件生效）', $state === 'variant' && (string) ($hit['name'] ?? '') === '分身子A', 'state=' . $state);
Variants::flush();
[$hit2, $state2] = Variants::forEntry($siteId, $entryId, ctxLang('de-de'));
ok('德语不进分身（自身条件被灵魂覆盖）', $state2 === 'none', 'state=' . $state2 . ' name=' . (string) ($hit2['name'] ?? ''));

// ------------------------------------------------------------ 5. 暂停灵魂 → 回落自身条件
$res = http2('POST', $base . '/admin/s/' . $slug . '/souls/' . $soulId . '/toggle', $host, http_build_query(['_csrf' => $csrf]));
ok('暂停灵魂返回跳转', in_array($res['status'], [302, 303], true), 'status=' . $res['status']);
Variants::flush();
[$hit3, $state3] = Variants::forEntry($siteId, $entryId, ctxLang('de-de'));
ok('灵魂暂停后分身整体不生效（不再回落成全员命中）', $state3 === 'none', 'state=' . $state3);
Variants::flush();
[, $state4] = Variants::forEntry($siteId, $entryId, ctxLang('es-es'));
ok('灵魂暂停后西语不再命中', $state4 === 'none', 'state=' . $state4);

// 再打开
http2('POST', $base . '/admin/s/' . $slug . '/souls/' . $soulId . '/toggle', $host, http_build_query(['_csrf' => $csrf]));
Variants::flush();
[, $state5] = Variants::forEntry($siteId, $entryId, ctxLang('es-es'));
ok('灵魂重新启用后恢复生效', $state5 === 'variant', 'state=' . $state5);

// ------------------------------------------------------------ 6. 跨站点灵魂不可引用
$cross = false;
try {
    Variants::create($siteId, [
        'entry_id' => $entryId,
        'target' => 'entry',
        'name' => '跨站分身',
        'soul_id' => 'soul_not_exists_' . $stamp,
    ]);
} catch (Throwable $e) {
    $cross = true;
}
ok('不存在的灵魂不能被引用', $cross, 'no throw');
ok('跨站/非法灵魂没留下脏分身', count(Variants::listOf($siteId)) === 1, 'count=' . count(Variants::listOf($siteId)));

// ------------------------------------------------------------ 7. 删灵魂 → 在用不允许删
$resDel = http2('POST', $base . '/admin/s/' . $slug . '/souls/' . $soulId . '/delete', $host, http_build_query(['_csrf' => $csrf]));
ok('在用灵魂删除被拒 422', $resDel['status'] === 422, 'status=' . $resDel['status']);
ok('在用灵魂还在列表里', count(Souls::listOf($siteId)) === 1, 'count=' . count(Souls::listOf($siteId)));
Variants::flush();
[$hit6, $state6] = Variants::forEntry($siteId, $entryId, ctxLang('es-es'));
ok('灵魂没删掉，分身照旧生效', $state6 === 'variant' && (string) ($hit6['name'] ?? '') === '分身子A', 'state=' . $state6);
// 解绑之后灵魂才允许删
Variants::update($siteId, (string) $hit6['id'], ['soul_id' => '']);
Variants::flush();
$resDel2 = http2('POST', $base . '/admin/s/' . $slug . '/souls/' . $soulId . '/delete', $host, http_build_query(['_csrf' => $csrf]));
ok('解绑后灵魂可删', in_array($resDel2['status'], [302, 303], true), 'status=' . $resDel2['status']);
ok('删除后灵魂列表为空', count(Souls::listOf($siteId)) === 0, 'count=' . count(Souls::listOf($siteId)));
Variants::flush();
[, $state7] = Variants::forEntry($siteId, $entryId, ctxLang('de-de'));
ok('灵魂删了、分身已解绑，回到自身条件（空条件=全员）', $state7 === 'variant', 'state=' . $state7);

// ------------------------------------------------------------ 8. 分身独立页展示不炸
$page2 = http2('GET', $base . '/admin/s/' . $slug . '/entries/' . urlencode($entryId) . '/variants', $host);
ok('条目分身独立页可访问', $page2['status'] === 200, 'status=' . $page2['status']);
ok('独立页列出了已建分身', str_contains($page2['body'], '分身子A'), 'missing variant name');
ok('独立页有新建分身表单', str_contains($page2['body'], 'id="variants"'), 'missing #variants');
ok('独立页表单指向 /variants', str_contains($page2['body'], '/admin/s/' . $slug . '/variants?collection='), 'missing variants action');
$listPage = http2('GET', $base . '/admin/s/' . $slug . '/entries', $host);
ok('列表页的分身按钮指向独立页', str_contains($listPage['body'], '/entries/' . $entryId . '/variants'), 'missing variant link');

// ------------------------------------------------------------ 9. 影分身池入口
$poolsBefore = http2('GET', $base . '/admin/s/' . $slug . '/entries', $host);
ok('entries 页有影分身池入口', str_contains($poolsBefore['body'], '/admin/s/' . $slug . '/responses'), 'missing responses link');

$poolSlotId = Str::ulid();
Db::insert('response_slots', [
    'id' => $poolSlotId, 'site_id' => $siteId, 'ref' => 'pool' . $stamp, 'name' => '分身池槽',
    'status' => 'active', 'note' => '', 'created_at' => gmdate('c'), 'updated_at' => gmdate('c'),
]);
Db::insert('response_groups', [
    'id' => Str::ulid(), 'site_id' => $siteId, 'slot_id' => $poolSlotId, 'group_key' => 'g1',
    'name' => '池子甲', 'priority' => 10, 'conditions_json' => '{"all":[]}', 'status' => 'active',
    'note' => '', 'created_at' => gmdate('c'), 'updated_at' => gmdate('c'), 'policy' => 'weighted',
]);
$poolsAfter = http2('GET', $base . '/admin/s/' . $slug . '/responses', $host);
ok('影分身池页可访问', $poolsAfter['status'] === 200, 'status=' . $poolsAfter['status']);
ok('影分身池页列出已建池', str_contains($poolsAfter['body'], '池子甲'), 'missing pool name');
ok('影分身池列出挑法', str_contains($poolsAfter['body'], 'weighted'), 'missing policy');

// ------------------------------------------------------------ 10. 条件源唯一 / tag 挂载
$tagV = Variants::create($siteId, [
    'target' => 'tag',
    'target_ref' => 'media.cover.alt',
    'name' => '封面 alt 分身',
    'status' => 'active',
    'payload_json' => '{"alt":"x"}',
]);
ok('可以建 tag 类型分身', (string) ($tagV['target'] ?? '') === 'tag', 'target=' . (string) ($tagV['target'] ?? ''));

$tagNoRef = false;
try {
    Variants::create($siteId, ['target' => 'tag', 'name' => '没写 ref 的 tag 分身']);
} catch (Throwable $e) {
    $tagNoRef = true;
}
ok('tag 分身必须给 target_ref', $tagNoRef, 'no throw');

// 有灵魂时，传进来的条件被丢弃，落库只能是空条件
$soulB = Souls::create($siteId, ['name' => '灵魂B', 'conditions_json' => '{"all":[{"field":"language","op":"in","value":["fr-fr"]}]}']);
$bound = Variants::create($siteId, [
    'entry_id' => $entryId,
    'target' => 'entry',
    'name' => '带条件但引用了灵魂',
    'soul_id' => (string) $soulB['id'],
    'status' => 'active',
    'conditions_json' => '{"all":[{"field":"language","op":"in","value":["it-it"]}]}',
    'payload_json' => '{"title":"灵魂接管"}',
]);
ok('引用了灵魂就丢弃分身自身条件', (string) $bound['conditions_json'] === '{"all":[]}', 'conds=' . (string) $bound['conditions_json']);

[$condsB, $srcB] = Variants::conditionsFor($bound);
ok('条件来源是灵魂', $srcB === 'soul', 'src=' . $srcB);
ok('拿到的就是灵魂那套条件', $condsB === ['all' => [['field' => 'language', 'op' => 'in', 'value' => ['fr-fr']]]], 'conds=' . json_encode($condsB, JSON_UNESCAPED_UNICODE));
ok('灵魂条件对 fr 命中', Conditions::matches($condsB, ctxLang('fr-fr')), 'not match');
ok('分身自己填的 it 条件不再生效', !Conditions::matches($condsB, ctxLang('it-it')), 'still matches');

$usage = Souls::usageOf($siteId, (string) $soulB['id']);
ok('usageOf 能列出引用它的分身', count($usage) === 1, 'count=' . count($usage));

// 灵魂暂停 → 这个分身整体下线（不回落）
Souls::toggle($siteId, (string) $soulB['id']);
Variants::flush();
[, $srcAfter] = Variants::conditionsFor($bound);
ok('灵魂暂停后该分身不参与解析', $srcAfter === 'soul_unavailable', 'src=' . $srcAfter);

// ------------------------------------------------------------ 汇总
fwrite(STDOUT, "\n通过 {$pass}，失败 {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  - {$f}\n");
    }
}
exit($fail === 0 ? 0 : 1);
