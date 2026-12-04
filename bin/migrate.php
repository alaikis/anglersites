<?php
/**
 * 建库 / 迁移：php bin/migrate.php [选项]
 *
 * 选项：
 *   --fresh            删掉现有库重来（仅开发期用，需输入 yes 二次确认）
 *   --if-pending       只在有未应用迁移时才动库；已是最新则直接退出 0
 *   --status           只读打印状态（已应用 / 待应用 / 缺表），不改库
 *   --verify           全部迁移后校验关键表真实存在（默认 AI 内核 5 张表）
 *   --verify=a,b,c     自定要校验的表，逗号分隔
 *   --quiet            只输出错误（供脚本调用）
 *   -h, --help         显示帮助
 *
 * 退出码：0 成功/无待应用；1 参数错误或取消；3 迁移失败；4 迁移后自检不通过
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Migrator.php';

if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
if (is_file($root . '/.env')) {
    Env::load($root . '/.env');
}

$fresh = false;
$ifPending = false;
$statusOnly = false;
$quiet = false;
$verifyTables = null;

$usage = static function (): void {
    $lines = [
        '用法：php bin/migrate.php [选项]',
        '  --fresh           删库重建（需输入 yes 确认）',
        '  --if-pending      仅当有未应用迁移时才执行',
        '  --status          只读查看迁移状态',
        '  --verify[=a,b,c]  迁移后自检关键表是否存在',
        '  --quiet           只输出错误',
    ];
    fwrite(STDOUT, implode("\n", $lines) . "\n");
};

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '-h' || $arg === '--help') {
        $usage();
        exit(0);
    }
    if ($arg === '--fresh') {
        $fresh = true;
        continue;
    }
    if ($arg === '--if-pending') {
        $ifPending = true;
        continue;
    }
    if ($arg === '--status' || $arg === '--check') {
        $statusOnly = true;
        continue;
    }
    if ($arg === '--quiet') {
        $quiet = true;
        continue;
    }
    if ($arg === '--verify') {
        $verifyTables = [];
        continue;
    }
    if (str_starts_with($arg, '--verify=')) {
        $list = explode(',', substr($arg, 9));
        $verifyTables = array_values(array_filter(array_map('trim', $list), static fn($v) => $v !== ''));
        continue;
    }
    fwrite(STDERR, "未知参数：{$arg}\n");
    $usage();
    exit(1);
}

$say = static function (string $line) use (&$quiet): void {
    if (!$quiet) {
        fwrite(STDOUT, $line . "\n");
    }
};

$migrator = new Migrator($root);
$dbPath = $migrator->dbPath();

/* ---------------- 只读状态 ---------------- */
if ($statusOnly) {
    $st = $migrator->status();
    fwrite(STDOUT, "库文件：{$st['db']}" . ($st['exists'] ? '' : '（尚未创建）') . "\n");
    fwrite(STDOUT, sprintf(
        "迁移文件 %d 个，已应用 %d 个，待应用 %d 个\n",
        count($st['files']),
        count($st['applied']),
        count($st['pending'])
    ));
    if ($st['pending'] !== []) {
        fwrite(STDOUT, '待应用：' . implode(', ', $st['pending']) . "\n");
    }
    if ($st['exists']) {
        fwrite(STDOUT, sprintf("表(%d)：%s\n", count($st['tables']), implode(', ', $st['tables'])));
    }
    if ($st['missing_required'] !== []) {
        fwrite(STDOUT, '缺关键表：' . implode(', ', $st['missing_required']) . "\n");
        exit(4);
    }
    exit(0);
}

/* ---------------- 删库重建 ---------------- */
if ($fresh) {
    if (!$quiet) {
        fwrite(STDOUT, "即将删除数据库文件：{$dbPath}\n输入 yes 确认：");
    }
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
    $say('已删除旧库，准备全量重建');
}

/* ---------------- 无待应用则早退 ---------------- */
if ($ifPending && !$fresh) {
    $st = $migrator->status();
    if ($st['pending'] === []) {
        $say(sprintf('无待应用迁移（已应用 %d 个），库文件 %s', count($st['applied']), $dbPath));
        if ($verifyTables !== null) {
            $tables = $verifyTables !== [] ? $verifyTables : Migrator::REQUIRED_TABLES;
            $ver = $migrator->verify(null, $tables);
            if (!$ver['ok']) {
                fwrite(STDERR, "\n[自检失败] 缺表：" . implode(', ', $ver['missing']) . "\n");
                exit(4);
            }
            $say('自检通过：' . implode(', ', $ver['present']) . ' 均在');
        }
        exit(0);
    }
    $say('待应用 ' . count($st['pending']) . ' 个迁移：' . implode(', ', $st['pending']));
}

/* ---------------- 执行迁移 ---------------- */
$result = $migrator->run(static function (string $line) use (&$quiet): void {
    if (!$quiet) {
        fwrite(STDOUT, $line . "\n");
    }
});

if (!$result['ok']) {
    fwrite(STDERR, "\n[失败] " . $result['error'] . "\n");
    if ($result['applied'] !== []) {
        fwrite(STDERR, '[已应用] ' . implode(', ', $result['applied']) . "\n");
    }
    fwrite(STDERR, "[提示] 该迁移文件已整体回滚，未写入版本记录；修好后重跑本命令即可。\n");
    exit(3);
}

$say(sprintf(
    "\n完成：应用 %d 个迁移（跳过 %d 个已应用），库文件 %s",
    count($result['applied']),
    count($result['skipped']),
    $dbPath
));
$say(sprintf("表(%d)：%s", count($result['tables']), implode(', ', $result['tables'])));

/* ---------------- 迁移后自检 ---------------- */
if ($verifyTables !== null) {
    $tables = $verifyTables !== [] ? $verifyTables : Migrator::REQUIRED_TABLES;
    $ver = $migrator->verify(null, $tables);
    if (!$ver['ok']) {
        fwrite(STDERR, "\n[自检失败] 缺表：" . implode(', ', $ver['missing']) . "\n");
        fwrite(STDERR, '[已有] ' . implode(', ', $ver['present']) . "\n");
        exit(4);
    }
    $say('自检通过：' . implode(', ', $ver['present']) . ' 均在');
}

exit(0);
