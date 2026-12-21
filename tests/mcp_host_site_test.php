<?php
/**
 * MCP 按域名解析站点 + 平台开关 mcp_host_site 测试：php tests/mcp_host_site_test.php
 * 覆盖：
 *  - Settings::get(siteId,key) 存在（修复 wizardAppReady 潜在 fatal）
 *  - Mcp::auth 用 SiteContext::byHost 按域名解析站点 + 成员校验
 *  - hostSiteEnabled 读平台设置 mcp_host_site（默认开）
 *  - MCP 工具 mcp_host_site 定义 + dispatch
 *  - DB 级：Settings::get/set 读写 mcp_host_site
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Auth', 'Ads', 'AdsMeta'] as $f) {
    if (is_file($root . '/app/' . $f . '.php')) {
        require $root . '/app/' . $f . '.php';
    }
}
Env::load($root . '/.env');

$pass = 0;
$fail = 0;
$failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) {
        $pass++;
        fwrite(STDOUT, "PASS  {$n}\n");
        return;
    }
    $fail++;
    $failures[] = $n . ($d !== '' ? '  ——  ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}

/* ---------------- 源码级 ---------------- */
$mcp = (string) file_get_contents($root . '/app/Controllers/Mcp.php');
$repo = (string) file_get_contents($root . '/app/Repo.php');

echo "== 源码接线（域名解析 + 开关 + 工具） ==\n";
ok('Settings::get(siteId,key) 存在', str_contains($repo, 'public static function get(string $siteId, string $key)'));
ok('Mcp::auth 按域名解析站点（SiteContext::byHost）', str_contains($mcp, 'SiteContext::byHost'));
ok('Mcp 有 hostSiteEnabled 开关助手', str_contains($mcp, 'function hostSiteEnabled'));
ok('开关读平台设置 mcp_host_site（site_id=0）', str_contains($mcp, "Settings::get('0', 'mcp_host_site')"));
ok('域名站点需成员校验（site_members）', str_contains($mcp, 'FROM site_members WHERE site_id = ? AND user_id = ?'));
ok('MCP 工具 mcp_host_site 定义存在', str_contains($mcp, "'name' => 'mcp_host_site'"));
ok('MCP 工具 mcp_host_site dispatch case 存在', str_contains($mcp, "case 'mcp_host_site'"));
ok('mcp_host_site 写平台设置并记审计', str_contains($mcp, "Settings::set('0', 'mcp_host_site'") && str_contains($mcp, 'mcp.host_site.set'));

/* ---------------- DB 级 ---------------- */
echo "\n== DB 级：Settings::get/set + 开关 ==\n";
$tmp = sys_get_temp_dir() . '/mcp_host_site_' . bin2hex(random_bytes(4)) . '.sqlite';
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();

ok('Settings::get 默认 mcp_host_site 为 null', Settings::get('0', 'mcp_host_site') === null);
Settings::set('0', 'mcp_host_site', '0');
ok('Settings::get 读回 0（关闭）', Settings::get('0', 'mcp_host_site') === '0');
Settings::set('0', 'mcp_host_site', '1');
ok('Settings::get 读回 1（开启）', Settings::get('0', 'mcp_host_site') === '1');
ok('Settings::get 不存在的键返回 null', Settings::get('0', 'no_such_key_xyz') === null);

@unlink($tmp);

echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  ✗ {$f}\n");
    }
    exit(1);
}
exit(0);
