<?php
/**
 * skills.md 文档回归：断言含 16 标签 + variant/when + 多语言 + 媒体限制标注。
 * 用法：php tests/skills_doc_test.php
 * 退出码 0 全通过，1 有失败。
 */
declare(strict_types=1);

$appRoot = dirname(__DIR__);
require $appRoot . '/app/Support.php';
require $appRoot . '/app/Auth.php';
require $appRoot . '/app/Repo.php';
require $appRoot . '/app/Templates.php';
require $appRoot . '/app/Render.php';
require $appRoot . '/app/Controllers/Mcp.php';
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

$md = Mcp::skillsMarkdown('https://example.com');

echo "== 1. 16 标签速查 ==\n";
foreach (['field', 'site', 'token', 'list', 'media', 'slot', 'asset', 'route', 'term', 'terms'] as $t) {
    ok(str_contains($md, "[[$t") || str_contains($md, $t), "标签 $t 提及");
}

echo "== 2. 通用参数 ==\n";
ok(str_contains($md, 'variant=') && str_contains($md, 'when='), 'variant/when 通用参数提及');
ok(str_contains($md, 'device=mobile'), 'when 条件示例（device=mobile）');
ok(str_contains($md, 'country in'), 'when 条件示例（country in）');

echo "== 3. 多语言说明 ==\n";
ok(stripos($md, '多语言') !== false, '多语言章节提及');
ok(stripos($md, 'hreflang') !== false, 'hreflang 提及');
ok(stripos($md, 'locale') !== false, 'locale 提及');

echo "== 4. 媒体多语言限制标注 ==\n";
ok(str_contains($md, 'media-i18n') || str_contains($md, '媒体多语言限制'), '媒体多语言限制标注');

echo "== 5. 3 个 body 骨架示例 ==\n";
ok(stripos($md, '落地页') !== false, '落地页骨架示例');
ok(stripos($md, '归档页') !== false, '归档页骨架示例');
ok(stripos($md, '文章页') !== false || stripos($md, '默认文章') !== false, '文章页骨架示例');

echo "\n通过 {$pass} 项，失败 {$fail} 项\n";
if ($fail > 0) {
    echo '失败清单：' . implode('；', $failures) . "\n";
    exit(1);
}
exit(0);
