<?php
/** 块编辑器 Design 模式测试：php tests/blocks_design_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Render', 'Blocks'] as $f) { require_once $root . '/app/' . $f . '.php'; }
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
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

// 源码断言（视图/前端）
$view = (string) file_get_contents($root . '/views/pages/entry_blocks.php');
$js = (string) file_get_contents($root . '/public/assets/blocks.js');
ok('视图含统一页面头 .page-head', str_contains($view, 'page-head'));
ok('视图含整页浮层 #blk-fp', str_contains($view, 'id="blk-fp"') && str_contains($view, 'blk-fp-frame'));
ok('视图含隐藏 style 输入', str_contains($view, '[style]['));
ok('视图画布节点应用 styleToCss', str_contains($view, 'Blocks::styleToCss'));
ok('blocks.js 含设计面板控件(cssStr/设计)', str_contains($js, 'function cssStr') && str_contains($js, "'设计'"));
ok('Blocks 含 cleanStyle/styleToCss', str_contains((string) file_get_contents($root . '/app/Blocks.php'), 'function cleanStyle') && str_contains((string) file_get_contents($root . '/app/Blocks.php'), 'function styleToCss'));

$css = (string) file_get_contents($root . '/public/assets/app.css');
ok('CSS 已移除旧预览规则', !str_contains($css, '.blk-preview-wrap'));
ok('CSS 已移除沉浸规则', !str_contains($css, 'blk-immersive'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
