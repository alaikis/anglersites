<?php
/**
 * 统计页访问日志：默认标签 + 国家/状态/爬虫/路径/标签筛选 + 翻页：php tests/analytics_log_filter_test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');
$tmp = sys_get_temp_dir() . '/anl_' . bin2hex(random_bytes(4)) . '.sqlite';
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();

$pass = 0; $fail = 0; $fails = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $fails;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $fails[] = $n . ($d !== '' ? "  — {$d}" : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}

$site = 'sA';
$day = Str::day();
$mk = static function (string $id, string $path, string $country, int $bot, ?string $tag) use ($site, $day): void {
    $row = ['id' => $id, 'site_id' => $site, 'ts' => Str::now(), 'day' => $day, 'path' => $path, 'status' => 200, 'is_bot' => $bot, 'country' => $country];
    if ($tag !== null) { $row['log_tag'] = $tag; }
    Db::insert('analytics_events', $row);
};
$mk('a', '/x', 'US', 0, 'default');
$mk('b', '/y', 'US', 1, 'bot');
$mk('c', '/z', 'JP', 0, 'paid');
$mk('d', '/x/2', 'US', 0, 'default');
$mk('e', '/plain', 'US', 0, null); // 不指定标签 → 走默认 'default'

$r = Analytics::recentEvents($site, ['days' => 30]);
ok('全部(30天)=5', (int) $r['total'] === 5);

$r = Analytics::recentEvents($site, ['days' => 30, 'country' => 'US']);
ok('国家=US → 4', (int) $r['total'] === 4);

$r = Analytics::recentEvents($site, ['days' => 30, 'bot' => '1']);
ok('仅机器 → 1', (int) $r['total'] === 1);

$r = Analytics::recentEvents($site, ['days' => 30, 'bot' => '0']);
ok('仅真人 → 4', (int) $r['total'] === 4);

$r = Analytics::recentEvents($site, ['days' => 30, 'path' => '/x']);
ok('路径包含 /x → 2', (int) $r['total'] === 2);

$r = Analytics::recentEvents($site, ['days' => 30, 'log_tag' => 'paid']);
ok('标签=paid → 1', (int) $r['total'] === 1);

$r = Analytics::recentEvents($site, ['days' => 30], 2, 2);
ok('翻页 per=2 page=2 → 返回 2 条', count($r['items']) === 2);
ok('翻页 total=5 page=2', (int) $r['total'] === 5 && (int) $r['page'] === 2);

$def = Db::one('SELECT log_tag FROM analytics_events WHERE id = ?', ['e']);
ok('未指定标签默认 default', (string) ($def['log_tag'] ?? '') === 'default');

$cs = Analytics::countries($site, 30);
$codes = array_map(static fn($x) => strtoupper((string) $x['country']), $cs);
ok('countries 含 US/JP', in_array('US', $codes, true) && in_array('JP', $codes, true));

@unlink($tmp);
echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) { foreach ($fails as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
