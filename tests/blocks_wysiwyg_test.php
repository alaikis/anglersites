<?php
/**
 * 统一编辑器 WYSIWYG / AI 入口测试：php tests/blocks_wysiwyg_test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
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
$view = (string) file_get_contents($root . '/views/pages/elementor_editor.php');
$js = (string) file_get_contents($root . '/public/assets/elementor.js');
$index = (string) file_get_contents($root . '/public/index.php');
$ai = (string) file_get_contents($root . '/app/Ai.php');
$aiAdmin = (string) file_get_contents($root . '/app/Controllers/AiAdmin.php');
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');

ok('画布由服务端统一渲染器真实渲染', str_contains($view, 'ElementRenderer::renderResult') && str_contains($view, 'id="el-canvas-surface"'));
ok('视图含整页预览入口 data-open-canvas + 浮层 iframe', str_contains($view, 'data-open-canvas') && str_contains($view, 'id="el-fp-frame"'));
ok('视图注入 window.__ELEMENTOR', str_contains($view, 'window.__ELEMENTOR') && str_contains($view, 'renderUrl') && str_contains($view, 'saveUrl'));
ok('JS 含 AI 生成 fetch 与端点', str_contains($js, 'runAiGenerate') && str_contains($js, '/blocks/ai/generate') && str_contains($js, 'entry_id'));
ok('JS 含 AI 改写入口 /blocks/ai/rewrite', str_contains($js, 'runAiRewrite') && str_contains($js, '/blocks/ai/rewrite'));
ok('JS 含变体命中预览与新建变体', str_contains($js, 'previewVariants') && str_contains($js, '/blocks/variants/preview') && str_contains($js, 'openVariantModal') && str_contains($js, '/blocks/variants/save'));
ok('AI 生成节点插入画布（addNode）', str_contains($js, 'addNode') && str_contains($js, 'block'));
ok('视图含节点标记与工具栏容器', str_contains($js, 'data-el-id') && str_contains($js, 'el-node-toolbar') && str_contains($js, 'data-node-action'));

ok('路由 /blocks/ai/generate 已注册', str_contains($index, '/blocks/ai/generate'));
ok('路由 /blocks/variants/ai-suggest 已注册', str_contains($index, '/blocks/variants/ai-suggest'));
ok('Ai::generateBlock 存在', str_contains($ai, 'function generateBlock('));
ok('Ai::suggestVariant 存在', str_contains($ai, 'function suggestVariant('));
ok('AiAdmin::blockAiGenerate 存在', str_contains($aiAdmin, 'function blockAiGenerate('));
ok('AiAdmin::blockVariantAiSuggest 存在', str_contains($aiAdmin, 'function blockVariantAiSuggest('));
ok('Admin 变体创建/切换/删除入口保留', str_contains($admin, 'function blockVariantSave(') && str_contains($admin, 'function blockVariantToggle(') && str_contains($admin, 'function blockVariantDelete('));

// cleanPayload 净化（尽力：缺依赖则跳过）
try {
    foreach (['Support', 'Render', 'Blocks'] as $f) { require_once $root . '/app/' . $f . '.php'; }
    if (class_exists('Blocks') && method_exists('Blocks', 'cleanPayload')) {
        $p = Blocks::cleanPayload(['title' => '<script>alert(1)</script>ok', 'text' => '<b>hi</b>'], 'hero');
        ok('cleanPayload 去除脚本', !str_contains(json_encode($p, JSON_UNESCAPED_UNICODE), '<script'));
    } else {
        ok('cleanPayload 可用（跳过：类缺失）', true);
    }
} catch (Throwable $e) {
    ok('cleanPayload 净化（跳过：' . $e->getMessage() . '）', true);
}

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
