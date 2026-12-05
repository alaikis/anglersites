<?php
/** reports API 测试：php tests/api_reports_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
require_once $root . '/app/Support.php';
Env::load($root . '/.env');
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}
$index = (string) file_get_contents($root . '/public/index.php');
$api = (string) file_get_contents($root . '/app/Controllers/Api.php');
$auth = (string) file_get_contents($root . '/app/Auth.php');
$mig = (string) file_get_contents($root . '/migrations/017_reports.sql');

ok('路由 POST /api/v1/reports', str_contains($index, "post('/api/v1/reports'"));
ok('路由 GET /api/v1/reports', str_contains($index, "get('/api/v1/reports'"));
ok('路由 GET /api/v1/reports/{slug}', str_contains($index, "get('/api/v1/reports/{slug}'"));
ok('Api::reportCreate 存在', str_contains($api, 'function reportCreate('));
ok('Api::reportsList 存在', str_contains($api, 'function reportsList('));
ok('Api::reportGet 存在', str_contains($api, 'function reportGet('));
ok('reportCreate 用 reports:write', str_contains($api, "auth('reports:write')"));
ok('列表/读取用 reports:read', str_contains($api, "auth('reports:read')"));
ok('reportGet 输出 text/markdown', str_contains($api, 'text/markdown'));
ok('Scope 含 reports:read', str_contains($auth, "'reports:read'"));
ok('Scope 含 reports:write', str_contains($auth, "'reports:write'"));
ok('迁移含 reports 表', str_contains($mig, 'CREATE TABLE IF NOT EXISTS reports'));
ok('迁移含唯一索引 (site_id,slug)', str_contains($mig, 'ux_reports_site_slug'));

// 迁移应用到临时库并校验表/列
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) { mkdir($tmpDir, 0775, true); }
$tmp = $tmpDir . '/reports_' . bin2hex(random_bytes(4)) . '.sqlite';
copy($root . '/data/app.sqlite', $tmp);
try {
    $pdo = new PDO('sqlite:' . $tmp);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    foreach (array_filter(array_map('trim', explode(';', $mig))) as $stmt) {
        if ($stmt === '' || str_starts_with($stmt, '--')) { continue; }
        $pdo->exec($stmt);
    }
    $cols = [];
    foreach ($pdo->query('PRAGMA table_info(reports)') as $ci) { $cols[] = $ci['name']; }
    ok('迁移后 reports 表存在且含 content_md/slug', in_array('content_md', $cols, true) && in_array('slug', $cols, true), implode(',', $cols));
    $idx = $pdo->query("SELECT name FROM sqlite_master WHERE type='index' AND name='ux_reports_site_slug'")->fetchColumn();
    ok('唯一索引 ux_reports_site_slug 存在', $idx === 'ux_reports_site_slug');
} catch (Throwable $e) {
    ok('迁移 SQL 可执行', false, $e->getMessage());
}
@unlink($tmp);

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
