<?php
/**
 * 广告归因 + 站外下载效果 + 页面热点测试：php tests/ad_attribution_heat_test.php
 * 覆盖：
 *   (a) 归因列落库 —— Analytics::collect / ResponsePool::recordEvent 写 utm_medium/utm_campaign/click_id/source_platform/traffic_type
 *   (b) /dl 记 download 事件 + 累加 media_assets.click_count + offsiteClickStats 聚合
 *   (c) /_c（recordInteraction）写 interaction_events + page_heat upsert + pageHeat 聚合 + heat_value
 * 退出码 0 全通过。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Auth', 'Access', 'Conditions', 'Ads', 'Consent', 'ResponsePool'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');

$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? '  ——  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/attr_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();
Db::resetColumns();

$site = Sites::create('u_attr', 'attr-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];

echo "== 结构：新列 / 新表存在 ==\n";
$aeCols = Db::columns('analytics_events');
foreach (['utm_medium', 'utm_campaign', 'click_id', 'source_platform', 'traffic_type'] as $c) {
    ok("analytics_events 有列 {$c}", in_array($c, $aeCols, true));
}
$reCols = Db::columns('response_events');
foreach (['utm_medium', 'utm_campaign', 'click_id', 'source_platform', 'target_url'] as $c) {
    ok("response_events 有列 {$c}", in_array($c, $reCols, true));
}
$maCols = Db::columns('media_assets');
ok('media_assets 有列 click_count', in_array('click_count', $maCols, true));
foreach (['interaction_events', 'page_heat'] as $t) {
    ok("存在表 {$t}", Db::one("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$t]) !== null);
}

echo "== (a) 归因列落库：Analytics::collect ==\n";
// 归因走真实 Context::collect（从 $_GET 取 UTM + gclid），与线上一致
$_GET['utm_source'] = 'google';
$_GET['utm_medium'] = 'cpc';
$_GET['utm_campaign'] = 'spring-promo';
$_GET['gclid'] = 'abc123';
$_GET['fbclid'] = 'xyz789';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120 Mobile';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
Analytics::collect(['path' => '/landing', 'status' => 200, 'referrer' => 'https://google.com/a'], $sid);
$row = Db::one('SELECT * FROM analytics_events WHERE site_id = ? ORDER BY ts DESC LIMIT 1', [$sid]);
ok('analytics_events 记 utm_medium', $row['utm_medium'] === 'cpc', var_export($row['utm_medium'] ?? null, true));
ok('analytics_events 记 utm_campaign', $row['utm_campaign'] === 'spring-promo', var_export($row['utm_campaign'] ?? null, true));
ok('analytics_events 记 source_platform', $row['source_platform'] === 'google');
ok('analytics_events 记 traffic_type', $row['traffic_type'] === 'paid');
ok('analytics_events 记 click_id 值（gclid+fbclid）', str_contains((string) $row['click_id'], 'gclid=abc123') && str_contains((string) $row['click_id'], 'fbclid=xyz789'), var_export($row['click_id'] ?? null, true));

echo "== (b) 站外下载：/dl 记事件 + click_count + offsiteClickStats ==\n";
// 造资产（外链）+ 签名地址
$asset = Asset::create($sid, ['ref' => 'attr-apk', 'kind' => 'apk', 'name' => '归因安装包', 'external_url' => 'https://cdn.offsite.test/a.apk']);
$pub = Asset::publicUrl($asset);
parse_str((string) parse_url($pub, PHP_URL_QUERY), $q);

// download() 走 Res::redirect(exit)，CLI 直接调会中断本进程；用子进程探一次，断言落库结果
// 归因参数走 UTM 查询 + gclid（Context 从 $_GET 取，download 内 Context::collect 无缓存）
$asset2 = Asset::byRef($sid, 'attr-apk');
$target = Asset::targetUrl($asset2, 'b-test');
ok('target_url 解析为站外外链', $target === 'https://cdn.offsite.test/a.apk', $target);
// 探针写入 data/tmp（避免 tests/ 下带 _ 前缀的文件被同步/检出问题），缺了就现建
$probeFile = $tmpDir . '/_dl_probe.php';
$probeTemplate = <<<'PROBE'
<?php
declare(strict_types=1);
$root = {{ROOT}};
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Risk', 'ResponsePool'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');
Db::init({{DB}});
Db::resetColumns();
$_GET['e'] = {{EXP}};
$_GET['s'] = {{SIG}};
$_GET['utm_source'] = 'google';
$_GET['utm_medium'] = 'cpc';
$_GET['utm_campaign'] = 'spring-promo';
$_GET['gclid'] = 'probe-gclid';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Mobile';
$site = Db::one('SELECT * FROM sites WHERE id = ?', [{{SID}}]);
if (!$site) {
    fwrite(STDERR, "site not found\n");
    exit(3);
}
ResponsePool::download($site, 'attr-apk');
echo "DL_DONE";
PROBE;
$probeSrc = str_replace(
    ['{{ROOT}}', '{{DB}}', '{{EXP}}', '{{SIG}}', '{{SID}}'],
    [var_export($root, true), var_export($tmp, true), var_export((string) $q['e'], true), var_export((string) $q['s'], true), var_export($sid, true)],
    $probeTemplate
);
file_put_contents($probeFile, $probeSrc);
$php = (string) escapeshellarg(PHP_BINARY);
$out = [];
$rc = 0;
exec($php . ' ' . $probeFile . ' 2>&1', $out, $rc);
$dlOut = implode("\n", $out);
$cc = (int) (Db::val('SELECT click_count FROM media_assets WHERE id = ?', [(string) $asset2['id']]) ?? 0);
ok('/dl 累加 media_assets.click_count', $cc >= 1, "click_count={$cc} dlOut=" . mb_substr($dlOut, 0, 200));
$ev = Db::one("SELECT * FROM response_events WHERE site_id = ? AND decision = 'download' ORDER BY created_at DESC LIMIT 1", [$sid]);
ok('/dl 记录 response_events（decision=download）', $ev !== null, $dlOut !== '' ? mb_substr($dlOut, 0, 200) : '');
if ($ev !== null) {
    ok('download 事件 target_url = 站外链', $ev['target_url'] === 'https://cdn.offsite.test/a.apk', var_export($ev['target_url'] ?? null, true));
    ok('download 事件 target_url 非空（站外）', (string) $ev['target_url'] !== '');
    ok('download 事件记 utm/click_id 归因（经 Context）', str_contains((string) ($ev['utm_medium'] ?? ''), 'cpc') || str_contains((string) ($ev['source_platform'] ?? ''), 'google') || str_contains((string) ($ev['click_id'] ?? ''), 'gclid'), json_encode(['m' => $ev['utm_medium'] ?? null, 'p' => $ev['source_platform'] ?? null, 'cid' => $ev['click_id'] ?? null]));
}
@unlink($probeFile);
// offsiteClickStats 聚合
$stats = Analytics::offsiteClickStats($sid, 30, 20);
ok('offsiteClickStats 找到站外目标', (int) $stats['total'] >= 1 && count($stats['by_target']) >= 1);
$first = $stats['by_target'][0] ?? [];
ok('offsiteClickStats 聚合 target_url', ($first['target_url'] ?? '') === 'https://cdn.offsite.test/a.apk', var_export($first['target_url'] ?? null, true));
ok('offsiteClickStats 有设备/国家分布', isset($first['devices']) && is_array($first['devices']));
ok('offsiteClickStats 有按天趋势', isset($stats['daily']) && is_array($stats['daily']));

echo "== (b) redirect 型 target_url（语义校验） ==\n";
// redirect 型响应经 respond() 时把站外目标写进 target_url；offsiteClickStats 只收 http(s) 站外目标
ok('offsiteClickStats 口径只收 http(s) 站外目标', in_array('https://cdn.offsite.test/a.apk', array_column($stats['by_target'], 'target_url'), true));

echo "== (c) 页面热点：/_c recordInteraction + pageHeat ==\n";
Analytics::recordInteraction(['ev_type' => 'click', 'path' => '/landing', 'el_id' => 'el-btn', 'el_type' => 'widget', 'x' => 0.5, 'y' => 0.7, 'device' => 'mobile', 'entry_slug' => 'home', 'design_id' => 'd1'], $sid);
Analytics::recordInteraction(['ev_type' => 'click', 'path' => '/landing', 'el_id' => 'el-btn', 'el_type' => 'widget', 'x' => 0.4, 'y' => 0.6, 'device' => 'mobile'], $sid);
Analytics::recordInteraction(['ev_type' => 'click', 'path' => '/landing', 'el_id' => 'el-hero', 'el_type' => 'section', 'x' => 0.2, 'y' => 0.3, 'device' => 'desktop'], $sid);
Analytics::recordInteraction(['ev_type' => 'scroll', 'path' => '/landing', 'el_id' => '', 'el_type' => '', 'scroll_depth' => 0.9, 'device' => 'mobile'], $sid);
Analytics::recordInteraction(['ev_type' => 'dwell', 'path' => '/landing', 'el_id' => '', 'el_type' => '', 'dwell_ms' => 15000, 'device' => 'mobile'], $sid);
$ic = (int) (Db::val('SELECT COUNT(*) FROM interaction_events WHERE site_id = ? AND ev_type != ?', [$sid, 'bogus']) ?? 0);
ok('interaction_events 写入 5 条', $ic === 5, "n={$ic}");
$ph = Db::one('SELECT * FROM page_heat WHERE site_id = ? AND path = ? AND el_id = ?', [$sid, '/landing', 'el-btn']);
ok('page_heat el-btn clicks=2', $ph !== null && (int) $ph['clicks'] === 2, var_export($ph ? (int) $ph['clicks'] : null, true));
$phHero = Db::one('SELECT * FROM page_heat WHERE site_id = ? AND path = ? AND el_id = ?', [$sid, '/landing', 'el-hero']);
ok('page_heat el-hero clicks=1', $phHero !== null && (int) $phHero['clicks'] === 1);
$phScroll = Db::one('SELECT * FROM page_heat WHERE site_id = ? AND path = ? AND el_id = ?', [$sid, '/landing', '']);
ok('page_heat 页级 scroll/dwell 落 el_id=""（scrolls/dwell_avg_ms）', $phScroll !== null && (int) $phScroll['scrolls'] >= 1 && (int) $phScroll['dwell_avg_ms'] > 0, var_export($phScroll ? [(int)$phScroll['scrolls'], (int)$phScroll['dwell_avg_ms']] : null, true));
// 再写一批让 upsert 累加
Analytics::recordInteraction(['ev_type' => 'click', 'path' => '/landing', 'el_id' => 'el-btn', 'el_type' => 'widget'], $sid);
$ph2 = Db::one('SELECT * FROM page_heat WHERE site_id = ? AND path = ? AND el_id = ?', [$sid, '/landing', 'el-btn']);
ok('page_heat upsert 累加 clicks=3', $ph2 !== null && (int) $ph2['clicks'] === 3, var_export($ph2 ? (int) $ph2['clicks'] : null, true));

echo "== (c) pageHeat 聚合 + heat_value ==\n";
$heat = Analytics::pageHeat($sid, '/landing', 30);
ok('pageHeat 返回 /landing 页', isset($heat['pages']['/landing']));
$els = $heat['pages']['/landing']['elements'] ?? [];
$byEl = [];
foreach ($els as $e) { $byEl[$e['el_id']] = $e; }
ok('pageHeat el-btn clicks=3', isset($byEl['el-btn']) && (int) $byEl['el-btn']['clicks'] === 3, var_export($byEl['el-btn'] ?? null, true));
ok('heat_value 归一：最热=1.0', isset($byEl['el-btn']) && (float) $byEl['el-btn']['heat_value'] === 1.0, var_export($byEl['el-btn']['heat_value'] ?? null, true));
ok('heat_value el-hero < el-btn', isset($byEl['el-hero']) && (float) $byEl['el-hero']['heat_value'] < (float) ($byEl['el-btn']['heat_value'] ?? 2));
ok('elements 按 clicks 倒序', $els !== [] && (int) $els[0]['clicks'] >= (int) ($els[1]['clicks'] ?? 0));

echo "== (c) recordInteraction 校验/钳制 ==\n";
$before = (int) Db::val('SELECT COUNT(*) FROM interaction_events WHERE site_id = ?', [$sid]);
Analytics::recordInteraction(['ev_type' => 'bogus', 'path' => '/x'], $sid);
ok('非法 ev_type 不写', (int) Db::val('SELECT COUNT(*) FROM interaction_events WHERE site_id = ?', [$sid]) === $before);
Analytics::recordInteraction(['ev_type' => 'click', 'path' => '/z', 'el_id' => 'e', 'x' => 5.0, 'y' => -2.0, 'scroll_depth' => 9.0], $sid);
$z = Db::one('SELECT * FROM interaction_events WHERE site_id = ? AND path = ? AND el_id = ? ORDER BY ts DESC LIMIT 1', [$sid, '/z', 'e']);
ok('坐标/深度钳制到 0..1', $z !== null && (float) $z['x_norm'] === 1.0 && (float) $z['y_norm'] === 0.0 && (float) $z['scroll_depth'] === 1.0, var_export($z, true));

echo "== adAttribution 聚合 ==\n";
$attr = Analytics::adAttribution($sid, 30, 20);
ok('adAttribution by_campaign 含 spring-promo', count($attr['by_campaign']) >= 1 && (string) ($attr['by_campaign'][0]['campaign'] ?? '') === 'spring-promo', json_encode($attr['by_campaign']));
ok('adAttribution recent 含 click_id', count($attr['recent']) >= 1 && str_contains((string) ($attr['recent'][0]['click_id'] ?? ''), 'gclid=abc123'));

echo "\npass=$pass fail=$fail\n";
if ($fail) { fwrite(STDOUT, "FAILURES:\n" . implode("\n", $failures) . "\n"); }
exit($fail === 0 ? 0 : 1);
