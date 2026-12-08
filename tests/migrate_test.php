<?php
/**
 * 专项测试：数据表迁移器（app/Migrator.php）
 * 用法：php tests/migrate_test.php
 * 覆盖：全新库应用、幂等重跑、失败整份回滚并中止、关键表自检、status 只读、pending 判定
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$appRoot = dirname(__DIR__);
require $appRoot . '/app/Support.php';
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $appRoot);
}
require $appRoot . '/app/Migrator.php';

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

function rmrf(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (array_diff((array) @scandir($dir), ['.', '..']) as $item) {
        $p = $dir . '/' . $item;
        is_dir($p) ? rmrf($p) : @unlink($p);
    }
    @rmdir($dir);
}

function makeRoot(string $base, string $name, array $migrations): string
{
    $root = $base . '/' . $name;
    @mkdir($root . '/migrations', 0775, true);
    foreach ($migrations as $file => $sql) {
        file_put_contents($root . '/migrations/' . $file, $sql);
    }
    return $root;
}

$base = $appRoot . '/data/tmp/migrator-test-' . getmypid() . '-' . substr(sha1((string) microtime(true)), 0, 6);
rmrf($base);
@mkdir($base, 0775, true);

echo "== 1. 全新库：全部应用 ==\n";
$rootA = makeRoot($base, 'a', [
    '001_init.sql' => "CREATE TABLE t_a (id INTEGER PRIMARY KEY, name TEXT);\n",
    '002_more.sql' => "CREATE TABLE t_b (id INTEGER PRIMARY KEY);\nCREATE INDEX idx_t_b ON t_b(id);\n",
    '010_add.sql'  => "ALTER TABLE t_a ADD COLUMN note TEXT;\n",
]);
$dbA = $rootA . '/app.sqlite';
$mA = new Migrator($rootA, $dbA);
ok($mA->dbPath() === $dbA, 'dbPath 解析为绝对路径', $mA->dbPath());
ok(count($mA->files()) === 3, 'files() 列出 3 个迁移文件', (string) count($mA->files()));
ok(count($mA->pending()) === 3, '新库 pending=3', (string) count($mA->pending()));

$r1 = $mA->run();
ok($r1['ok'] === true, '首次 run 成功', $r1['error']);
ok($r1['applied'] === ['001_init.sql', '002_more.sql', '010_add.sql'], '按文件名顺序应用', implode(',', $r1['applied']));
$pdoA = $mA->open(false);
ok($mA->tableExists($pdoA, 't_a') && $mA->tableExists($pdoA, 't_b'), '表 t_a / t_b 已建');
ok(in_array('idx_t_b', $mA->tables($pdoA), true) === false, '索引不出现在 tables() 列表（只列表）');
ok($mA->applied($pdoA) === ['001_init.sql', '002_more.sql', '010_add.sql'], '版本表记录 3 条');

echo "== 2. 幂等：重跑不重复执行 ==\n";
$r2 = $mA->run();
ok($r2['ok'] === true && $r2['applied'] === [], '二次 run 应用 0 个', implode(',', $r2['applied']));
ok(count($r2['skipped']) === 3, '二次 run 跳过 3 个', (string) count($r2['skipped']));
ok($mA->hasPending() === false, '应用后 hasPending=false');

echo "== 3. 关键表自检 ==\n";
$v1 = $mA->verify($pdoA, ['t_a', 't_b']);
ok($v1['ok'] === true && $v1['missing'] === [], 'verify 存在的表通过');
$v2 = $mA->verify($pdoA, ['t_a', 'ai_providers', 'ai_runs']);
ok($v2['ok'] === false && $v2['missing'] === ['ai_providers', 'ai_runs'], 'verify 报出缺表', implode(',', $v2['missing']));
ok(in_array('ai_agents', Migrator::REQUIRED_TABLES, true), 'REQUIRED_TABLES 含 ai_agents 等内核表');

echo "== 4. 失败迁移：整份回滚 + 立即中止 ==\n";
$rootB = makeRoot($base, 'b', [
    '001_good.sql' => "CREATE TABLE t_good (id INTEGER PRIMARY KEY);\n",
    '002_bad.sql'  => "CREATE TABLE t_bad (id INTEGER PRIMARY KEY);\nINSERT INTO no_such_table VALUES (1);\n",
    '003_late.sql' => "CREATE TABLE t_late (id INTEGER PRIMARY KEY);\n",
]);
$dbB = $rootB . '/app.sqlite';
$mB = new Migrator($rootB, $dbB);
$r3 = $mB->run();
ok($r3['ok'] === false, '含错迁移时 run 返回失败');
ok($r3['failed'] === '002_bad.sql', '定位到失败文件 002_bad.sql', $r3['failed']);
ok($r3['applied'] === ['001_good.sql'], '失败文件之前的已应用并保留', implode(',', $r3['applied']));
$pdoB = $mB->open(false);
ok($mB->tableExists($pdoB, 't_good') === true, '001 的表仍在');
ok($mB->tableExists($pdoB, 't_bad') === false, '002 建的表被整体回滚（不留半张表）');
ok($mB->tableExists($pdoB, 't_late') === false, '失败后不再继续 003');
ok($mB->applied($pdoB) === ['001_good.sql'], '版本表未记录失败版本');

echo "== 5. 修好后重跑只补剩余 ==\n";
file_put_contents($rootB . '/migrations/002_bad.sql', "CREATE TABLE t_bad (id INTEGER PRIMARY KEY);\n");
$r4 = $mB->run();
ok($r4['ok'] === true && $r4['applied'] === ['002_bad.sql', '003_late.sql'], '仅补应用剩余 2 个', implode(',', $r4['applied']));

echo "== 6. status 只读（库不存在也不创建） ==\n";
$rootC = makeRoot($base, 'c', ['001_x.sql' => "CREATE TABLE t_x (id INTEGER PRIMARY KEY);\n"]);
$dbC = $rootC . '/sub/app.sqlite';
$mC = new Migrator($rootC, $dbC);
$st = $mC->status();
ok($st['exists'] === false, '库文件尚不存在');
ok($st['pending'] === ['001_x.sql'], 'pending 视为全部', implode(',', $st['pending']));
ok(!is_file($dbC), 'status 不创建库文件');
ok($st['missing_required'] !== [], '缺关键表被列出');

echo "== 7. 幂等护栏：列已存在时重复 ALTER 不报错 ==\n";
// 模拟老实例：010_add.sql 已手动加过 note 列，版本表却未记录 010 → 重跑 010 裸 ALTER 应被护栏跳过
$rootD = makeRoot($base, 'd', [
    '001_init.sql' => "CREATE TABLE t_a (id INTEGER PRIMARY KEY, name TEXT, note TEXT);\n",
    '010_add.sql'  => "ALTER TABLE t_a ADD COLUMN note TEXT;\n",
]);
$dbD = $rootD . '/app.sqlite';
$mD = new Migrator($rootD, $dbD);
$r5 = $mD->run();
ok($r5['ok'] === true, '列已存在时 run 成功（护栏跳过重复 ALTER）', $r5['error']);
ok($r5['applied'] === ['001_init.sql', '010_add.sql'], '两个文件都记入版本表', implode(',', $r5['applied']));
// 重跑验证幂等
$r6 = $mD->run();
ok($r6['ok'] === true && $r6['applied'] === [], '二次 run 应用 0 个（版本表已记录）', implode(',', $r6['applied']));

echo "== 8. 幂等护栏：索引已存在时 CREATE INDEX（无 IF NOT EXISTS）不报错 ==\n";
// 模拟老实例：001 已建过 idx_a 索引，版本表未记录 011 → 重跑 011 裸 CREATE INDEX 应被护栏跳过
$rootE = makeRoot($base, 'e', [
    '001_init.sql' => "CREATE TABLE t_e (id INTEGER PRIMARY KEY, name TEXT);\nCREATE INDEX idx_e ON t_e(name);\n",
    '011_idx.sql'  => "CREATE INDEX idx_e ON t_e(name);\n",
]);
$dbE = $rootE . '/app.sqlite';
$mE = new Migrator($rootE, $dbE);
$r7 = $mE->run();
ok($r7['ok'] === true, '索引已存在时 run 成功（护栏跳过重复 CREATE INDEX）', $r7['error']);
ok($r7['applied'] === ['001_init.sql', '011_idx.sql'], '两个文件都记入版本表', implode(',', $r7['applied']));
$r8 = $mE->run();
ok($r8['ok'] === true && $r8['applied'] === [], '二次 run 应用 0 个', implode(',', $r8['applied']));

echo "== 9. --if-pending 语义（bin/migrate.php） ==\n";
$php = PHP_BINARY !== '' ? PHP_BINARY : 'php';
$script = $appRoot . '/bin/migrate.php';
$cmd = escapeshellarg($php) . ' ' . escapeshellarg($script) . ' --if-pending --quiet';
$out = [];
$code = 0;
@exec($cmd . ' 2>&1', $out, $code);
ok($code === 0, '真实库 --if-pending 退出码 0（已是最新）', 'rc=' . $code . ' ' . implode(' | ', array_slice($out, 0, 2)));
$out2 = [];
$code2 = 0;
@exec(escapeshellarg($php) . ' ' . escapeshellarg($script) . ' --status', $out2, $code2);
$joined = implode("\n", $out2);
ok($code2 === 0 && str_contains($joined, '迁移文件'), '--status 输出状态且退出码 0', 'rc=' . $code2);

rmrf($base);

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
if ($fail > 0) {
    echo '失败清单：' . implode('；', $failures) . "\n";
    exit(1);
}
exit(0);
