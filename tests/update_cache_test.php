<?php
/**
 * 更新检查缓存与当前 VERSION 的一致性回归测试：
 * 升级到新版本后，旧的 update-check.json 不能继续把当前版本误报为“有新版本可用”。
 * 用法：php tests/update_cache_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Update.php';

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
    $failures[] = $name . ($detail !== '' ? " ({$detail})" : '');
    echo "  FAIL  {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

$tempDir = Update::tempDir();
@mkdir($tempDir, 0775, true);
$cacheFile = $tempDir . '/update-check.json';
$backup = is_file($cacheFile) ? (string) file_get_contents($cacheFile) : null;
$current = Update::current();
$write = static function (array $payload) use ($cacheFile): void {
    file_put_contents($cacheFile, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
};

try {
    echo "== 1. 缓存 latest 与当前版本相同，但旧 update_available=true ==\n";
    $write([
        'ok' => true,
        'cached_at' => time(),
        'current' => '1.3.005',
        'latest' => $current,
        'update_available' => true,
        'error' => '',
    ]);
    $last = Update::lastCheck();
    ok(is_array($last) && ($last['current'] ?? '') === $current, 'lastCheck 回填当前版本', (string) ($last['current'] ?? ''));
    ok(is_array($last) && ($last['update_available'] ?? true) === false, '同版本不再误报有新版本');
    $cached = Update::check(false);
    ok(($cached['update_available'] ?? true) === false, 'check(false) 走缓存时同样归一化');

    echo "== 2. 缓存 latest 高于当前版本，即使 update_available=false 也应修正为 true ==\n";
    $write([
        'ok' => true,
        'cached_at' => time(),
        'current' => '1.3.005',
        'latest' => '9.9.999',
        'update_available' => false,
        'error' => '',
    ]);
    $last2 = Update::lastCheck();
    ok(is_array($last2) && ($last2['update_available'] ?? false) === true, '更高版本正确判定为可更新');
    ok(is_array($last2) && ($last2['latest'] ?? '') === '9.9.999', 'latest 版本号保留');

    echo "== 3. 失败缓存不伪造 update_available ==\n";
    $write([
        'ok' => false,
        'cached_at' => time(),
        'current' => $current,
        'latest' => '',
        'update_available' => true,
        'error' => 'network down',
    ]);
    $last3 = Update::lastCheck();
    ok(is_array($last3) && ($last3['ok'] ?? true) === false, '失败缓存保留 ok=false');
    ok(is_array($last3) && ($last3['update_available'] ?? true) === true, '失败缓存不强改字段（面板按 lastOk 判定）');
} finally {
    if ($backup !== null) {
        file_put_contents($cacheFile, $backup);
    } else {
        @unlink($cacheFile);
    }
}

echo "\nTOTAL pass={$pass} fail={$fail}\n";
if ($fail > 0) {
    echo 'FAILURES: ' . implode('; ', $failures) . "\n";
    exit(1);
}
exit(0);
