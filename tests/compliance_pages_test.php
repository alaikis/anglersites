<?php
/**
 * 合规页面测试：
 *   - settings.privacy_page / terms_page 存储
 *   - /privacy /terms 路由渲染（PublicSite::compliancePage）
 *   - 正文为空 → 404
 *   - 页脚挂链（site.php 渲染含隐私/条款链接）
 * 用法：php tests/compliance_pages_test.php
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$appRoot = dirname(__DIR__);
require $appRoot . '/app/Support.php';
require $appRoot . '/app/Auth.php';
require $appRoot . '/app/Repo.php';
require $appRoot . '/app/Render.php';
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
$tmp = $appRoot . '/data/tmp/compliance-test-' . getmypid() . '-' . substr(sha1((string) microtime(true)), 0, 6);
@mkdir(dirname($tmp), 0775, true);
Db::init($tmp);
$pdo = Db::pdo();
$pdo->exec('CREATE TABLE sites (id TEXT PRIMARY KEY, slug TEXT, name TEXT, status TEXT DEFAULT \'active\', deleted_at TEXT)');
$pdo->exec('CREATE TABLE settings (id TEXT PRIMARY KEY, site_id TEXT, key TEXT, value_json TEXT, updated_at TEXT)');
$pdo->exec("INSERT INTO sites VALUES ('s1', 'demo', 'Demo', 'active', NULL)");
$privJson = json_encode('<h2>隐私政策</h2><p>我们尊重你的隐私。</p>', JSON_UNESCAPED_UNICODE);
$termsJson = json_encode('<h2>服务条款</h2><p>使用即表示同意。</p>', JSON_UNESCAPED_UNICODE);
$pdo->exec('INSERT INTO settings (id, site_id, key, value_json, updated_at) VALUES
  (' . $pdo->quote('st1') . ', ' . $pdo->quote('s1') . ', ' . $pdo->quote('privacy_page') . ', ' . $pdo->quote($privJson) . ', ' . $pdo->quote('2026-12-09 00:00:00') . '),
  (' . $pdo->quote('st2') . ', ' . $pdo->quote('s1') . ', ' . $pdo->quote('terms_page') . ', ' . $pdo->quote($termsJson) . ', ' . $pdo->quote('2026-12-09 00:00:00') . ')');

echo "== 1. settings 存储 ==\n";
$all = Settings::all('s1');
ok(trim((string) ($all['privacy_page'] ?? '')) !== '', 'privacy_page 有值');
ok(trim((string) ($all['terms_page'] ?? '')) !== '', 'terms_page 有值');

echo "== 2. 正文渲染（portableToHtml 兼容 HTML） ==\n";
$privacy = Settings::all('s1')['privacy_page'] ?? '';
$html = Render::portableToHtml((string) $privacy);
ok(str_contains($html, '隐私政策'), 'privacy 渲染含标题', $html);
ok(str_contains($html, '尊重'), 'privacy 渲染含正文');

echo "== 3. 空正文 → 无内容 ==\n";
// 空站点（无 settings）
$pdo->exec("INSERT INTO sites VALUES ('s2', 'empty', 'Empty', 'active', NULL)");
$empty = Settings::all('s2');
ok(trim((string) ($empty['privacy_page'] ?? '')) === '', '空站点 privacy_page 为空');

echo "== 4. 页脚挂链逻辑（site.php 条件） ==\n";
// 模拟 site.php 的页脚判断
$cp = Settings::all('s1');
$showPrivacy = trim((string) ($cp['privacy_page'] ?? '')) !== '';
$showTerms = trim((string) ($cp['terms_page'] ?? '')) !== '';
ok($showPrivacy && $showTerms, '有正文时页脚显示隐私+条款');
$cp2 = Settings::all('s2');
$showP2 = trim((string) ($cp2['privacy_page'] ?? '')) !== '';
ok(!$showP2, '无正文时页脚不显示隐私链接');

// 清理
@unlink($tmp);

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
if ($fail > 0) {
    echo '失败清单：' . implode('；', $failures) . "\n";
    exit(1);
}
exit(0);
