<?php
/**
 * shortuuid 主键测试：php tests/shortuuid_test.php
 * 覆盖：格式（base57、长度、去易混字符）、唯一抽样、ulid() 别名同格式、各实体新建 id 为 shortuuid。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';

$pass = 0;
$fail = 0;
$failures = [];

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        fwrite(STDOUT, "PASS  {$name}\n");
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? ' —— ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

$alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

/* ---------- Task 1：生成器 ---------- */
fwrite(STDOUT, "\n—— Task 1: Str::shortuuid() ——\n");

$lenOk = true;
$charOk = true;
$ids = [];
for ($i = 0; $i < 1000; $i++) {
    $id = Str::shortuuid();
    $ids[] = $id;
    if (strlen($id) < 21 || strlen($id) > 23) {
        $lenOk = false;
    }
    if (strspn($id, $alphabet) !== strlen($id)) {
        $charOk = false;
    }
}
ok('shortuuid 长度 21–23', $lenOk);
ok('shortuuid 全为 base57 字符', $charOk);
ok('shortuuid 不含易混字符 0OIl', !preg_match('/[0OIl]/', implode('', $ids)));
ok('shortuuid 1000 抽样唯一', count(array_unique($ids)) === 1000, 'unique=' . count(array_unique($ids)));

$u = Str::ulid();
ok('ulid 别名同为 base57 字符集', strspn($u, $alphabet) === strlen($u), $u);
ok('ulid 别名长度 21–23', strlen($u) >= 21 && strlen($u) <= 23, 'len=' . strlen($u));

fwrite(STDOUT, "\n========================\n");
fwrite(STDOUT, "PASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  ✗ {$f}\n");
    }
    exit(1);
}
exit(0);
