<?php
/**
 * 建库 / 迁移：php bin/migrate.php [--fresh]
 * --fresh 会删掉现有库（仅开发期用，执行前会二次确认提示）
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';

Env::load($root . '/.env');
$dbPath = Env::get('DB_PATH') ?: ($root . '/data/app.sqlite');
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
$fresh = in_array('--fresh', $argv, true);

if ($fresh) {
    fwrite(STDOUT, "即将删除数据库文件：{$dbPath}\n输入 yes 确认：");
    $ans = trim((string) fgets(STDIN));
    if ($ans !== 'yes') {
        fwrite(STDOUT, "已取消。\n");
        exit(1);
    }
    foreach (['', '-wal', '-shm'] as $suffix) {
        if (is_file($dbPath . $suffix)) {
            unlink($dbPath . $suffix);
        }
    }
}

@mkdir(dirname($dbPath), 0775, true);

$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA journal_mode = WAL');
$pdo->exec('PRAGMA busy_timeout = 5000');
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');

$applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$files = glob($root . '/migrations/*.sql') ?: [];
sort($files);

$count = 0;
foreach ($files as $file) {
    $version = basename($file);
    if (in_array($version, $applied, true)) {
        fwrite(STDOUT, "skip  {$version}\n");
        continue;
    }
    $sql = file_get_contents($file);
    $pdo->exec($sql);
    $stmt = $pdo->prepare('INSERT INTO schema_migrations(version, applied_at) VALUES(?, ?)');
    $stmt->execute([$version, date('Y-m-d H:i:s')]);
    fwrite(STDOUT, "apply {$version}\n");
    $count++;
}

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
fwrite(STDOUT, sprintf("\n完成：应用 %d 个迁移，库文件 %s\n表(%d)：%s\n", $count, $dbPath, count($tables), implode(', ', $tables)));
