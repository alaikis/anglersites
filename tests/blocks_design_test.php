<?php
/** 统一文档样式/渲染与编辑器控件测试：php tests/blocks_design_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Render', 'Blocks'] as $f) { require_once $root . '/app/' . $f . '.php'; }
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

// cleanStyle 白名单
$s = Blocks::cleanStyle(['bg' => '#FFF', 'color' => 'red', 'font_size' => 999, 'padding' => 10, 'align' => 'center', 'evil' => 'x']);
ok('cleanStyle 保留合法背景色', ($s['bg'] ?? '') === '#fff');
ok('cleanStyle 拒绝非法颜色(red)', !isset($s['color']));
ok('cleanStyle 越界字号被裁剪到 72', ($s['font_size'] ?? 0) === 72);
ok('cleanStyle 保留 padding', ($s['padding'] ?? -1) === 10);
ok('cleanStyle 保留 align', ($s['align'] ?? '') === 'center');
ok('cleanStyle 丢弃未知键', !isset($s['evil']));

// styleToCss 受控输出
$css = Blocks::styleToCss(['bg' => '#00ff00', 'font_size' => 20, 'align' => 'center']);
ok('styleToCss 含背景色', str_contains($css, 'background-color:#00ff00'));
ok('styleToCss 含字号 px', str_contains($css, 'font-size:20px'));
ok('styleToCss 含对齐', str_contains($css, 'text-align:center'));
$css2 = Blocks::styleToCss(['bg' => '"><script>alert(1)</script>']);
ok('styleToCss 不输出注入串', !str_contains($css2, '<script') && !str_contains($css2, 'background-color:">'));

// normalizeDocument 保留/净化
$doc = Blocks::normalizeDocument([
    ['id' => 'abcd1234', 'type' => 'heading', 'data' => ['text' => 'Hi'], 'style' => ['bg' => '#ff0000', 'font_size' => 99, 'color' => 'bad']],
]);
$st = $doc[0]['style'] ?? null;
ok('normalizeDocument 保留块 style', is_array($st));
ok('normalizeDocument 保留 bg', ($st['bg'] ?? '') === '#ff0000');
ok('normalizeDocument 裁剪字号', ($st['font_size'] ?? 0) === 72);
ok('normalizeDocument 丢弃非法 color', !isset($st['color']));

// renderDocument 包裹应用
$html = Blocks::renderDocument([
    ['id' => 'abcd5678', 'type' => 'heading', 'data' => ['text' => 'Hi'], 'style' => ['bg' => '#00ff00', 'align' => 'center']],
], []);
ok('renderDocument 包裹 .blk-wrap', str_contains($html, 'blk-wrap'));
ok('renderDocument 应用 style(背景)', str_contains($html, 'background-color:#00ff00'));
ok('renderDocument 含文本', str_contains($html, 'Hi'));

// 源码断言（统一编辑器视图/前端）
$view = (string) file_get_contents($root . '/views/pages/elementor_editor.php');
$js = (string) file_get_contents($root . '/public/assets/elementor.js');
$cssFile = (string) file_get_contents($root . '/public/assets/elementor.css');
ok('视图含 Content/Style/Advanced 页签', str_contains($view, 'data-el-tab="content"') && str_contains($view, 'data-el-tab="style"') && str_contains($view, 'data-el-tab="advanced"'));
ok('视图含全局样式令牌面板', str_contains($view, 'id="el-tokens-panel"') && str_contains($view, 'data-el-tab="tokens"'));
ok('视图含整页预览浮层 #el-fp', str_contains($view, 'id="el-fp"') && str_contains($view, 'id="el-fp-frame"'));
ok('JS 设计样式控件由 styleSlots 驱动', str_contains($js, 'styleSlots') && str_contains($js, 'renderStylePane'));
ok('JS 响应式写 responsive.tablet/mobile', str_contains($js, 'responsive') && str_contains($js, 'tablet') && str_contains($js, 'mobile'));
ok('Blocks 含 cleanStyle/styleToCss', str_contains((string) file_get_contents($root . '/app/Blocks.php'), 'function cleanStyle') && str_contains((string) file_get_contents($root . '/app/Blocks.php'), 'function styleToCss'));
ok('CSS 已移除旧预览规则', !str_contains($cssFile, '.blk-preview-wrap'));
ok('CSS 含响应式画布宽度（平板/手机）', str_contains($cssFile, '.el-canvas-surface[data-device="tablet"]') && str_contains($cssFile, '.el-canvas-surface[data-device="mobile"]'));
ok('JS 含全屏切换与退出', str_contains($js, 'toggleFullscreen') && str_contains($cssFile, '.is-fullscreen'));
ok('JS 含缩放/设备切换/放置指示', str_contains($js, 'setZoom') && str_contains($js, 'applyDevice') && str_contains($js, 'is-drop-before'));
ok('JS/CSS 颜色控件为下拉选择器（色块 + 预设色 + 自定义）', str_contains($js, 'renderColorDropdown') && str_contains($js, "fieldType === 'color'") && str_contains($js, 'data-color-option') && str_contains($js, 'data-color-custom') && str_contains($cssFile, '.el-color-menu') && str_contains($cssFile, '.el-color-swatch'));
// 组件面板：Wix 式图标磁贴 + 悬浮文字提示 + 结构导航小图标 + 布局美化
$missingIcons = [];
foreach (Blocks::defs() as $type => $def) {
    $ic = (string) ($def['icon'] ?? $type);
    if (!str_contains($js, '    ' . $ic . ": '")) { $missingIcons[] = $ic; }
}
ok('JS 图标库覆盖全部组件图标', $missingIcons === [], implode(',', $missingIcons));
ok('组件面板为图标磁贴（文字隐藏 + 悬浮 tooltip）', str_contains($js, 'WIDGET_ICON_PATHS') && str_contains($js, 'widgetCardHtml') && str_contains($js, 'data-tip-title') && str_contains($js, 'data-tip-desc') && str_contains($js, 'bindWidgetTooltips') && str_contains($cssFile, '.el-widget-tip') && str_contains($cssFile, '.el-widget-icon svg'));
ok('组件文字仅作可访问/搜索保留（sr-only 隐藏）', str_contains($js, "class=\"el-widget-label\"") && str_contains($cssFile, 'clip: rect(0 0 0 0)'));
ok('结构导航含图标 + 编辑器布局美化（3 列磁贴/画布/检查器）', str_contains($js, 'el-nav-ico') && str_contains($cssFile, 'grid-template-columns: repeat(3, minmax(0, 1fr))') && str_contains($cssFile, '编辑器视觉升级') && str_contains($cssFile, 'backdrop-filter'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
