<?php
/** 快照式分身测试：php tests/variant_snapshot_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Render', 'Conditions', 'Variants', 'Blocks'] as $f) { require_once $root . '/app/' . $f . '.php'; }
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$entry = ['data' => ['title' => 'orig', 'body' => 'B', 'excerpt' => 'E']];

// legacy 差异覆盖
$legacy = ['payload_json' => json_encode(['title' => 'X'])];
$r = Variants::apply($entry, $legacy);
ok('legacy 覆盖 title', ($r['data']['title'] ?? '') === 'X');
ok('legacy 未改字段保留原文', ($r['data']['body'] ?? '') === 'B');

// 快照整份替换
$snap = ['payload_json' => json_encode(['__mode' => 'snapshot', 'data' => ['title' => 'S', 'body' => 'SB', 'excerpt' => 'SE'], 'inherit' => []])];
$r2 = Variants::apply($entry, $snap);
ok('快照整份替换 title', ($r2['data']['title'] ?? '') === 'S');
ok('快照整份替换 body', ($r2['data']['body'] ?? '') === 'SB');
ok('快照整份替换 excerpt', ($r2['data']['excerpt'] ?? '') === 'SE');

// 快照 + 继承字段取原文
$snapInh = ['payload_json' => json_encode(['__mode' => 'snapshot', 'data' => ['title' => 'S', 'body' => 'SB'], 'inherit' => ['body']])];
$r3 = Variants::apply($entry, $snapInh);
ok('快照 title 用快照', ($r3['data']['title'] ?? '') === 'S');
ok('快照 inherit 字段 body 取原文', ($r3['data']['body'] ?? '') === 'B');
ok('命中标注 _variant', isset($r3['_variant']));

// null 变体不变
$r4 = Variants::apply($entry, null);
ok('无变体不变', ($r4['data']['title'] ?? '') === 'orig');

// 块快照源码支持
$blocksSrc = (string) file_get_contents($root . '/app/Blocks.php');
ok('Blocks::applyVariant 支持快照分支', str_contains($blocksSrc, "=== 'snapshot'") && str_contains($blocksSrc, 'inherit'));
// entry_variants 快照表单 + inherit
$view = (string) file_get_contents($root . '/views/pages/entry_variants.php');
ok('变体表单含 inherit 勾选', str_contains($view, 'inherit['));
// Admin 保存构造 __mode snapshot
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
ok('Admin 保存构造快照 payload', str_contains($admin, "'__mode' => 'snapshot'"));
$eb = (string) file_get_contents($root . '/public/assets/elementor.js');
$ev = (string) file_get_contents($root . '/views/pages/entry_variants.php');
ok('块变体保存支持快照 checkbox', str_contains($admin, 'snapshot') && str_contains($eb, '/blocks/variants/save'));
ok('组件版本术语', str_contains($eb, '变体') && str_contains($eb, 'el-variant-modal'));
ok('入口版本预览链接', str_contains($ev, '预览前台'));
$idx = (string) file_get_contents($root . '/public/index.php');
ok('块版本编辑路由', str_contains($idx, 'blockVariantEdit'));
ok('Admin 块版本编辑控制器', str_contains($admin, 'function blockVariantEdit(') && str_contains($admin, 'function blockVariantEditSave('));
ok('块版本编辑视图存在', is_file($root . '/views/pages/block_variant_edit.php'));
ok('入口版本内嵌预览', str_contains($ev, '内嵌预览'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
