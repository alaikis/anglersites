<?php
/**
 * 默认主题回退测试：php tests/theme_default_test.php
 * 断言：站点未配置主题时 Templates::active() 返回内置默认（id 空、key=default、builtin=true）；
 *       前台 build 使用 Templates::active 渲染（非写死）。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Context', 'Conditions', 'Souls', 'Variants', 'Auth', 'Access', 'Render', 'Blocks', 'Templates'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');

$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/theme_default_' . bin2hex(random_bytes(4)) . '.sqlite';
copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);

$site = Sites::create('u_theme', 'theme-default-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];
$active = Templates::active($sid);
ok('未配置主题时 active() 返回内置默认（id 为空）', ($active['id'] ?? 'x') === '', 'id=' . ($active['id'] ?? ''));
ok('active() key=default', ($active['key'] ?? '') === 'default', 'key=' . ($active['key'] ?? ''));
ok('active() 标记 builtin', ($active['builtin'] ?? false) === true);
ok('active() 含默认 tokens', is_array($active['tokens'] ?? null) && count($active['tokens']) > 0);

$buildSrc = (string) file_get_contents($root . '/app/Controllers/PublicSite.php');
ok('前台 build 使用 Templates::active 渲染', str_contains($buildSrc, 'Templates::active('));

@unlink($tmp);
fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
