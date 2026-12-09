<?php
/**
 * 单机多应用部署目录隔离测试：APP_ID 驱动数据/备份/日志/临时目录派生，多实例互不覆盖。
 * 仅验证路径派生字符串（无需真实 DB），覆盖兼容/隔离/显式覆盖/备份名场景。
 * 用法：php tests/app_isolation_test.php
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$appRoot = dirname(__DIR__);
require $appRoot . '/app/Support.php';
require $appRoot . '/app/Update.php';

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

/** 重置 Env 变量为指定键值对（隔离用例间状态） */
function setEnv(array $vars): void
{
    $ref = new ReflectionClass(Env::class);
    $prop = $ref->getProperty('vars');
    $prop->setAccessible(true);
    $prop->setValue(null, $vars);
}

echo "== 1. 兼容：APP_ID 未设 → 原路径 ==\n";
setEnv([]);
ok(Update::dataDir() === 'data' || str_ends_with(Update::dataDir(), '/data') || basename(Update::dataDir()) === 'data',
    'dataDir 回退 data', Update::dataDir());
ok(basename(Update::backupDir()) === 'backups', 'backupDir 回退顶层 backups', Update::backupDir());
ok(Env::dbPath() === 'data/app.sqlite', 'dbPath 回退 data/app.sqlite', Env::dbPath());
ok(Env::appId() === '', 'appId 空');

echo "== 2. 隔离 A：APP_ID=vintedl ==\n";
setEnv(['APP_ID' => 'vintedl']);
ok(Env::dbPath() === 'data/vintedl/app.sqlite', 'dbPath 派生 data/vintedl/app.sqlite', Env::dbPath());
ok(basename(Update::dataDir()) === 'vintedl' && str_contains(Update::dataDir(), 'data'),
    'dataDir 含 data/vintedl', Update::dataDir());
ok(str_contains(Update::tempDir(), 'vintedl') && str_ends_with(Update::tempDir(), 'tmp'),
    'tempDir 含 data/vintedl/tmp', Update::tempDir());
ok(str_contains(Update::logDir(), 'vintedl') && str_ends_with(Update::logDir(), 'logs'),
    'logDir 含 data/vintedl/logs', Update::logDir());
ok(str_contains(Update::backupDir(), 'vintedl') && str_ends_with(Update::backupDir(), 'backups'),
    'backupDir 含 data/vintedl/backups', Update::backupDir());

echo "== 3. 隔离 B：APP_ID=shop 与 A 完全隔离 ==\n";
setEnv(['APP_ID' => 'shop']);
$shopDb = Env::dbPath();
$shopBk = Update::backupDir();
setEnv(['APP_ID' => 'vintedl']);
$vinDb = Env::dbPath();
$vinBk = Update::backupDir();
ok($shopDb !== $vinDb, 'dbPath 不同（shop vs vintedl）', "$shopDb vs $vinDb");
ok($shopBk !== $vinBk, 'backupDir 不同', "$shopBk vs $vinBk");

echo "== 4. 显式 BACKUP_DIR 优先于派生 ==\n";
setEnv(['APP_ID' => 'vintedl', 'BACKUP_DIR' => '/custom/backup']);
ok(Update::backupDir() === '/custom/backup', '显式 BACKUP_DIR 优先', Update::backupDir());

echo "== 5. 显式 DB_PATH 绝对路径 → dataDir=父目录 ==\n";
setEnv(['APP_ID' => 'vintedl', 'DB_PATH' => '/opt/cms/db.sqlite']);
ok(Env::dbPath() === '/opt/cms/db.sqlite', '显式 DB_PATH 优先', Env::dbPath());
ok(Update::dataDir() === '/opt/cms', 'dataDir 用 DB_PATH 父目录', Update::dataDir());

echo "== 6. 备份文件名含 APP_ID 前缀 ==\n";
setEnv(['APP_ID' => 'vintedl']);
// 模拟 Update::apply 的备份名拼接逻辑
$id = Env::appId();
$prefix = $id !== '' ? "code-{$id}-" : 'code-';
$backupName = $prefix . '1.0.0-' . date('Ymd-His') . '.zip';
ok(str_starts_with($backupName, 'code-vintedl-'), '备份名含 code-vintedl- 前缀', $backupName);
setEnv([]);
$prefix2 = Env::appId() !== '' ? "code-" . Env::appId() . '-' : 'code-';
ok($prefix2 === 'code-', 'APP_ID 空前缀为 code-（兼容老备份清理）');

echo "== 7. 显式 TEMP_DIR / LOG_DIR 优先 ==\n";
setEnv(['APP_ID' => 'vintedl', 'TEMP_DIR' => '/x/tmp', 'LOG_DIR' => '/x/logs']);
ok(Update::tempDir() === '/x/tmp', '显式 TEMP_DIR 优先', Update::tempDir());
ok(Update::logDir() === '/x/logs', '显式 LOG_DIR 优先', Update::logDir());

// 清理
setEnv([]);

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
if ($fail > 0) {
    echo '失败清单：' . implode('；', $failures) . "\n";
    exit(1);
}
exit(0);
