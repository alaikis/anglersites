<?php
/** 统一编辑器交互升级测试（静态/源码级）：php tests/blocks_editor_test.php */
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
$css = (string) file_get_contents($root . '/public/assets/elementor.css');
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$index = (string) file_get_contents($root . '/public/index.php');

ok('三栏壳：左面板/画布/右栏检查器', str_contains($view, 'id="el-panel-left"') && str_contains($view, 'id="el-canvas"') && str_contains($view, 'id="el-inspector"'));
ok('节点拖拽：dragstart/dragover/drop 与放置指示', str_contains($js, 'dragstart') && str_contains($js, 'dragover') && str_contains($js, 'drop') && str_contains($js, 'is-drop-before') && str_contains($js, 'is-drop-target'));
ok('属性镜像同步：检查器 input/change 回写 state', str_contains($js, 'onInspectorValue') && str_contains($js, "addEventListener('input'") && str_contains($js, 'data-el-prop'));
ok('画布内变体命中状态与预览', str_contains($js, 'previewVariants') && str_contains($js, '/blocks/variants/preview') && str_contains($js, 'matched'));
ok('缩放/平移/全屏/设备切换', str_contains($js, 'setZoom') && str_contains($js, 'toggleFullscreen') && str_contains($js, 'applyDevice') && str_contains($css, '.is-fullscreen'));
ok('区块交互与导航器', str_contains($js, 'renderStructurePanel') && str_contains($js, 'el-nav-item') && str_contains($js, 'data-nav-action'));
ok('自由画布/布局字段编辑', str_contains($js, 'layout') && str_contains($css, '.el-node'));
ok('CSS 含选中/拖拽/浮层样式', str_contains($css, '.is-selected') && str_contains($css, '.is-drop-before') && str_contains($css, '.el-node-toolbar'));

// blockVarPreview 只读：方法体不含写操作
$start = strpos($admin, 'function blockVarPreview');
$body = '';
if ($start !== false) {
    $next = strpos($admin, 'public static function', $start + 10);
    $body = $next !== false ? substr($admin, $start, $next - $start) : substr($admin, $start);
}
ok('Admin::blockVarPreview 存在', $start !== false);
ok('blockVarPreview 用 Conditions::matches 判定命中', str_contains($body, 'Conditions::matches'));
ok('blockVarPreview 只读（无 Audit::log/无 Db::insert/update）', $start !== false && !preg_match('/Audit::log|Db::insert|Db::update|->bump\(/', $body));
ok('预览路由已注册（GET /blocks/variants/preview）', str_contains($index, "/blocks/variants/preview'"));
ok('预览端点 body 走 blockVarPreview', str_contains($index, "'blockVarPreview'"));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
