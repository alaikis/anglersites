<?php
/**
 * shortuuid 存量迁移测试：php tests/shortuuid_migrate_test.php
 * 拷贝开发库→记录迁移前状态→跑 bin/remap-ids.php→断言：
 *   行数不变、id 为 shortuuid、引用列悬空数不因迁移增加、二次执行幂等。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
Env::load($root . '/.env');

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$al = '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
$isShort = static fn(string $s): bool => strlen($s) >= 21 && strlen($s) <= 23 && strspn($s, $al) === strlen($s);

$marker = $root . '/data/.shortuuid_migrated';
@unlink($marker);

$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/su_migrate_' . bin2hex(random_bytes(4)) . '.sqlite';
copy($root . '/data/app.sqlite', $tmp);

function counts(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") as $r) {
        $t = (string) $r['name'];
        if (str_starts_with($t, '_')) { continue; }
        $out[$t] = (int) $pdo->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', $t) . '"')->fetchColumn();
    }
    return $out;
}
function hasCol(PDO $p, string $t, string $c): bool
{
    if (!$p->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $p->quote($t))->fetchColumn()) { return false; }
    foreach ($p->query('PRAGMA table_info("' . str_replace('"', '""', $t) . '")') as $ci) { if ($ci['name'] === $c) { return true; } }
    return false;
}
/** @return array{total:int,detail:array<int,string>} */
function dangling(PDO $p, array $checks): array
{
    $total = 0; $detail = [];
    foreach ($checks as [$ch, $col, $pa]) {
        if (!hasCol($p, $ch, $col) || !hasCol($p, $pa, 'id')) { continue; }
        $n = (int) $p->query('SELECT COUNT(*) FROM "' . $ch . '" WHERE "' . $col . '" IS NOT NULL AND "' . $col . '" NOT IN (SELECT id FROM "' . $pa . '")')->fetchColumn();
        if ($n > 0) { $total += $n; $detail[] = "{$ch}.{$col}={$n}"; }
    }
    return ['total' => $total, 'detail' => $detail];
}

$refChecks = [
    ['collections', 'site_id', 'sites'],
    ['entries', 'site_id', 'sites'],
    ['entries', 'collection_id', 'collections'],
    ['fields', 'collection_id', 'collections'],
    ['entry_revisions', 'entry_id', 'entries'],
    ['media', 'site_id', 'sites'],
    ['variants', 'site_id', 'sites'],
    ['variants', 'entry_id', 'entries'],
];

// 迁移前状态
$pdo = new PDO('sqlite:' . $tmp);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$before = counts($pdo);
$dangBefore = dangling($pdo, $refChecks);
$oldSite = (string) ($pdo->query('SELECT id FROM sites LIMIT 1')->fetchColumn() ?: '');

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/remap-ids.php') . ' --db=' . escapeshellarg($tmp);
$out = [];
$rc = 0;
exec($cmd . ' 2>&1', $out, $rc);
fwrite(STDOUT, "--- 迁移输出 ---\n" . implode("\n", $out) . "\n--- rc={$rc} ---\n");
ok('迁移退出码 0', $rc === 0, 'rc=' . $rc);
ok('迁移前备份存在', (bool) glob($root . '/data/backup/pre-shortuuid-*.sqlite'));

// 迁移后
$pdo = new PDO('sqlite:' . $tmp);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$after = counts($pdo);
ok('迁移前后所有表行数一致', $before === $after, json_encode(array_diff_assoc($before, $after)));

$fk = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
ok('迁移后无声明外键悬空', $fk === [], 'violations=' . count($fk));

$bad = 0;
foreach (['sites', 'collections', 'entries'] as $t) {
    foreach ($pdo->query('SELECT id FROM "' . $t . '"') as $r) { if (!$isShort((string) $r['id'])) { $bad++; } }
}
ok('sites/collections/entries 的 id 全为 shortuuid', $bad === 0, 'bad=' . $bad);

$newSite = (string) ($pdo->query('SELECT id FROM sites LIMIT 1')->fetchColumn() ?: '');
ok('站点主键已由旧 ULID 变为新 shortuuid', $oldSite !== '' && $newSite !== $oldSite, "old={$oldSite} new={$newSite}");

// 引用完整性：迁移不应新增悬空（开发库本身可能已有历史孤儿行）
$dangAfter = dangling($pdo, $refChecks);
ok('迁移未新增悬空引用（前=' . $dangBefore['total'] . '，后=' . $dangAfter['total'] . '）', $dangAfter['total'] === $dangBefore['total'], 'after=' . implode(',', $dangAfter['detail']));

// 幂等：二次执行识别标记跳过、数据不变
$out2 = [];
$rc2 = 0;
exec($cmd . ' 2>&1', $out2, $rc2);
$pdo = new PDO('sqlite:' . $tmp);
$sample2 = (string) ($pdo->query('SELECT id FROM sites LIMIT 1')->fetchColumn() ?: '');
ok('二次执行识别标记跳过（退出 0）', $rc2 === 0 && (str_contains(implode(' ', $out2), '已迁移') || str_contains(implode(' ', $out2), '跳过')), implode(' ', $out2));
ok('二次执行不改变数据', $sample2 === $newSite, "a={$newSite} b={$sample2}");

@unlink($tmp);
@unlink($marker);

fwrite(STDOUT, "\n========================\n");
fwrite(STDOUT, "PASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
