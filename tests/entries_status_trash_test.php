<?php
/**
 * 文章/页面列表：状态筛选 + 回收站 + 恢复 + 永久删除：php tests/entries_status_trash_test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');
$tmp = sys_get_temp_dir() . '/ent_' . bin2hex(random_bytes(4)) . '.sqlite';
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

$site = 'sX';
$col = Collections::create($site, 'posts', '博客文章', 'collection', [
    ['slug' => 'title', 'label' => '标题', 'type' => 'string', 'required' => 1, 'indexed' => 1],
], '/blog/{slug}');
$cid = (string) $col['id'];
$mk = static function (string $id, string $slug, string $status, ?string $del = null) use ($site, $cid): void {
    Db::insert('entries', [
        'id' => $id, 'site_id' => $site, 'collection_id' => $cid, 'slug' => $slug, 'status' => $status,
        'data_json' => json_encode(['title' => $slug]), 'draft_json' => null, 'rev' => 0,
        'created_at' => Str::now(), 'updated_at' => Str::now(), 'deleted_at' => $del,
    ]);
};
$mk('e1', 'a', 'published');
$mk('e2', 'b', 'published');
$mk('e3', 'c', 'draft');
$mk('e4', 'd', 'trashed', Str::now());

ok('全部(排除回收站)=3', Entries::adminList($site, $col, 1, 20, '', '')['total'] === 3);
ok('已发布=2', Entries::adminList($site, $col, 1, 20, '', 'published')['total'] === 2);
ok('草稿=1', Entries::adminList($site, $col, 1, 20, '', 'draft')['total'] === 1);
ok('回收站=1', Entries::adminList($site, $col, 1, 20, '', 'trashed')['total'] === 1);

$c = Entries::statusCounts($site, $col);
ok('计数 all=3', (int) ($c['all'] ?? -1) === 3);
ok('计数 published=2', (int) ($c['published'] ?? -1) === 2);
ok('计数 draft=1', (int) ($c['draft'] ?? -1) === 1);
ok('计数 trashed=1', (int) ($c['trashed'] ?? -1) === 1);

Entries::restore($site, 'e4');
$row = Db::one('SELECT status, deleted_at FROM entries WHERE id = ?', ['e4']);
ok('恢复后 status=draft', (string) ($row['status'] ?? '') === 'draft');
ok('恢复后 deleted_at 为空', ($row['deleted_at'] ?? null) === null);
ok('恢复后回收站=0', Entries::adminList($site, $col, 1, 20, '', 'trashed')['total'] === 0);

Entries::forceDelete($site, 'e1');
ok('永久删除后该行不存在', Db::one('SELECT id FROM entries WHERE id = ?', ['e1']) === null);
ok('永久删除后全部=3', Entries::adminList($site, $col, 1, 20, '', '')['total'] === 3);

@unlink($tmp);
echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) { foreach ($fails as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
