<?php
/** 内容模型创建详情页测试（静态/源码级）：php tests/collections_flow_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}
$index = (string) file_get_contents($root . '/public/index.php');
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$list = (string) file_get_contents($root . '/views/pages/collections.php');

$pNew = strpos($index, '/collections/new');
$pId = strpos($index, '/collections/{id}');
ok('注册 GET /collections/new 路由', $pNew !== false);
ok('/collections/new 在 /collections/{id} 之前（避免被当成 id）', $pNew !== false && $pId !== false && $pNew < $pId);
ok('Admin::collectionNew 存在', str_contains($admin, 'function collectionNew'));
ok('存在创建详情视图 collection_new.php', is_file($root . '/views/pages/collection_new.php'));
ok('创建视图复用字段编辑器 field_editor', str_contains((string) file_get_contents($root . '/views/pages/collection_new.php'), 'partial/field_editor'));

ok('collectionCreate 捕获创建结果', str_contains($admin, '$created = Collections::create'));
ok('创建成功后跳转到详情页', str_contains($admin, "'/collections/' . rawurlencode((string) \$created['id'])"));
ok('列表页提供“新建模型”入口跳转创建页', str_contains($list, '/collections/new'));
ok('列表页默认为模型列表（不再内联创建表单）', !str_contains($list, '<h2>新建集合</h2>'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
