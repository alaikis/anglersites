<?php
/**
 * 数据库一致性备份（CLI，供外部 Agent / cron 调用）
 *
 * 用法：
 *   php bin/backup.php --out <path> [--keep N] [--json]
 *
 *   --out <path>   备份输出路径。可以是目标文件路径，也可以是已存在（或待创建）的目录；
 *                  传目录时自动生成 db-<版本>-<时间戳>.sqlite。
 *   --keep N       仅保留输出目录中最近 N 份本脚本生成的备份（db-*.sqlite），更旧的删除。
 *                  不传则不清理任何历史备份。
 *   --json         单行 JSON 输出，便于 Agent 解析。
 *
 * 输出：
 *   成功 --json：{"ok":true,"out":"<绝对路径>","bytes":<整数>,"duration_ms":<整数>}
 *   失败 --json：{"ok":false,"code":"<错误码>","message":"<说明>"}
 *   不带 --json 时输出人读文本（失败信息走 STDERR）。
 *
 * 退出码：0 成功；1 执行失败；2 参数错误；3 需要人工介入（磁盘余量不足、校验失败）。
 *
 * 一致性说明：使用 SQLite 的 VACUUM INTO 生成快照，而不是复制数据库文件。
 * 本系统默认 WAL 模式，直接 cp 会漏掉 -wal 里未 checkpoint 的事务，得到损坏副本。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';

Env::load($root . '/.env');

/** 统一的失败出口：JSON 模式输出单行 JSON，否则写 STDERR */
function backup_fail(string $code, string $message, int $exitCode, bool $asJson): never
{
    if ($asJson) {
        fwrite(STDOUT, json_encode([
            'ok' => false,
            'code' => $code,
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    } else {
        fwrite(STDERR, '备份失败 [' . $code . ']：' . $message . PHP_EOL);
    }
    exit($exitCode);
}

/** 相对路径按项目根解析，统一成绝对路径（保留平台分隔符） */
function backup_abs(string $path, string $root): string
{
    $path = trim($path);
    $isAbs = str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
    if (!$isAbs) {
        $path = $root . '/' . ltrim($path, './');
    }
    $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    // 折叠 . 与 .. 段，避免路径穿越式输出
    $parts = [];
    foreach (explode(DIRECTORY_SEPARATOR, $path) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $seg;
    }
    $prefix = str_starts_with($path, DIRECTORY_SEPARATOR) ? DIRECTORY_SEPARATOR : '';
    return $prefix . implode(DIRECTORY_SEPARATOR, $parts);
}

$argvList = $argv ?? [];
$args = array_values(array_slice($argvList, 1));
$out = null;
$keep = null;
$asJson = false;

for ($i = 0; $i < count($args); $i++) {
    $a = (string) $args[$i];
    if ($a === '--json') {
        $asJson = true;
        continue;
    }
    if ($a === '--help' || $a === '-h') {
        fwrite(STDOUT, '用法：php bin/backup.php --out <path> [--keep N] [--json]' . PHP_EOL);
        exit(0);
    }
    if ($a === '--out') {
        $out = isset($args[$i + 1]) ? (string) $args[$i + 1] : '';
        $i++;
        continue;
    }
    if (str_starts_with($a, '--out=')) {
        $out = substr($a, strlen('--out='));
        continue;
    }
    if ($a === '--keep') {
        $keep = isset($args[$i + 1]) ? (string) $args[$i + 1] : '';
        $i++;
        continue;
    }
    if (str_starts_with($a, '--keep=')) {
        $keep = substr($a, strlen('--keep='));
        continue;
    }
    backup_fail('INVALID_ARGUMENT', '未知参数：' . $a, 2, $asJson);
}

if ($out === null || trim($out) === '') {
    backup_fail('INVALID_ARGUMENT', '缺少必填参数 --out <path>', 2, $asJson);
}
if ($keep !== null) {
    if (preg_match('/^\d+$/', $keep) !== 1 || (int) $keep < 1) {
        backup_fail('INVALID_ARGUMENT', '--keep 需为正整数，收到：' . $keep, 2, $asJson);
    }
    $keep = (int) $keep;
}

/* ---------- 1. 解析数据库位置（与 public/index.php 保持同一套规则） ---------- */
$dbEnv = (string) (Env::get('DB_PATH') ?: 'data/app.sqlite');
$dbPath = backup_abs($dbEnv, $root);
if (!is_file($dbPath)) {
    backup_fail('DB_NOT_FOUND', '数据库文件不存在：' . $dbPath, 1, $asJson);
}
$dbSize = (int) @filesize($dbPath);

/* ---------- 2. 解析输出位置 ---------- */
$outAbs = backup_abs($out, $root);
$outTrim = rtrim(trim($out));
$looksLikeDir = is_dir($outAbs)
    || str_ends_with($outTrim, '/')
    || str_ends_with($outTrim, '\\');

if ($looksLikeDir) {
    $version = '0.0.0';
    $vf = $root . '/VERSION';
    if (is_file($vf)) {
        $version = trim((string) @file_get_contents($vf)) ?: $version;
    }
    $version = preg_replace('/[^0-9A-Za-z._-]/', '', $version) ?: '0.0.0';
    $outAbs = rtrim($outAbs, DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'db-' . $version . '-' . date('Ymd-His') . '.sqlite';
}

$outDir = dirname($outAbs);
if (!is_dir($outDir)) {
    if (!@mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        backup_fail('OUT_DIR_UNWRITABLE', '无法创建输出目录：' . $outDir, 1, $asJson);
    }
}
if (!is_writable($outDir)) {
    backup_fail('OUT_DIR_UNWRITABLE', '输出目录不可写：' . $outDir, 1, $asJson);
}
if (is_file($outAbs)) {
    backup_fail('TARGET_EXISTS', '目标文件已存在，为避免覆盖历史备份已拒绝：' . $outAbs, 2, $asJson);
}

/* ---------- 3. 磁盘余量检查（需容纳快照并留施工余量：≥ 数据库大小 × 3） ---------- */
$free = @disk_free_space($outDir);
if ($free === false) {
    $free = @disk_free_space($root);
}
$need = $dbSize * 3;
if ($free !== false && $free < $need) {
    backup_fail(
        'DISK_SPACE_INSUFFICIENT',
        sprintf('磁盘余量不足：需要约 %d 字节（数据库 %d 字节 × 3），可用 %d 字节', $need, $dbSize, (int) $free),
        3,
        $asJson
    );
}

/* ---------- 4. 生成一致性快照（VACUUM INTO，必要时回退物理复制） ---------- */
$startedAt = microtime(true);
$tmp = '';
$bytes = 0;
$verification = '';
$tableCount = 0;

/** 清理快照临时文件及其日志/共享内存残留 */
$dropSnapshot = static function (string $path): void {
    foreach ([$path, $path . '-journal', $path . '-wal', $path . '-shm'] as $f) {
        if ($f !== '' && is_file($f)) {
            @unlink($f);
        }
    }
};

/**
 * 清掉快照残留的热日志。
 * Windows 下 SQLite 收尾时删除目标 -journal 可能因文件被占用而失败，
 * 残留的热日志会让快照在校验时被回滚成空库（quick_check=ok，table=0）。
 */
$dropHotJournal = static function (string $path): void {
    $journal = $path . '-journal';
    for ($i = 0; $i < 8 && is_file($journal); $i++) {
        @unlink($journal);
        clearstatcache(true, $journal);
        if (is_file($journal)) {
            usleep(30000);
        }
    }
};

/**
 * 生成快照。strategy=vacuum 走 VACUUM INTO；strategy=copy 先把 WAL 合并回主库再物理复制。
 * 后者作为兜底，保证在 VACUUM 目标文件被占用、日志残留的环境里仍能产出可用备份。
 */
$makeSnapshot = static function (string $target, string $strategy) use ($dbPath, $dropHotJournal): void {
    Db::init($dbPath);
    if ($strategy === 'copy') {
        Db::pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        clearstatcache(true, $dbPath);
        $wal = $dbPath . '-wal';
        if (is_file($wal) && (int) @filesize($wal) > 0) {
            throw new RuntimeException('WAL 未能合并回主库，跳过物理复制');
        }
        if (!@copy($dbPath, $target)) {
            throw new RuntimeException('物理复制主库失败：' . $dbPath);
        }
        return;
    }
    $quoted = str_replace("'", "''", $target);
    Db::pdo()->exec("VACUUM INTO '" . $quoted . "'");
    $dropHotJournal($target);
    clearstatcache(true, $target);
};

/* 依次尝试：VACUUM INTO 两次，仍不可用则回退到 checkpoint + 物理复制 */
$strategies = ['vacuum', 'vacuum', 'copy'];
$total = count($strategies);
foreach ($strategies as $idx => $strategy) {
    $tmp = $outDir . DIRECTORY_SEPARATOR . '.snapshot-' . bin2hex(random_bytes(6)) . '.sqlite';
    $buildError = '';
    try {
        $makeSnapshot($tmp, $strategy);
    } catch (Throwable $e) {
        $dropSnapshot($tmp);
        $buildError = $e->getMessage();
    }

    if ($buildError === '') {
        /* ---------- 5. 备份文件可用性校验（quick_check + 表数量） ---------- */
        try {
            $snap = new PDO('sqlite:' . $tmp, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $verification = strtolower((string) $snap->query('PRAGMA quick_check')->fetchColumn());
            $tableCount = (int) $snap->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn();
            $snap = null;
        } catch (Throwable $e) {
            $verification = 'error';
            $tableCount = 0;
            $buildError = $e->getMessage();
        }
        if ($verification === 'ok' && $tableCount >= 1) {
            break;
        }
    }

    $dropSnapshot($tmp);
    if (count($strategies) > 0 && $idx === $total - 1) {
        backup_fail(
            'VERIFY_FAILED',
            '备份文件校验未通过（' . $strategy . '：quick_check=' . ($verification ?: 'empty')
                . '，table=' . $tableCount . ($buildError !== '' ? '，错误=' . $buildError : '') . '）',
            3,
            $asJson
        );
    }
}

$bytes = (int) @filesize($tmp);
if ($bytes <= 0) {
    @unlink($tmp);
    backup_fail('VERIFY_FAILED', '备份文件为空：' . $tmp, 3, $asJson);
}

/* ---------- 6. 落位 ---------- */
if (!@rename($tmp, $outAbs)) {
    if (!@copy($tmp, $outAbs)) {
        @unlink($tmp);
        backup_fail('MOVE_FAILED', '无法写入目标文件：' . $outAbs, 1, $asJson);
    }
    @unlink($tmp);
}
$bytes = (int) @filesize($outAbs);

/* ---------- 7. 记录最近一次备份时间（供 GET /api/v1/system/info 读取） ---------- */
$stampOk = false;
try {
    $value = json_encode($outAbs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $rowId = Db::val("SELECT id FROM settings WHERE site_id = '0' AND key = 'system.last_backup_at'");
    if ($rowId !== null && $rowId !== '') {
        // 注意：Db::update 内部用 array_merge 合并行值与条件参数，占位符必须同为命名式，不能混用 ?
        Db::update('settings', ['value_json' => (string) $value], 'id = :row_id', ['row_id' => (string) $rowId]);
    } else {
        Db::insert('settings', [
            'id' => Str::ulid(),
            'site_id' => '0',
            'key' => 'system.last_backup_at',
            'value_json' => (string) $value,
        ]);
    }
    $written = Db::val("SELECT value_json FROM settings WHERE site_id = '0' AND key = 'system.last_backup_at'");
    $stampOk = is_string($written) && json_decode($written, true) === $outAbs;
} catch (Throwable $e) {
    $stampOk = false;
    if (!$asJson) {
        fwrite(STDERR, '提示：备份已完成，但写入最近备份时间记录失败：' . $e->getMessage() . PHP_EOL);
    }
}

/* ---------- 8. 保留策略（仅清理本脚本自己生成的 db-*.sqlite） ---------- */
$removed = 0;
if ($keep !== null) {
    $files = glob($outDir . DIRECTORY_SEPARATOR . 'db-*.sqlite') ?: [];
    $files = array_values(array_filter($files, static fn(string $f): bool => is_file($f)));
    usort($files, static fn(string $a, string $b): int => (@filemtime($b) <=> @filemtime($a)) ?: strcmp($b, $a));
    foreach (array_slice($files, $keep) as $old) {
        if ($old !== $outAbs && @unlink($old)) {
            $removed++;
        }
    }
}

$durationMs = (int) round((microtime(true) - $startedAt) * 1000);

if ($asJson) {
    fwrite(STDOUT, json_encode([
        'ok' => true,
        'out' => $outAbs,
        'bytes' => $bytes,
        'duration_ms' => $durationMs,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} else {
    fwrite(STDOUT, '备份完成：' . $outAbs . PHP_EOL);
    fwrite(STDOUT, '文件大小：' . $bytes . ' 字节' . PHP_EOL);
    fwrite(STDOUT, '校验结果：quick_check=' . $verification . PHP_EOL);
    fwrite(STDOUT, '最近备份时间记录：' . ($stampOk ? '已写入' : '写入失败（不影响备份文件）') . PHP_EOL);
    fwrite(STDOUT, '耗时：' . $durationMs . ' ms' . PHP_EOL);
    if ($keep !== null) {
        fwrite(STDOUT, '保留策略：最近 ' . $keep . ' 份，本次清理 ' . $removed . ' 份旧备份' . PHP_EOL);
    }
}

exit(0);
