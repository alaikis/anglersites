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
