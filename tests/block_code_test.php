<?php
/**
 * 自定义 HTML 块：源码 / 自定义 JS / 原样输出
 * php tests/block_code_test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
foreach (glob($root . '/app/*.php') as $f) {
    require_once $f;
}

$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' | ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}

$def = Blocks::def('html');
ok('HTML 块有 js 字段', $def !== null && in_array('js', array_column($def['fields'], 'key'), true));
ok('HTML 块有 allow_raw 开关', $def !== null && in_array('allow_raw', array_column($def['fields'], 'key'), true));
$jsField = null;
foreach ($def['fields'] as $f) { if ((string) $f['key'] === 'js') { $jsField = $f; } }
ok('js 字段是 code 类型', $jsField !== null && (string) $jsField['type'] === 'code');

/* 默认：HTML 走白名单，js 原样保留 */
$p = Blocks::cleanPayload([
    'type' => 'html',
    'html' => '<p onclick="evil()">A</p><script>evil()</script>',
    'js' => 'console.log("a<b");',
    'allow_raw' => false,
], 'html');
ok('默认净化掉内联事件', !str_contains((string) $p['html'], 'onclick'));
ok('默认净化掉 script 标签', !str_contains((string) $p['html'], '<script'));
ok('JS 原样保留（不过白名单）', (string) $p['js'] === 'console.log("a<b");', 'js=' . (string) ($p['js'] ?? ''));

/* 勾选原样输出：HTML 不再净化 */
$p2 = Blocks::cleanPayload([
    'type' => 'html',
    'html' => '<style>.x{color:red}</style><p onclick="evil()">A</p>',
    'allow_raw' => true,
], 'html');
ok('原样输出保留 style', str_contains((string) $p2['html'], '<style>'));
ok('原样输出保留内联事件', str_contains((string) $p2['html'], 'onclick'));

/* 渲染：html + 自定义 JS（IIFE） */
$html = Blocks::renderBlock([
    'id' => 'b1', 'type' => 'html', 'data' => ['html' => '<p>源码</p>', 'js' => 'window.__x = 1;'],
], []);
ok('渲染 HTML 源码', str_contains($html, '<p>源码</p>'));
ok('渲染自定义 JS', str_contains($html, '<script>') && str_contains($html, 'window.__x = 1;'));
ok('JS 包在 IIFE 里', str_contains($html, '(function(){') && str_contains($html, '})();'));

/* 没有 js 时不插 script */
$html2 = Blocks::renderBlock(['id' => 'b2', 'type' => 'html', 'data' => ['html' => '<p>only</p>']], []);
ok('无 JS 时不插 script', !str_contains($html2, '<script'));

/* 编辑器配置里带出这些字段 */
$cfg = ['fields' => Blocks::defs()['html']['fields']];
$keys = array_column($cfg['fields'], 'key');
ok('编辑器配置含 js/allow_raw', in_array('js', $keys, true) && in_array('allow_raw', $keys, true));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
