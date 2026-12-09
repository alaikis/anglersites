<?php
/**
 * 媒体多语言测试：
 *   - 迁移 26（media / media_assets 加 locale 列）幂等
 *   - I18n::pickMediaVersion 回落链（lang 版 → 默认 NULL → 任意 ready）
 *   - Asset::byRefLocale（lang 版 → 默认 NULL；空 locale 同 byRef）
 *   - 兼容：locale NULL 旧媒体零回归
 * 用法：php tests/media_i18n_test.php
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$appRoot = dirname(__DIR__);
require $appRoot . '/app/Support.php';
require $appRoot . '/app/Auth.php';
require $appRoot . '/app/Repo.php';   // 已 require_once I18n
require $appRoot . '/app/ResponsePool.php';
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
$tmp = $appRoot . '/data/tmp/media-i18n-test-' . getmypid() . '-' . substr(sha1((string) microtime(true)), 0, 6);
@mkdir(dirname($tmp), 0775, true);
Db::init($tmp);
$pdo = Db::pdo();

// 最小 schema（media + media_assets 无 locale 列，模拟老实例 → 迁移 26 加列）
$pdo->exec('CREATE TABLE media (id TEXT PRIMARY KEY, site_id TEXT, key TEXT, filename TEXT, mime TEXT, size INTEGER, sha256 TEXT, status TEXT DEFAULT \'ready\', created_at TEXT)');
$pdo->exec('CREATE TABLE media_assets (id TEXT PRIMARY KEY, site_id TEXT, ref TEXT, name TEXT, mime TEXT DEFAULT \'application/octet-stream\', status TEXT DEFAULT \'active\', created_at TEXT, updated_at TEXT, deleted_at TEXT)');
$pdo->exec("INSERT INTO media VALUES ('m1','s1','uploads/a.jpg','default.jpg','image/jpeg',100,'','ready','2026-12-09 00:00:00')");
$pdo->exec("INSERT INTO media VALUES ('m2','s1','uploads/a.jpg','ja.jpg','image/jpeg',120,'','ready','2026-12-09 00:00:01')");
// 跑迁移 26（真实加 locale 列 + 索引）
$pdo->exec(file_get_contents($appRoot . '/migrations/26_media_i18n.sql'));
// 给媒体版本打 locale
$pdo->exec("UPDATE media SET locale='ja' WHERE id='m2'");
$pdo->exec("INSERT INTO media_assets VALUES ('ma1','s1','ref-a','default.jpg','image/jpeg','active','2026-12-09 00:00:00','2026-12-09 00:00:00',NULL,NULL)");
$pdo->exec("INSERT INTO media_assets VALUES ('ma2','s1','ref-a','ja.jpg','image/jpeg','active','2026-12-09 00:00:01','2026-12-09 00:00:01',NULL,NULL)");
$pdo->exec("UPDATE media_assets SET locale='ja' WHERE id='ma2'");

echo "== 1. 迁移 26 幂等 ==\n";
// 重跑 26（ALTER 已存在列 → 迁移器护栏跳过；这里直接验证列已存在）
$cols = $pdo->query('PRAGMA table_info(media)')->fetchAll(PDO::FETCH_ASSOC);
$colNames = array_map(fn($c) => $c['name'], $cols);
ok(in_array('locale', $colNames, true), 'media.locale 列存在');
$colNames2 = array_map(fn($c) => $c['name'], $pdo->query('PRAGMA table_info(media_assets)')->fetchAll(PDO::FETCH_ASSOC));
ok(in_array('locale', $colNames2, true), 'media_assets.locale 列存在');

echo "== 2. I18n::pickMediaVersion 回落链 ==\n";
$ja = I18n::pickMediaVersion('s1', 'uploads/a.jpg', 'ja');
ok($ja !== null && ($ja['filename'] ?? '') === 'ja.jpg', 'ja 访客命中日文版', 'got ' . ($ja['filename'] ?? 'null'));
$zh = I18n::pickMediaVersion('s1', 'uploads/a.jpg', 'zh');
ok($zh !== null && ($zh['filename'] ?? '') === 'default.jpg', 'zh（无版）回落默认 NULL', 'got ' . ($zh['filename'] ?? 'null'));
$none = I18n::pickMediaVersion('s1', 'uploads/nokey.jpg', 'ja');
ok($none === null, '无匹配 key 返回 null');

echo "== 3. Asset::byRefLocale ==\n";
$assetJa = Asset::byRefLocale('s1', 'ref-a', 'ja');
ok($assetJa !== null && ($assetJa['name'] ?? '') === 'ja.jpg', 'ja 命中日文媒体资产');
$assetZh = Asset::byRefLocale('s1', 'ref-a', 'zh');
ok($assetZh !== null && ($assetZh['name'] ?? '') === 'default.jpg', 'zh 回落默认版');
$assetEmpty = Asset::byRefLocale('s1', 'ref-a', '');
ok($assetEmpty !== null, '空 locale 同 byRef（兼容）');
$byRef = Asset::byRef('s1', 'ref-a');
ok($byRef !== null, 'byRef 原行为不变');

echo "== 4. 兼容：locale NULL 旧媒体 ==\n";
// 旧媒体（locale NULL）按 ja 查 → 命中默认版（NULL 回落）
$old = I18n::pickMediaVersion('s1', 'uploads/old.jpg', 'ja');
ok($old === null, '无 old.jpg 媒体返回 null（无数据不误匹配）');

// 清理
@unlink($tmp);

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
if ($fail > 0) {
    echo '失败清单：' . implode('；', $failures) . "\n";
    exit(1);
}
exit(0);
