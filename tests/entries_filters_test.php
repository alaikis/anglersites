<?php
/**
 * 文章/页面列表增强：日期范围筛选 + 分类筛选 + 页面父页面字段：php tests/entries_filters_test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Taxonomy', 'Auth'] as $f) {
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
$pid = (string) $pages['id'];
$mk = static function (string $id, string $slug, string $updated, string $status = 'draft', string $col = '', string $title = '') use ($site, $cid, $pid): void {
    $colId = $col !== '' ? $col : $cid;
    $data = ['title' => $title !== '' ? $title : $slug];
    Db::insert('entries', [
        'id' => $id, 'site_id' => $site, 'collection_id' => $colId, 'slug' => $slug, 'status' => $status,
        'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'draft_json' => null, 'rev' => 0,
        'created_at' => Str::now(), 'updated_at' => $updated, 'deleted_at' => null,
    ]);
    Search::syncEntry(['id' => $id, 'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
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

// 全文搜索：限定当前集合
$mk('page1', 'search-page', '2026-12-22T00:00:00Z', 'draft', $pid, '页面关键词');
$mk('post1', 'keyword-post', '2026-12-22T00:00:00Z', 'published', $cid, '文章关键词');
$mk('post2', 'keyword-draft', '2026-12-23T00:00:00Z', 'draft', $cid, '草稿关键词');
$inPosts = Entries::adminList($site, $posts, 1, 20, '关键词');
ok('posts 搜索命中本集合 2 条（不含页面）', (int) $inPosts['total'] === 2, 'total=' . $inPosts['total']);
$ids = array_map(static fn($e) => (string) $e['id'], $inPosts['items']);
ok('posts 搜索结果不含 pages 条目 page1', !in_array('page1', $ids, true), implode(',', $ids));
$inPages = Entries::adminList($site, $pages, 1, 20, '关键词');
ok('pages 搜索命中本集合 1 条（不含文章）', (int) $inPages['total'] === 1 && (string) ($inPages['items'][0]['id'] ?? '') === 'page1');

// 搜索叠加状态 / 日期 / 分类筛选
$pubOnly = Entries::adminList($site, $posts, 1, 20, '关键词', 'published');
ok('搜索 + 已发布 → 仅 post1', (int) $pubOnly['total'] === 1 && (string) ($pubOnly['items'][0]['id'] ?? '') === 'post1');
$qDate = Entries::adminList($site, $posts, 1, 20, 'page', '', '2025-01-01', '', '');
ok('搜索 + 日期 from=2025 → 仅 new1', (int) $qDate['total'] === 1 && (string) ($qDate['items'][0]['id'] ?? '') === 'new1');
$qTerm = Entries::adminList($site, $posts, 1, 20, 'page', '', '', '', (string) $term['id']);
ok('搜索 + 分类 term → 仅 new1', (int) $qTerm['total'] === 1 && (string) ($qTerm['items'][0]['id'] ?? '') === 'new1');

// 搜索分页：per=1 翻页不重复
$pg1 = Entries::adminList($site, $posts, 1, 1, '关键词');
$pg2 = Entries::adminList($site, $posts, 2, 1, '关键词');
ok('搜索分页 total=2 且两页各 1 条', (int) $pg1['total'] === 2 && count($pg1['items']) === 1 && count($pg2['items']) === 1);
ok('搜索分页第二页与第一页不同', (string) ($pg1['items'][0]['id'] ?? '') !== (string) ($pg2['items'][0]['id'] ?? ''));

// 搜索排除回收站
Entries::trash($site, 'post2');
$afterTrash = Entries::adminList($site, $posts, 1, 20, '关键词');
ok('回收站条目不出现在搜索结果', (int) $afterTrash['total'] === 1 && (string) ($afterTrash['items'][0]['id'] ?? '') === 'post1');

@unlink($tmp);
echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) { foreach ($fails as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
