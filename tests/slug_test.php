<?php
/** slug 规则测试：php tests/slug_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
require_once $root . '/app/Support.php';
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$a = Str::slugOf('Hello World!', '-', true, 80);
ok('默认：小写+连字符+去符号', $a === 'hello-world', $a);

$b = Str::slugOf('A B C', '_', true, 80);
ok('下划线分隔', $b === 'a_b_c', $b);

$c = Str::slugOf('ABCDEFGHIJ', '-', true, 5);
ok('最大长度裁剪', $c === 'abcde', $c);

$d = Str::slugOf('ABC Def', '-', false, 80);
ok('保留大小写', $d === 'ABC-Def', $d);

$e = Str::slugOf('  中文 标题  ', '-', true, 80);
ok('中文转写后为合法 slug（无空格）', strpos($e, ' ') === false && preg_match('/^[a-z0-9\-]+$/', $e) === 1, $e);

$f = Str::slugOf('', '-', true, 80, 'item');
ok('空标题有兜底', strpos($f, 'item-') === 0, $f);

// 源码/配置接线
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$form = (string) file_get_contents($root . '/views/partial/entry_form.php');
$js = (string) file_get_contents($root . '/public/assets/admin.js');
$setg = (string) file_get_contents($root . '/views/pages/settings.php');
ok('settings 保存含 slug 规则', str_contains($admin, "'slug_separator' => 'string'") && str_contains($admin, "'slug_lowercase' => 'flag'"));
ok('设置页含 slug 规则字段', str_contains($setg, 'name="slug_separator"') && str_contains($setg, 'name="slug_max_length"'));
ok('entry_form 注入 slug 规则到表单', str_contains($form, 'data-slug-sep'));
ok('admin.js 含标题自动生成 slug', str_contains($js, 'data-slug-sep') && str_contains($js, 'function slugOf'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $x) { fwrite(STDOUT, "  ✗ {$x}\n"); } exit(1); }
exit(0);
