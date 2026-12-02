<?php
/**
 * 媒体资产 + 动态暗响应回归测试：php tests/response_test.php [base_url]
 *
 * 覆盖五件事：
 *   1) 结构——资产 / 镜像 / 槽 / 响应 / 流水五张表和索引都在
 *   2) 资产——签名地址能验、改一个字节就失效、镜像轮换对同一访客稳定
 *   3) 校验——类型、载荷、条件都拦得住脏数据
 *   4) 命中——条件池优先、全不中退兜底、兜底按权重轮换
 *   5) 线上——/r/{槽} 出内容、/dl/{资产} 302 到真实地址，头对得上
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

function skip(string $name, string $why): void
{
    fwrite(STDOUT, "SKIP  {$name}  ({$why})\n");
}

/** @return array{status:int,headers:array<string,string>,body:string} */
function http(string $method, string $url, array $headers = []): array
{
    $opts = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 15,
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
        'time' => '2026-12-03T10:00',
        'day_of_week' => 4,
        'bucket' => 'b-001',
        'is_new_visitor' => false,
        'entry_tag' => null,
        'is_bot' => 'human',
        'query' => [],
    ], $over);
}

$stamp = (string) time() . substr((string) random_int(1000, 9999), 0, 2);
$domain = 'resp-' . $stamp . '.test';

// ---------------------------------------------------------------- 1. 结构
foreach (['media_assets', 'media_mirrors', 'response_slots', 'responses', 'response_events'] as $t) {
    $row = Db::one("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$t]);
    ok('存在表 ' . $t, $row !== null);
}
foreach (['ix_media_assets_site', 'ix_media_mirrors_asset', 'ix_response_slots_ref', 'idx_responses_slot', 'idx_response_events_slot'] as $idx) {
    $row = Db::one("SELECT name FROM sqlite_master WHERE type='index' AND name = ?", [$idx]);
    ok('存在索引 ' . $idx, $row !== null);
}
$cols = Db::columns('responses');
foreach (['slot_id', 'type', 'priority', 'is_fallback', 'weight', 'conditions_json', 'payload_json', 'hit_count'] as $c) {
    ok('responses 有列 ' . $c, in_array($c, $cols, true));
}
$acols = Db::columns('media_assets');
foreach (['ref', 'kind', 'media_id', 'external_url', 'version_label', 'status'] as $c) {
    ok('media_assets 有列 ' . $c, in_array($c, $acols, true));
}

// ------------------------------------------------------------ 2. 站点准备
$ownerId = (string) Db::val('SELECT id FROM users ORDER BY created_at ASC LIMIT 1');
if ($ownerId === '') {
    $ownerId = Str::ulid();
    Db::insert('users', [
        'id' => $ownerId,
        'email' => 'resp-' . $stamp . '@example.test',
        'password_hash' => password_hash('x', PASSWORD_DEFAULT),
        'name' => 'resp tester',
        'role' => 'owner',
        'status' => 'active',
        'created_at' => Str::now(),
    ]);
}
$siteId = Str::ulid();
Db::insert('sites', [
    'id' => $siteId,
    'owner_id' => $ownerId,
    'slug' => 'resp-site-' . $stamp,
    'name' => '暗响应测试站',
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
Db::insert('collections', [
    'id' => Str::ulid(),
    'site_id' => $siteId,
    'slug' => 'posts',
    'name' => '文章',
    'kind' => 'collection',
    'url_pattern' => '/post/{slug}',
    'created_at' => Str::now(),
]);
$site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]);

// ----------------------------------------------------------- 3. 资产与签名
$asset = Asset::create($siteId, [
    'ref' => 'test-apk-' . $stamp,
    'kind' => 'apk',
    'name' => '测试安装包',
    'external_url' => 'https://cdn.example.test/a.apk',
    'version_label' => '2.3.1',
]);
ok('资产创建成功', (string) $asset['ref'] === 'test-apk-' . $stamp);
ok('资产类型正确', (string) $asset['kind'] === 'apk');
ok('资产记下版本号', (string) $asset['version_label'] === '2.3.1');

$dup = false;
try {
    Asset::create($siteId, ['ref' => 'test-apk-' . $stamp, 'kind' => 'apk', 'name' => 'dup', 'external_url' => 'https://cdn.example.test/b.apk']);
} catch (HttpError $e) {
    $dup = true;
}
ok('同 ref 重复创建被拒', $dup);

$badKind = false;
try {
    Asset::create($siteId, ['kind' => 'exe', 'name' => 'x', 'external_url' => 'https://cdn.example.test/c.apk']);
} catch (HttpError $e) {
    $badKind = true;
}
ok('未知资产类型被拒', $badKind);

$badUrl = false;
try {
    Asset::create($siteId, ['kind' => 'file', 'name' => 'x', 'external_url' => 'javascript:alert(1)']);
} catch (HttpError $e) {
    $badUrl = true;
}
ok('非 http(s) 地址被拒', $badUrl);

$noSource = false;
try {
    Asset::create($siteId, ['kind' => 'file', 'name' => 'x']);
} catch (HttpError $e) {
    $noSource = true;
}
ok('既无 media 又无 url 被拒', $noSource);

$url = Asset::publicUrl($asset);
ok('签名地址以 /dl/ 开头', str_starts_with($url, '/dl/' . rawurlencode((string) $asset['ref']) . '?'));
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
ok('签名地址带 e 和 s', isset($q['e'], $q['s']) && $q['e'] !== '' && $q['s'] !== '');
ok('合法签名通过校验', Asset::verify($siteId, (string) $asset['ref'], (string) $q['e'], (string) $q['s']));
ok('篡改签名失效', !Asset::verify($siteId, (string) $asset['ref'], (string) $q['e'], 'deadbeef' . substr((string) $q['s'], 8)));
ok('换 ref 失效', !Asset::verify($siteId, 'other-ref', (string) $q['e'], (string) $q['s']));
ok('过期时间失效', !Asset::verify($siteId, (string) $asset['ref'], (string) (time() - 60), (string) $q['s']));
ok('空参数失效', !Asset::verify($siteId, (string) $asset['ref'], '', ''));

// ------------------------------------------------------------- 4. 镜像池
ok('无镜像时落在外部地址', Asset::targetUrl($asset, 'b-001') === 'https://cdn.example.test/a.apk');
Asset::addMirror($siteId, (string) $asset['id'], 'https://m1.example.test/a.apk', 50);
Asset::addMirror($siteId, (string) $asset['id'], 'https://m2.example.test/a.apk', 50);
$mirrors = Asset::mirrors((string) $asset['id']);
ok('镜像写入两条', count($mirrors) === 2);

$same = true;
for ($i = 0; $i < 5; $i++) {
    $m = Asset::pickMirror($mirrors, 'b-001', (string) $asset['id']);
    if ($m === null || (string) $m['url'] !== Asset::pickMirror($mirrors, 'b-001', (string) $asset['id'])['url']) {
        $same = false;
        break;
    }
}
ok('同一访客始终拿同一镜像', $same);
$seen = [];
for ($i = 0; $i < 60; $i++) {
    $m = Asset::pickMirror($mirrors, 'b-' . $i, (string) $asset['id']);
    if ($m !== null) {
        $seen[(string) $m['url']] = true;
    }
}
ok('不同访客会被分到不同镜像', count($seen) === 2);

$dupMirror = false;
try {
    Asset::addMirror($siteId, (string) $asset['id'], 'https://m1.example.test/a.apk', 10);
} catch (HttpError $e) {
    $dupMirror = true;
}
ok('重复镜像被拒', $dupMirror);

$t = Asset::targetUrl($asset, 'b-001');
ok('有镜像时优先走镜像', str_contains($t, 'example.test/a.apk') && !str_contains($t, 'cdn.example.test'));

$m0 = $mirrors[0];
for ($i = 0; $i < 3; $i++) {
    Asset::markFail((string) $m0['id']);
}
$st = Db::one('SELECT status, fail_count FROM media_mirrors WHERE id = ?', [(string) $m0['id']]);
ok('连挂三次自动剔池', (string) $st['status'] === 'broken' && (int) $st['fail_count'] >= 3);
$after = Asset::mirrors((string) $asset['id']);
ok('剔池后只剩健康镜像', count($after) === 1);
Asset::markOk((string) $m0['id']);
$back = Db::one('SELECT status, fail_count FROM media_mirrors WHERE id = ?', [(string) $m0['id']]);
ok('恢复后自动回池', (string) $back['status'] === 'active' && (int) $back['fail_count'] === 0);

// --------------------------------------------------------------- 5. 响应槽
$slot = ResponsePool::slotCreate($siteId, ['ref' => 'slot-' . $stamp, 'name' => '主下载槽', 'note' => '测试']);
ok('槽创建成功', (string) $slot['ref'] === 'slot-' . $stamp);
ok('槽默认启用', (string) $slot['status'] === 'active');
$dupSlot = false;
try {
    ResponsePool::slotCreate($siteId, ['ref' => 'slot-' . $stamp, 'name' => 'dup']);
} catch (HttpError $e) {
    $dupSlot = true;
}
ok('槽 ref 重复被拒', $dupSlot);
ok('按 ref 能取回槽', ResponsePool::slot($siteId, 'slot-' . $stamp) !== null);

// --------------------------------------------------------- 6. 响应写入校验
$badType = false;
try {
    ResponsePool::create($siteId, ['slot' => 'slot-' . $stamp, 'name' => 'x', 'type' => 'script', 'payload_json' => '{}']);
} catch (HttpError $e) {
    $badType = true;
}
ok('未知响应类型被拒', $badType);

$badPayload = false;
try {
    ResponsePool::create($siteId, ['slot' => 'slot-' . $stamp, 'name' => 'x', 'type' => 'download', 'payload_json' => '{}']);
} catch (HttpError $e) {
    $badPayload = true;
}
ok('下载型缺资产被拒', $badPayload);

$badHtml = false;
try {
    ResponsePool::create($siteId, ['slot' => 'slot-' . $stamp, 'name' => 'x', 'type' => 'html', 'payload_json' => '{"html":""}']);
} catch (HttpError $e) {
    $badHtml = true;
}
ok('HTML 型缺 html 被拒', $badHtml);

$badRedirect = false;
try {
    ResponsePool::create($siteId, ['slot' => 'slot-' . $stamp, 'name' => 'x', 'type' => 'redirect', 'payload_json' => '{"url":"ftp://a/b"}']);
} catch (HttpError $e) {
    $badRedirect = true;
}
ok('跳转型非法 url 被拒', $badRedirect);

$badCond = false;
try {
    ResponsePool::create($siteId, [
        'slot' => 'slot-' . $stamp,
        'name' => 'x',
        'type' => 'html',
        'payload_json' => '{"html":"<p>x</p>"}',
        'conditions_json' => '{"all":[{"field":"user_agent_raw","op":"contains","value":"okhttp"}]}',
    ]);
} catch (ComplianceException | HttpError $e) {
    $badCond = true;
}
ok('条件里塞 UA 原文被拒', $badCond);

$badJson = false;
try {
    ResponsePool::create($siteId, ['slot' => 'slot-' . $stamp, 'name' => 'x', 'type' => 'html', 'payload_json' => '{oops']);
} catch (HttpError $e) {
    $badJson = true;
}
ok('非 JSON 载荷被拒', $badJson);

// ------------------------------------------------------------- 7. 命中语义
$fbA = ResponsePool::create($siteId, [
    'slot' => 'slot-' . $stamp,
    'name' => '兜底A',
    'type' => 'html',
    'payload_json' => '{"html":"<p>FALLBACK-A</p>"}',
    'status' => 'active',
    'is_fallback' => 1,
    'weight' => 100,
]);
$fbB = ResponsePool::create($siteId, [
    'slot' => 'slot-' . $stamp,
    'name' => '兜底B',
    'type' => 'html',
    'payload_json' => '{"html":"<p>FALLBACK-B</p>"}',
    'status' => 'active',
    'is_fallback' => 1,
    'weight' => 100,
]);
ok('兜底条目的条件被强制清空', ResponsePool::conditions($fbA) === ['all' => []]);

[$hit, $src] = ResponsePool::resolve($siteId, (string) $slot['id'], ctx());
ok('没有条件命中时走兜底', $hit !== null && $src === 'fallback');
$pool = [$fbA['id'], $fbB['id']];
$bucketHits = [];
for ($i = 0; $i < 40; $i++) {
    [$h, $s] = ResponsePool::resolve($siteId, (string) $slot['id'], ctx(['bucket' => 'b-' . $i]));
    $bucketHits[(string) $h['id']] = true;
}
ok('兜底池按权重轮换（两个都能出现）', count($bucketHits) === 2);
[$h1, $s1] = ResponsePool::resolve($siteId, (string) $slot['id'], ctx(['bucket' => 'b-007']));
[$h2, $s2] = ResponsePool::resolve($siteId, (string) $slot['id'], ctx(['bucket' => 'b-007']));
ok('同一访客兜底结果稳定', (string) $h1['id'] === (string) $h2['id']);

$cond = ResponsePool::create($siteId, [
    'slot' => 'slot-' . $stamp,
    'name' => '西语条件池',
    'type' => 'redirect',
    'payload_json' => '{"url":"https://es.example.test/lp"}',
    'conditions_json' => '{"all":[{"field":"query.ref","op":"eq","value":"es"}]}',
    'status' => 'active',
    'priority' => 200,
]);
[$h3, $s3] = ResponsePool::resolve($siteId, (string) $slot['id'], ctx(['query' => ['ref' => 'es']]));
ok('条件命中优先生效', (string) $h3['id'] === (string) $cond['id'] && $s3 === 'conditional');
[$h4, $s4] = ResponsePool::resolve($siteId, (string) $slot['id'], ctx(['query' => ['ref' => 'de']]));
ok('条件不中退回兜底', $s4 === 'fallback');

$draft = ResponsePool::create($siteId, [
    'slot' => 'slot-' . $stamp,
    'name' => '草稿条件',
    'type' => 'html',
    'payload_json' => '{"html":"<p>DRAFT</p>"}',
    'conditions_json' => '{"all":[{"field":"query.ref","op":"eq","value":"draft"}]}',
    'status' => 'draft',
    'priority' => 900,
]);
[$h5, $s5] = ResponsePool::resolve($siteId, (string) $slot['id'], ctx(['query' => ['ref' => 'draft']]));
ok('草稿不参与命中', (string) $h5['id'] !== (string) $draft['id']);

$explain = ResponsePool::explain($siteId, (string) $slot['id'], ctx(['query' => ['ref' => 'es']]));
$hitNames = array_values(array_filter($explain, static fn(array $r): bool => $r['matched'] === true));
ok('explain 只标出真正命中的条件', count($hitNames) === 1 && (string) $hitNames[0]['id'] === (string) $cond['id']);
ok('explain 覆盖全部条目（含草稿）', count($explain) === 4);
$draftRow = array_values(array_filter($explain, static fn(array $r): bool => (string) $r['id'] === (string) $draft['id']));
ok('explain 里草稿可见且不命中', count($draftRow) === 1 && $draftRow[0]['status'] === 'draft' && $draftRow[0]['matched'] === false);

ResponsePool::update($siteId, (string) $fbB['id'], ['status' => 'paused']);
$onlyA = true;
for ($i = 0; $i < 20; $i++) {
    [$h, $s] = ResponsePool::resolve($siteId, (string) $slot['id'], ctx(['bucket' => 'b-' . $i]));
    if ($h === null || (string) $h['id'] !== (string) $fbA['id']) {
        $onlyA = false;
        break;
    }
}
ok('暂停的兜底不再出现', $onlyA);

// ---------------------------------------------------------------- 8. 线上
$hdr = ['Host: ' . $domain];
$r1 = http('GET', $base . '/r/slot-' . $stamp, $hdr);
ok('槽入口 200', $r1['status'] === 200, 'status=' . $r1['status']);
ok('槽入口输出兜底内容', str_contains($r1['body'], 'FALLBACK-A'), mb_substr($r1['body'], 0, 80));
ok('槽入口标了来源 fallback', (string) ($r1['headers']['x-response-source'] ?? '') === 'fallback');
ok('兜底不索引', str_contains((string) ($r1['headers']['x-robots-tag'] ?? ''), 'noindex'));
ok('槽入口回写槽名', (string) ($r1['headers']['x-response-slot'] ?? '') === 'slot-' . $stamp);

$r2 = http('GET', $base . '/r/slot-' . $stamp . '?ref=es', $hdr);
ok('条件命中返回 302', $r2['status'] === 302, 'status=' . $r2['status']);
ok('条件命中标了来源 conditional', (string) ($r2['headers']['x-response-source'] ?? '') === 'conditional');
ok('条件命中跳对地址', (string) ($r2['headers']['location'] ?? '') === 'https://es.example.test/lp', (string) ($r2['headers']['location'] ?? ''));
ok('条件命中禁止缓存', str_contains((string) ($r2['headers']['cache-control'] ?? ''), 'no-store'));

$r3 = http('GET', $base . '/r/no-such-slot-' . $stamp, $hdr);
ok('不存在的槽 404', $r3['status'] === 404, 'status=' . $r3['status']);

$r4 = http('GET', $base . '/dl/test-apk-' . $stamp, $hdr);
ok('无签名下载被拒', $r4['status'] === 403, 'status=' . $r4['status']);

$r5 = http('GET', $base . $url, $hdr);
ok('签名下载 302', $r5['status'] === 302, 'status=' . $r5['status']);
ok('签名下载给真实地址', str_contains((string) ($r5['headers']['location'] ?? ''), 'example.test/a.apk'), (string) ($r5['headers']['location'] ?? ''));

// 下载型响应：先新建独立槽，避免和上面的断言互相干扰
$dlSlot = ResponsePool::slotCreate($siteId, ['ref' => 'dlslot-' . $stamp, 'name' => '下载槽']);
ResponsePool::create($siteId, [
    'slot' => 'dlslot-' . $stamp,
    'name' => '默认下载',
    'type' => 'download',
    'payload_json' => '{"asset":"test-apk-' . $stamp . '"}',
    'status' => 'active',
    'is_fallback' => 1,
]);
$r6 = http('GET', $base . '/r/dlslot-' . $stamp, $hdr);
ok('下载型响应 302', $r6['status'] === 302, 'status=' . $r6['status']);
$loc = (string) ($r6['headers']['location'] ?? '');
ok('下载型跳去签名地址', str_starts_with($loc, '/dl/test-apk-' . $stamp . '?'), $loc);

$r7 = http('GET', $base . '/r/slot-' . $stamp, $hdr);
$row = Db::one('SELECT hit_count FROM responses WHERE id = ?', [(string) $fbA['id']]);
ok('命中计数会累加', (int) $row['hit_count'] >= 2, 'hits=' . (string) $row['hit_count']);

$ev = Db::val('SELECT COUNT(*) FROM response_events WHERE site_id = ?', [$siteId]);
ok('流水有记录', (int) $ev > 0, 'events=' . (string) $ev);
$evRow = Db::one('SELECT * FROM response_events WHERE site_id = ? ORDER BY created_at DESC LIMIT 1', [$siteId]);
ok('流水记下决策来源', in_array((string) $evRow['decision'], ['conditional', 'fallback', 'none'], true));
ok('流水不存 IP 明文', !str_contains((string) $evRow['ip_hash'], '.'), (string) $evRow['ip_hash']);

// 媒体读取：/media/{id}/file 要带附件头，且支持 Range
try {
    $tmp = tempnam(sys_get_temp_dir(), 'resp');
    file_put_contents($tmp, str_repeat('A', 1024) . str_repeat('B', 1024));
    $media = Media::storeFromPath($siteId, $tmp, 'test-apk.apk', 'application/vnd.android.package-archive');
    @unlink($tmp);
    if ($media !== null && isset($media['id'])) {
        $murl = $base . '/media/' . (string) $media['id'] . '/file';
        $r8 = http('GET', $murl, $hdr);
        ok('媒体附件 200', $r8['status'] === 200, 'status=' . $r8['status']);
        ok('APK 带附件头', str_contains(strtolower((string) ($r8['headers']['content-disposition'] ?? '')), 'attachment'));
        ok('声明支持 Range', (string) ($r8['headers']['accept-ranges'] ?? '') === 'bytes');
        $r9 = http('GET', $murl, array_merge($hdr, ['Range: bytes=0-99']));
        ok('Range 请求返回 206', $r9['status'] === 206, 'status=' . $r9['status']);
        ok('Range 长度正确', strlen($r9['body']) === 100, 'len=' . strlen($r9['body']));
        ok('Content-Range 正确', str_starts_with((string) ($r9['headers']['content-range'] ?? ''), 'bytes 0-99/2048'), (string) ($r9['headers']['content-range'] ?? ''));
    } else {
        skip('媒体附件 / Range', '存储未就绪');
    }
} catch (Throwable $e) {
    skip('媒体附件 / Range', '存储异常：' . $e->getMessage());
}

// ---------------------------------------------------------------- 汇总
fwrite(STDOUT, "\n");
fwrite(STDOUT, 'PASS ' . $pass . ' / FAIL ' . $fail . "\n");
if ($fail > 0) {
    fwrite(STDOUT, "失败项：\n");
    foreach ($failures as $f) {
        fwrite(STDOUT, '  - ' . $f . "\n");
    }
    exit(1);
}
exit(0);
