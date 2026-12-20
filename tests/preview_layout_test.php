<?php
/** 预览错乱根治测试（自由布局高度 / CSS 作用域 / 受控预览 / 草稿预览）：php tests/preview_layout_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  " . $d : '') . "\n");
}

$renderer = (string) file_get_contents($root . '/app/ElementRenderer.php');
$blocks   = (string) file_get_contents($root . '/app/Blocks.php');
$ps       = (string) file_get_contents($root . '/app/Controllers/PublicSite.php');
$admin    = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$js       = (string) file_get_contents($root . '/public/assets/elementor.js');

/* 1. 自由布局高度下限提高（长内容不再溢出重叠） */
ok('FREE_BLOCK_MIN_H 下限 >= 240', (int) (preg_match('/FREE_BLOCK_MIN_H\s*=\s*(\d+)/', $blocks, $m) ? $m[1] : 0) >= 240);

/* 2. 编辑器画布 CSS 作用域：不再注入未限定 :root，与视图 scoped CSS 合一 */
ok('renderer 编辑器模式把 token CSS 限定到 .el-canvas-surface', str_contains($renderer, "CssScope::scope(\$tokensCss, '.el-canvas-surface')"));
ok('renderer 编辑器响应式 CSS 也挂到画布作用域', str_contains($renderer, "'.el-canvas-surface '"));

/* 3. 画布刷新后自动实测自由布局容器高度（客户端兜底，所见即所得） */
ok('elementor.js 有 autoSizeFreeLayout 客户端测高', str_contains($js, 'function autoSizeFreeLayout'));
ok('autoSizeFreeLayout 在画布刷新后被调用', str_contains($js, 'autoSizeFreeLayout();'));

/* 4. 条目编辑器预览走受控 /preview/{site} + 草稿态 */
ok('entryBlocks 预览用 /preview/ 受控路由', str_contains($admin, "\$previewPath = '/preview/' . rawurlencode"));
ok('entryBlocks 预览带 entry_preview 草稿参数', str_contains($admin, "entry_preview="));
ok('PublicSite 支持 entry_preview 草稿预览', str_contains($ps, "entry_preview") && str_contains($ps, 'self::$previewBuild'));
ok('PublicSite preview 标志经静态位传递到 build()', str_contains($ps, 'self::$previewBuild = true'));
ok('PublicSite build 后复位 preview 标志防跨请求泄漏', str_contains($ps, 'self::$previewBuild = false;'));

/* 5. 草稿态优先：draft 有改动时覆盖 data */
ok('entry_preview 草稿态优先读取 draft 数据', str_contains($ps, 'json_encode($draftData) !== json_encode($pubData)'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
