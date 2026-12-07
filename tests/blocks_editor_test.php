<?php
/**
 * 块编辑器交互升级测试（静态/源码级）：php tests/blocks_editor_test.php
 * 断言：右栏容器、拖拽手柄与脚本、右栏镜像同步、画布内分身只读命中端点（无写）。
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
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$index = (string) file_get_contents($root . '/public/index.php');

ok('三栏右栏容器 #blk-props 存在', str_contains($view, 'id="blk-props"'));
ok('块含拖拽手柄 data-drag', str_contains($view, 'data-drag="1"'));
ok('向 JS 注入 window.__BLK.variants', str_contains($view, 'window.__BLK'));
ok('blocks.js 含拖拽事件 dragstart/dragover/drop', str_contains($js, 'dragstart') && str_contains($js, 'dragover') && str_contains($js, "'drop'"));
ok('blocks.js 拖拽用 insertBefore 重排', str_contains($js, 'insertBefore'));
ok('blocks.js 含右栏镜像同步（input 回写）', str_contains($js, 'blk-props-body') && str_contains($js, "addEventListener('input'"));
ok('blocks.js 渲染画布内分身命中状态', str_contains($js, 'matched') && str_contains($js, '命中'));
$css = (string) file_get_contents($root . '/public/assets/app.css');

// Task 3：沉浸画布（缩放/平移/自由拖放/布局标签）
ok('画布包缩放视口 .blk-canvas-viewport', str_contains($view, '.blk-canvas-viewport'));
ok('画布缩放承载层 .blk-canvas-surface', str_contains($view, '.blk-canvas-surface'));
ok('画布工具条含缩放按钮 [data-zoom-in]', str_contains($view, '[data-zoom-in]'));
ok('画布工具条含缩小按钮 [data-zoom-out]', str_contains($view, '[data-zoom-out]'));
ok('画布工具条含 堆叠/自由 模式切换 [data-mode-toggle]', str_contains($view, '[data-mode-toggle]') && str_contains($view, '堆叠') && str_contains($view, '自由'));
ok('每块含隐藏 blocks[uid][layout][mode] 输入', str_contains($view, '[layout][mode]'));
ok('每块含隐藏 blocks[uid][layout][x] 输入', str_contains($view, '[layout][x]'));
ok('每块含隐藏 blocks[uid][layout][y] 输入', str_contains($view, '[layout][y]'));
ok('每块含隐藏 blocks[uid][layout][w] 输入', str_contains($view, '[layout][w]'));
ok('每块含隐藏 blocks[uid][layout][h] 输入', str_contains($view, '[layout][h]'));
ok('每块含隐藏 blocks[uid][layout][z] 输入', str_contains($view, '[layout][z]'));
ok('blocks.js 含缩放逻辑 transform: scale', str_contains($js, 'transform: scale'));
ok('blocks.js 含缩放按钮绑定 data-zoom-in', str_contains($js, "data-zoom-in"));
ok('blocks.js 含 Ctrl+滚轮缩放 wheel 处理', str_contains($js, "'wheel'") && str_contains($js, 'ctrlKey'));
ok('blocks.js 含平移空格/中键 pan 逻辑', str_contains($js, 'space') && str_contains($js, "'auxclick'") || (str_contains($js, 'spacePan') && str_contains($js, 'button === 1')));
ok('blocks.js 自由拖放 pointer 事件写 layout', str_contains($js, "'pointerdown'") && str_contains($js, "'pointermove'") && str_contains($js, "'pointerup'") && str_contains($js, '[layout][x]'));
ok('blocks.js 设计单位换算（1200 基线 / zoom）', str_contains($js, '1200') && str_contains($js, 'zoom'));
ok('blocks.js 含 8 单位网格吸附', str_contains($js, '8') && str_contains($js, 'Math.round'));
ok('blocks.js 模式切换写全部块 layout mode', str_contains($js, "data-mode-toggle") && str_contains($js, '[layout][mode]'));
ok('blocks.js 属性面板含 布局 标签（x/y/w/h/z 数字 + mode）', str_contains($js, '布局') && str_contains($js, 'blk-props-layout'));
ok('app.css 含 .blk-canvas-viewport 样式', str_contains($css, '.blk-canvas-viewport'));
ok('app.css 含 .blk-canvas-surface 样式', str_contains($css, '.blk-canvas-surface'));
ok('app.css 含自由块拖放高亮 .blk-item.is-free-dragging', str_contains($css, '.is-free-dragging'));
ok('app.css 含画布工具条样式 .blk-canvas-toolbar', str_contains($css, '.blk-canvas-toolbar'));
ok('app.css 含平移光标 .blk-canvas-viewport.is-panning', str_contains($css, '.is-panning'));

// blockVarPreview 只读：方法体不含写操作
$start = strpos($admin, 'function blockVarPreview');
$start = $start !== false ? $start : -1;
$body = '';
if ($start >= 0) {
    $next = strpos($admin, 'public static function', $start + 10);
    $body = $next !== false ? substr($admin, $start, $next - $start) : substr($admin, $start);
}
ok('Admin::blockVarPreview 存在', $start >= 0);
ok('blockVarPreview 用 Conditions::matches 判定命中', str_contains($body, 'Conditions::matches'));
ok('blockVarPreview 只读（无 Audit::log/无 Db::insert/update）', $start >= 0 && !preg_match('/Audit::log|Db::insert|Db::update|->bump\(/', $body));
ok('预览路由已注册（GET /blocks/variants/preview）', str_contains($index, "/blocks/variants/preview'"));
ok('预览端点 body 走 blockVarPreview', str_contains($index, "'blockVarPreview'"));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
