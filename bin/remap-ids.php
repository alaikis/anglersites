<?php
/**
 * 一次性数据迁移：把存量 ULID 主键全量重映射为 shortuuid，并同步更新所有引用列。
 *
 * 用法：
 *   php bin/remap-ids.php [--db=PATH] [--no-backup] [--force] [--dry-run]
 *
 * 为何不用「声明外键」：实际库里多数表未声明 FOREIGN KEY（仅模板有），
 * 因此改用「全局 old→new 主键映射 + 对所有 TEXT 列精确替换」的方式，
 * 无论列是否声明外键、列名是否 *_id，只要其值等于某个旧主键，都会被替换为对应新主键，
 * 从而保证 site_id / collection_id / entry_id / owner_id / entity_id 等引用一致。
 *
 * 安全：单事务 + PRAGMA foreign_keys=OFF；提交前 foreign_key_check；迁移前备份；幂等标记。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
Env::load($root . '/.env');

$opt = ['db' => null, 'no-backup' => false, 'force' => false, 'dry-run' => false];
foreach ($argv ?? [] as $a) {
    if (str_starts_with($a, '--db=')) { $opt['db'] = substr($a, 5); }
    elseif ($a === '--no-backup') { $opt['no-backup'] = true; }
    elseif ($a === '--force') { $opt['force'] = true; }
    elseif ($a === '--dry-run') { $opt['dry-run'] = true; }
}

$dbPath = $opt['db'] ?: (Env::get('DB_PATH') ?: 'data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
$dbPath = realpath($dbPath) ?: $dbPath;
if (!is_file($dbPath)) { fwrite(STDERR, "找不到数据库：{$dbPath}\n"); exit(2); }

$marker = $root . '/data/.shortuuid_migrated';
if (!$opt['force'] && is_file($marker)) {
    $m = trim((string) file_get_contents($marker));
    if ($m === $dbPath) { fwrite(STDOUT, "已迁移（{$dbPath}），跳过。用 --force 可强制重跑。\n"); exit(0); }
    fwrite(STDOUT, "标记属于另一库（{$m}），继续迁移当前库。\n");
}

function shortId(): string
{
    $al = '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    $o = '';
    for ($i = 0; $i < 22; $i++) { $o .= $al[random_int(0, 56)]; }
    return $o;
}
function qi(string $s): string { return '"' . str_replace('"', '""', $s) . '"'; }

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$tables = [];
foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") as $r) {
    $n = (string) $r['name'];
    if (str_starts_with($n, '_')) { continue; } // 跳过临时映射表
    $tables[] = $n;
}
// 每表列信息
$cols = [];
$idTables = [];
foreach ($tables as $t) {
    $cols[$t] = [];
    foreach ($pdo->query('PRAGMA table_info(' . qi($t) . ')') as $c) {
        $cols[$t][] = ['name' => (string) $c['name'], 'type' => strtoupper((string) $c['type']), 'pk' => (int) $c['pk']];
        if (strtolower((string) $c['name']) === 'id' && (int) $c['pk'] > 0) { $idTables[$t] = true; }
    }
}

fwrite(STDOUT, '库：' . $dbPath . "\n");
fwrite(STDOUT, '主键表(' . count($idTables) . ')：' . implode(',', array_keys($idTables)) . "\n");

if ($opt['dry-run']) { fwrite(STDOUT, "dry-run：未做任何修改。\n"); exit(0); }

// 备份
if (!$opt['no-backup']) {
    $bkDir = $root . '/data/backup';
    if (!is_dir($bkDir)) { @mkdir($bkDir, 0775, true); }
    $bk = $bkDir . '/pre-shortuuid-' . date('Ymd_His') . '.sqlite';
    if (!@copy($dbPath, $bk)) { fwrite(STDERR, "备份失败：{$bk}\n"); exit(3); }
    fwrite(STDOUT, "已备份：{$bk}\n");
}

$pdo->exec('PRAGMA foreign_keys=OFF');
$pdo->beginTransaction();
try {
    // 全局映射：所有 id 主键表的旧 id → 新 shortuuid
    $pdo->exec('DROP TABLE IF EXISTS _gmap');
    $pdo->exec('CREATE TEMP TABLE _gmap (old TEXT PRIMARY KEY, new TEXT NOT NULL)');
    $ins = $pdo->prepare('INSERT OR IGNORE INTO _gmap(old,new) VALUES(?,?)');
    $mapCount = 0;
    foreach (array_keys($idTables) as $t) {
        foreach ($pdo->query('SELECT id FROM ' . qi($t)) as $row) {
            $old = (string) $row['id'];
            if ($old === '') { continue; }
            $ins->execute([$old, shortId()]);
            $mapCount++;
        }
    }
    // 对所有表的每个 TEXT 列做精确替换（覆盖 id 与所有引用列，不依赖外键声明）
    $updated = 0;
    foreach ($tables as $t) {
        foreach ($cols[$t] as $c) {
            $ty = $c['type'];
            if ($ty !== '' && !str_contains($ty, 'TEXT') && !str_contains($ty, 'CHAR') && !str_contains($ty, 'CLOB')) {
                continue; // 跳过非文本列
            }
            $st = $pdo->prepare(
                'UPDATE ' . qi($t) . ' SET ' . qi($c['name'])
                . ' = (SELECT new FROM _gmap WHERE old = ' . qi($t) . '.' . qi($c['name']) . ')'
                . ' WHERE ' . qi($c['name']) . ' IN (SELECT old FROM _gmap)'
            );
            $st->execute();
            $updated += $st->rowCount();
        }
    }
    // 提交前外键校验（对声明了外键的库有效；本库多数无声明，作为兜底）
    $bad = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
    if ($bad !== []) { throw new RuntimeException('foreign_key_check 发现 ' . count($bad) . ' 条悬空引用'); }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    $pdo->exec('PRAGMA foreign_keys=ON');
    fwrite(STDERR, '迁移失败已回滚：' . $e->getMessage() . "\n");
    exit(4);
}
$pdo->exec('PRAGMA foreign_keys=ON');
file_put_contents($marker, $dbPath);
fwrite(STDOUT, "迁移完成：映射 {$mapCount} 个主键，替换 {$updated} 处取值（id + 引用列）。\n");
exit(0);
