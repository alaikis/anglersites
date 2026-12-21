<?php
/**
 * Meta 多账户共存 + 编辑功能测试：php tests/meta_accounts_edit_test.php
 * 覆盖：
 *  - 不同 Pixel 共存为多账户（叠加投放）；同一 Pixel 再添加=更新（不新增行）
 *  - 编辑：路由 GET/POST、控制器 metaAccountEditForm/metaAccountUpdate、编辑视图存在
 *  - ads_meta 视图有「编辑」「重新授权」入口 + 多账户说明
 */
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (['Support', 'Repo', 'Compliance', 'Auth', 'Ads'] as $f) {
    require $root . '/app/' . $f . '.php';
}
Env::load($root . '/.env');
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void
{
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? "  — {$d}" : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}

/* 源码级 */
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$index = (string) file_get_contents($root . '/public/index.php');
$view  = (string) file_get_contents($root . '/views/pages/ads_meta.php');
echo "== 源码接线（编辑/重新授权） ==\n";
ok('路由 GET 账户编辑存在', str_contains($index, '/ads/meta/accounts/{id}/edit') && str_contains($index, 'metaAccountEditForm'));
ok('路由 POST 账户编辑存在', str_contains($index, 'metaAccountUpdate'));
ok('Admin::metaAccountEditForm 存在', str_contains($admin, 'function metaAccountEditForm'));
ok('Admin::metaAccountUpdate 存在且 upsertAccount(meta) 带 id', str_contains($admin, 'function metaAccountUpdate') && str_contains($admin, "Ads::upsertAccount(\$sid, 'meta'"));
ok('编辑令牌留空保持原值', str_contains($admin, "if (\$token === '')") && str_contains($admin, 'capi_token'));
ok('编辑页视图存在', is_file($root . '/views/pages/ads_meta_account_edit.php'));
ok('ads_meta 行有「编辑」入口', str_contains($view, '/edit') && str_contains($view, '编辑'));
ok('ads_meta 行有「重新授权」入口', str_contains($view, '重新授权'));
ok('ads_meta 说明「加不同 Pixel 即可多账户叠加投放」', str_contains($view, '加不同 Pixel'));

/* DB 级：多账户共存 */
echo "\n== DB 级：多账户按 Pixel 共存 ==\n";
$tmp = sys_get_temp_dir() . '/metaacc_' . bin2hex(random_bytes(4)) . '.sqlite';
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();
$sid = 'siteX';
Ads::upsertAccount($sid, 'meta', ['label' => 'A', 'pixel_id' => '111', 'capi_token' => 'tokA', 'capi_enabled' => 1]);
Ads::upsertAccount($sid, 'meta', ['label' => 'B', 'pixel_id' => '222', 'capi_token' => 'tokB', 'capi_enabled' => 1]);
$all = Ads::accounts($sid, 'meta');
ok('不同 Pixel(111,222) 共存为 2 个账户', count($all) === 2);
Ads::upsertAccount($sid, 'meta', ['label' => 'A2', 'pixel_id' => '111', 'capi_token' => 'tokA2', 'capi_enabled' => 1]);
$all2 = Ads::accounts($sid, 'meta');
ok('同一 Pixel 再添加=更新（仍 2 个，不新增）', count($all2) === 2);
$px = [];
foreach ($all2 as $a) { $px[(string) ($a['config']['pixel_id'] ?? '')] = $a; }
ok('更新后 pixel 111 的 label/token 已变', ($px['111']['label'] ?? '') === 'A2' && ($px['111']['config']['capi_token'] ?? '') === 'tokA2');
@unlink($tmp);

echo "\n========================\nPASS {$pass} / FAIL {$fail}\n";
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
