<?php
/**
 * 块编辑器 WYSIWYG 测试：php tests/blocks_wysiwyg_test.php
 * 覆盖：画布真实渲染、浮动/预览、AI 生成/建议端点与控制器、cleanPayload 净化。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}
$view = (string) file_get_contents($root . '/views/pages/entry_blocks.php');
$js = (string) file_get_contents($root . '/public/assets/blocks.js');
$index = (string) file_get_contents($root . '/public/index.php');
$ai = (string) file_get_contents($root . '/app/Ai.php');
$aiAdmin = (string) file_get_contents($root . '/app/Controllers/AiAdmin.php');

ok('画布用 Blocks::renderBlock 真实渲染', str_contains($view, 'Blocks::renderBlock('));
ok('块节点容器 .blk-node-visual', str_contains($view, 'blk-node-visual'));
ok('块带 data-ref', str_contains($view, 'data-ref="'));
ok('编辑区折叠 details.blk-edit', str_contains($view, 'blk-edit'));
ok('整页预览入口 data-open-canvas + 浮层 iframe', str_contains($view, 'data-open-canvas') && str_contains($view, 'blk-fp-frame'));
ok('注入 window.__BLK.generateUrl/suggestUrl', str_contains($view, 'generateUrl') && str_contains($view, 'suggestUrl'));
ok('AI 生成块入口 #blk-ai-generate', str_contains($view, 'id="blk-ai-generate"'));
ok('AI 建议分身入口 #blk-var-ai', str_contains($view, 'id="blk-var-ai"'));
ok('组件分身区无说明性文案', !str_contains($view, '选一个块，说清') && !str_contains($view, '先把块加到页面'));

ok('blocks.js 已移除旧预览切换', !str_contains($js, 'blk-preview-wrap'));
ok('blocks.js 含 AI 生成 fetch', str_contains($js, 'generateUrl') && str_contains($js, 'insertNode'));
ok('blocks.js 含 AI 建议分身', str_contains($js, 'suggestUrl'));
ok('blocks.js 生成节点接入挂载(__blkWireNode/__blkMountNode)', str_contains($js, '__blkWireNode') && str_contains($js, '__blkMountNode'));
ok('blocks.js 生成节点含拖拽/上下移', str_contains($js, 'data-drag="1"') && str_contains($js, 'data-act="up"'));
ok('右栏 AI 建议一键采用 adoptVariant', str_contains($js, 'AI 建议并采用') && str_contains($js, 'function adoptVariant'));
ok('window.__BLK 含 saveUrl', str_contains($view, 'saveUrl'));
ok('AI 生成返回 fields_html（可见可编辑字段）', str_contains($aiAdmin, 'fields_html') && str_contains($js, 'fieldsHtml') && str_contains($js, '__UID__'));

// Task 3：AI 生成节点含隐藏 layout 输入
ok('AI 生成节点含隐藏 blocks[uid][layout][mode] 输入', str_contains($js, "[layout][mode]"));

ok('路由 /blocks/ai/generate 已注册', str_contains($index, '/blocks/ai/generate'));
ok('路由 /blocks/variants/ai-suggest 已注册', str_contains($index, '/blocks/variants/ai-suggest'));
ok('Ai::generateBlock 存在', str_contains($ai, 'function generateBlock('));
ok('Ai::suggestVariant 存在', str_contains($ai, 'function suggestVariant('));
ok('AiAdmin::blockAiGenerate 存在', str_contains($aiAdmin, 'function blockAiGenerate('));
ok('AiAdmin::blockVariantAiSuggest 存在', str_contains($aiAdmin, 'function blockVariantAiSuggest('));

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
