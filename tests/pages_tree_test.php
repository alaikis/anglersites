<?php
/**
 * 页面层级树：DFS 顺序/深度 + 无环保护 + 设父级持久化：php tests/pages_tree_test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Auth'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');
$tmp = sys_get_temp_dir() . '/ptree_' . bin2hex(random_bytes(4)) . '.sqlite';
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

$site = 'sT';
Collections::seedDefaults($site);
$pages = null;
foreach (Collections::listOf($site) as $c) {
    if ((string) $c['slug'] === 'pages') { $pages = $c; break; }
}
ok('pages 集合存在', $pages !== null);
$cid = (string) $pages['id'];

$mk = static function (string $id, string $slug, string $parent) use ($site, $cid): void {
    Db::insert('entries', [
        'id' => $id, 'site_id' => $site, 'collection_id' => $cid, 'slug' => $slug, 'status' => 'draft',
        'data_json' => json_encode(['title' => $slug, 'slug' => $slug, 'parent' => $parent]),
        'draft_json' => null, 'rev' => 0, 'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => null,
    ]);
};
$mk('pa', 'a', '');
$mk('pb', 'b', 'a');
$mk('pc', 'c', 'b');
$mk('pd', 'd', '');

$tree = Entries::pageTree($site, $pages);
$order = array_map(static fn($r) => (string) $r['slug'], $tree);
$depth = array_map(static fn($r) => (int) $r['_depth'], $tree);
ok('树顺序 a,b,c,d（父先子后）', $order === ['a', 'b', 'c', 'd'], implode(',', $order));
ok('深度 0,1,2,0', $depth === [0, 1, 2, 0], implode(',', $depth));

// 同级 sort 排序：把 d 的 sort 设为 -1 → 根级里 d 排到 a 前
$eD = Entries::get($site, 'pd');
$dd = $eD['data'];
$dd['sort'] = -1;
Entries::update($site, $pages, 'pd', $dd, (int) $eD['rev'], true);
$tS = Entries::pageTree($site, $pages);
ok('sort=-1 让 d 排到同级最前', (string) ($tS[0]['slug'] ?? '') === 'd');

// 设父级持久化（模拟拖动改父级走 Entries::update）
$entry = Entries::get($site, 'pc');
$data = $entry['data'];
$data['parent'] = 'a';
Entries::update($site, $pages, 'pc', $data, (int) $entry['rev'], true);
$tree2 = Entries::pageTree($site, $pages);
$dmap = [];
foreach ($tree2 as $r) { $dmap[(string) $r['slug']] = (int) $r['_depth']; }
ok('改父级后 c 深度=1（父=a）', ($dmap['c'] ?? -1) === 1);

// 成环保护：a 的父设为 c → 不 hang，仍返回全部 4 个
$entryA = Entries::get($site, 'pa');
$da = $entryA['data'];
$da['parent'] = 'c';
Entries::update($site, $pages, 'pa', $da, (int) $entryA['rev'], true);
$tree3 = Entries::pageTree($site, $pages);
ok('成环时仍返回全部 4 个（无死循环）', count($tree3) === 4);

// 筛选：关键词 / 状态（与列表一致的筛选语义）
$mk('q1', 'alpha', '');
$mk('q2', 'alpha-child', 'alpha');
$mk('q3', 'beta', '');
$fq = Entries::pageTree($site, $pages, 'alpha');
$fqSlugs = array_map(static fn($r) => (string) $r['slug'], $fq);
ok('pageTree q=alpha 只留匹配项', $fqSlugs === ['alpha', 'alpha-child'], implode(',', $fqSlugs));
$fqDepth = array_map(static fn($r) => (int) $r['_depth'], $fq);
ok('pageTree q=alpha 保留父子深度 0,1', $fqDepth === [0, 1], implode(',', $fqDepth));
Entries::publish($site, 'q3');
$fs = Entries::pageTree($site, $pages, '', 'published');
$fsSlugs = array_map(static fn($r) => (string) $r['slug'], $fs);
ok('pageTree status=published 只返回已发布页', in_array('beta', $fsSlugs, true) && !in_array('alpha', $fsSlugs, true), implode(',', $fsSlugs));
ok('pageTree q + status 无交集返回空', Entries::pageTree($site, $pages, 'alpha', 'published') === []);
ok('pageTree q 无命中返回空', Entries::pageTree($site, $pages, 'no-such-keyword') === []);

// 删除提升子页：trash 父页后子页 parent 清空
$mk('pp', 'pp', '');
$mk('cc', 'cc', 'pp');
Entries::trash($site, 'pp');
$rc = Entries::get($site, 'cc');
ok('软删父页后子页提升为顶级', trim((string) ($rc['data']['parent'] ?? 'x')) === '');

// 永久删除同样提升
$mk('pp2', 'pp2', '');
$mk('cc2', 'cc2', 'pp2');
Entries::forceDelete($site, 'pp2');
$rc2 = Entries::get($site, 'cc2');
ok('永久删除父页后子页提升为顶级', trim((string) ($rc2['data']['parent'] ?? 'x')) === '');

@unlink($tmp);
echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) { foreach ($fails as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
