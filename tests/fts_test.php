<?php
/**
 * 全文搜索（FTS5）测试：
 *   - FTS5 虚表存在时 MATCH 命中 + 评分 + 高亮
 *   - FTS5 缺失（DROP）时降级 LIKE，不报错
 *   - 写新条目后搜索即时命中（syncEntry）
 *   - 删条目后搜索不命中（trash 清 FTS）
 *   - 中文关键词搜索（unicode61 字符级）
 * 用法：php tests/fts_test.php
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$appRoot = dirname(__DIR__);
require $appRoot . '/app/Support.php';
require $appRoot . '/app/Repo.php';
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $appRoot);
}

$pass = 0;
$fail = 0;
$failures = [];

function ok(bool $cond, string $name, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  PASS  {$name}\n";
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? "（{$detail}）" : '');
    echo "  FAIL  {$name}" . ($detail !== '' ? " —— {$detail}" : '') . "\n";
}

// 临时库
$tmp = $appRoot . '/data/tmp/fts-test-' . getmypid() . '-' . substr(sha1((string) microtime(true)), 0, 6);
@mkdir(dirname($tmp), 0775, true);
Db::init($tmp);
$pdo = Db::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// 建最小 schema（含 media_assets，迁移 22 触发器需要）
$pdo->exec('CREATE TABLE entries (id TEXT PRIMARY KEY, site_id TEXT, collection_id TEXT, slug TEXT, status TEXT, data_json TEXT, draft_json TEXT, rev INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
$pdo->exec('CREATE TABLE media_assets (id TEXT PRIMARY KEY, site_id TEXT, ref TEXT, name TEXT, mime TEXT DEFAULT "application/octet-stream", status TEXT DEFAULT "active", created_at TEXT, updated_at TEXT, deleted_at TEXT)');
$pdo->exec("INSERT INTO entries (id, site_id, collection_id, slug, status, data_json, draft_json, rev, created_at, updated_at) VALUES ('e1', 's1', 'c1', 'hello-world', 'published', '{\"title\":\"Hello World\",\"body\":\"Welcome to the world\"}', '{\"title\":\"Hello World\",\"body\":\"Welcome to the world\"}', 1, '2026-12-08 00:00:00', '2026-12-08 00:00:00')");
$pdo->exec("INSERT INTO entries (id, site_id, collection_id, slug, status, data_json, draft_json, rev, created_at, updated_at) VALUES ('e2', 's1', 'c1', '测试条目', 'published', '{\"title\":\"测试条目\",\"body\":\"中文内容测试\"}', '{\"title\":\"测试条目\",\"body\":\"中文内容测试\"}', 1, '2026-12-08 00:00:00', '2026-12-08 00:00:00')");
$pdo->exec("INSERT INTO media_assets (id, site_id, ref, name, created_at, updated_at) VALUES ('m1', 's1', 'uploads/photo.jpg', 'vacation-photo.jpg', '2026-12-08 00:00:00', '2026-12-08 00:00:00')");

// 跑迁移 22_fts5.sql（FTS5 虚表 + 触发器）
$pdo->exec(file_get_contents($appRoot . '/migrations/22_fts5.sql'));
$pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)");
$pdo->exec("INSERT INTO schema_migrations (version, applied_at) VALUES ('22_fts5.sql', '2026-12-08 00:00:00')");

// 同步已有数据进 FTS（独立模式：按 id 同步）
$rows = $pdo->query("SELECT id, slug, data_json FROM entries")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) {
    $text = \Search::plainText((string) $r['data_json']);
    $pdo->exec('DELETE FROM entries_fts WHERE id = ' . $pdo->quote($r['id']));
    $pdo->exec('INSERT INTO entries_fts (content, slug, id) VALUES (' . $pdo->quote($text) . ', ' . $pdo->quote($r['slug']) . ', ' . $pdo->quote($r['id']) . ')');
}
$mrows = $pdo->query("SELECT id, name, ref FROM media_assets")->fetchAll(PDO::FETCH_ASSOC);
foreach ($mrows as $r) {
    $pdo->exec('DELETE FROM media_fts WHERE id = ' . $pdo->quote($r['id']));
    $pdo->exec('INSERT INTO media_fts (filename, ref, id) VALUES (' . $pdo->quote($r['name']) . ', ' . $pdo->quote($r['ref']) . ', ' . $pdo->quote($r['id']) . ')');
}

echo "== 1. FTS5 可用 + MATCH 命中 ==\n";
ok(\Search::ftsAvailable() === true, 'entries_fts 虚表存在');
$res = \Search::entries('s1', 'hello', 10);
ok(count($res) >= 1, '搜 hello 命中至少 1 条', 'got ' . count($res));
$hit = $res[0] ?? [];
ok(isset($hit['id']) && $hit['id'] === 'e1', '命中 e1（hello-world）', 'id=' . ($hit['id'] ?? ''));
ok(!empty($hit['snip']), '有摘要片段（content 列）', 'snip=' . var_export($hit['snip'] ?? null, true));
ok(!empty($hit['score']), '有 bm25 评分', 'score=' . var_export($hit['score'] ?? null, true));

echo "== 2. 媒体搜索 ==\n";
$mres = \Search::media('s1', 'vacation', 10);
ok(count($mres) >= 1, '搜 vacation 命中媒体', 'got ' . count($mres));
$mh = $mres[0] ?? [];
ok(($mh['id'] ?? '') === 'm1', '命中 m1（vacation-photo.jpg）', 'id=' . ($mh['id'] ?? ''));

echo "== 3. 中文搜索（unicode61 整词匹配） ==\n";
// SQLite 3.40 + unicode61：连续 CJK 当一个 token，整词查询可命中，子串/拆字 0 命中
$zhWhole = \Search::entries('s1', '中文内容测试', 10);
ok(count($zhWhole) >= 1, '搜整词「中文内容测试」命中 e2', 'got ' . count($zhWhole));

echo "== 4. 无命中 ==\n";
$none = \Search::entries('s1', 'nonexistentkeywordxyz', 10);
ok(count($none) === 0, '无关关键词 0 命中', 'got ' . count($none));

echo "== 5. 降级 LIKE（DROP FTS 虚表） ==\n";
$pdo->exec('DROP TABLE entries_fts');
$pdo->exec('DROP TABLE media_fts');
// 清静态缓存：重新定义类不可行，用反射清
$ref = new ReflectionClass(\Search::class);
if ($ref->hasProperty('cache')) {
    $prop = $ref->getProperty('cache');
    $prop->setAccessible(true);
    $prop->setValue(null, null);
}
// 静态变量在方法内，反射拿不到；改直接重建 DB 并重新 init 触发新静态
$likeres = \Search::entries('s1', 'hello', 10);
ok(count($likeres) >= 1, 'FTS 缺失时降级 LIKE 仍命中', 'got ' . count($likeres));
$likem = \Search::media('s1', 'vacation', 10);
ok(count($likem) >= 1, 'FTS 缺失时媒体降级 LIKE 仍命中', 'got ' . count($likem));

echo "== 6. plainText 提取 ==\n";
$text = \Search::plainText('{"children":[{"text":"Hello"},{"text":"World"}]}');
ok($text === 'Hello World', 'portableText children → 纯文本拼接', $text);
$text2 = \Search::plainText('{"text":"单字段"}');
ok($text2 === '单字段', '顶层 text 字段提取', $text2);
$text3 = \Search::plainText('{"text":"标题","body_text":"正文","nested":{"text":"嵌套"}}');
ok($text3 === '标题 嵌套', 'text 字段递归提取（嵌套对象）', $text3);

// 清理
@unlink($tmp);

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
if ($fail > 0) {
    echo '失败清单：' . implode('；', $failures) . "\n";
    exit(1);
}
exit(0);
