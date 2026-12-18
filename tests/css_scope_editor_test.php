<?php
/** 编辑器画布真实样式（站点模板 CSS 作用域注入）测试：php tests/css_scope_editor_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
require_once $root . '/app/Support.php';
require_once $root . '/app/CssScope.php';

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

$css = <<<'CSS'
/* theme custom css */
:root{--h5-cream:#faf4ea;--t-accent:#ff5a36}
html{scroll-behavior:smooth}
html,body{background:var(--h5-cream);color:#14110f}
body{font-family:Inter,sans-serif;font-size:16px}
.h5l-hero{padding:72px 0;background:var(--h5-cream)}
.h5l-title{font-size:56px;line-height:1.05}
a:hover{color:var(--h5-cream)}
@font-face{font-family:Inter;src:url("/f.woff2")}
@keyframes fade{from{opacity:0}to{opacity:1}}
@media (max-width: 720px){
  .h5l-hero{padding:32px 12px}
  html,body{font-size:15px}
  .h5l-title{font-size:32px}
}
CSS;

$scoped = CssScope::scope($css, '.el-canvas-surface');
ok('限定作用域返回非空 CSS', $scoped !== '');
ok(':root 变量映射到画布作用域', str_contains($scoped, '.el-canvas-surface{--h5-cream:#faf4ea;--t-accent:#ff5a36}'));
ok('html/body 背景字体映射到画布作用域', str_contains($scoped, '.el-canvas-surface{background:var(--h5-cream);color:#14110f}') && str_contains($scoped, '.el-canvas-surface{font-family:Inter,sans-serif;font-size:16px}'));
ok('主题组件选择器加作用域前缀', str_contains($scoped, '.el-canvas-surface .h5l-hero{padding:72px 0;background:var(--h5-cream)}') && str_contains($scoped, '.el-canvas-surface .h5l-title{font-size:56px;line-height:1.05}'));
ok('伪类/链接选择器加作用域前缀', str_contains($scoped, '.el-canvas-surface a:hover{color:var(--h5-cream)}'));
ok('不产生重复作用域嵌套', !str_contains($scoped, '.el-canvas-surface .el-canvas-surface') && !str_contains($scoped, '.el-canvas-surface{,'));
ok('@media 内部规则也作用域化', str_contains($scoped, '@media (max-width: 720px)') && str_contains($scoped, '{.el-canvas-surface .h5l-hero{padding:32px 12px}') && str_contains($scoped, '.el-canvas-surface{font-size:15px}'));
ok('@font-face 与 @keyframes 保持原样', str_contains($scoped, '@font-face{font-family:Inter;src:url("/f.woff2")}') && str_contains($scoped, '@keyframes fade{from{opacity:0}to{opacity:1}}'));
ok('CSS 注释被清理', !str_contains($scoped, '/* theme custom css */'));
ok('空输入返回空串', CssScope::scope('', '.el-canvas-surface') === '');

// 视图/入口接线断言：编辑器渲染时把当前站点生效模板 CSS + design tokens 作用域注入画布
$view = (string) file_get_contents($root . '/views/pages/elementor_editor.php');
$index = (string) file_get_contents($root . '/public/index.php');
ok('编辑器视图注入画布主题 CSS 与 tokens', str_contains($view, "Templates::active(\$siteId)") && str_contains($view, "DesignTokens::css(\$tokens)") && str_contains($view, "CssScope::scope(\$rawThemeCss, '.el-canvas-surface')") && str_contains($view, 'id="el-canvas-theme-css"'));
ok('入口加载 CssScope 工具', str_contains($index, "require_once \$root . '/app/CssScope.php'"));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
