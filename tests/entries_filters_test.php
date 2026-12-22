<?php
/**
 * 文章/页面列表增强：日期范围筛选 + 分类筛选 + 页面父页面字段：php tests/entries_filters_test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Taxonomy'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');
$tmp = sys_get_temp_dir() . '/ef_' . bin2hex(random_bytes(4)) . '.sqlite';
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

$site = 'sF';
Collections::seedDefaults($site);
$cols = [];
foreach (Collections::listOf($site) as $c) {
    $cols[(string) $c['slug']] = $c;
}
$posts = $cols['posts'] ?? null;
$pages = $cols['pages'] ?? null;

ok('默认含 posts 集合', $posts !== null);
ok('默认含 pages 集合', $pages !== null);
$pageFieldSlugs = array_map(static fn($f) => (string) $f['slug'], (array) ($pages['fields'] ?? []));
ok('pages 集合含 parent 字段', in_array('parent', $pageFieldSlugs, true));

$cid = (string) $posts['id'];
$mk = static function (string $id, string $slug, string $updated) use ($site, $cid): void {
    Db::insert('entries', [
        'id' => $id, 'site_id' => $site, 'collection_id' => $cid, 'slug' => $slug, 'status' => 'draft',
        'data_json' => json_encode(['title' => $slug]), 'draft_json' => null, 'rev' => 0,
        'created_at' => Str::now(), 'updated_at' => $updated, 'deleted_at' => null,
    ]);
};
$mk('old1', 'old-page', '2020-01-01T00:00:00Z');
$mk('new1', 'new-page', '2026-12-22T00:00:00Z');

ok('日期范围 from=2025 → 1', (int) Entries::adminList($site, $posts, 1, 20, '', '', '2025-01-01', '', '')['total'] === 1);
ok('日期范围 to=2021 → 1', (int) Entries::adminList($site, $posts, 1, 20, '', '', '', '2021-01-01', '')['total'] === 1);
ok('日期范围 2000..2100 → 2', (int) Entries::adminList($site, $posts, 1, 20, '', '', '2000-01-01', '2100-01-01', '')['total'] === 2);
ok('日期范围 from=2100 → 0', (int) Entries::adminList($site, $posts, 1, 20, '', '', '2100-01-01', '', '')['total'] === 0);

$term = Taxonomy::create($site, ['taxonomy' => 'category', 'name' => 'News']);
Taxonomy::attach($site, 'new1', [(string) $term['id']]);
ok('分类筛选 term → 1', (int) Entries::adminList($site, $posts, 1, 20, '', '', '', '', (string) $term['id'])['total'] === 1);
ok('无该分类 term → 0', (int) Entries::adminList($site, $posts, 1, 20, '', '', '', '', 'no-such-term')['total'] === 0);

$map = Taxonomy::termsForEntries($site, ['new1', 'old1']);
ok('termsForEntries 命中 new1 的分类', isset($map['new1']) && (string) ($map['new1'][0]['name'] ?? '') === 'News');
ok('termsForEntries 空输入返回 []', Taxonomy::termsForEntries($site, []) === []);

@unlink($tmp);
echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) { foreach ($fails as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
