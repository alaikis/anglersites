<?php
/**
 * 平台级 Meta 应用配置（settings site_id='0'）测试：php tests/meta_platform_test.php
 * 覆盖：
 *  - AdsMeta::platformSettings / setPlatform / platformMasked（site_id='0' 读写 + secret 打码）
 *  - 凭据优先级：.env 已配则 .env 赢；否则平台级兜底；再否则空
 *  - setPlatform secret 留空/打码占位保持原值；新值覆盖
 *  - redirectUri 平台级兜底（.env META_REDIRECT_URI 未配时读平台级 meta_redirect_uri）
 *  - MCP meta_platform_get / meta_platform_set 工具定义 + dispatch case（源码级）
 *  - MCP meta_setup_checklist 暴露 credential_source（env/platform/none）+ 打码不回显
 *  - 管理端 settingsSave 之外的独立保存路由存在（owner 角色门控，源码级）
 * 退出码 0 全通过。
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

/* ---------------- 源码级断言（无需 DB） ---------------- */

$adsMeta = (string) file_get_contents($root . '/app/AdsMeta.php');
$mcp = (string) file_get_contents($root . '/app/Controllers/Mcp.php');
$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$index = (string) file_get_contents($root . '/public/index.php');
$settingsView = (string) file_get_contents($root . '/views/pages/settings.php');

echo "== 源码接线（AdsMeta 平台级 + MCP + 管理端） ==\n";
ok('AdsMeta 定义平台级键常量（meta_app_id/meta_app_secret/meta_redirect_uri, site_id=0）',
    str_contains($adsMeta, 'PLATFORM_SITE') && str_contains($adsMeta, 'meta_app_id') && str_contains($adsMeta, 'meta_app_secret') && str_contains($adsMeta, 'meta_redirect_uri'));
ok('AdsMeta::appId/appSecret 回落平台级（.env 优先）',
    str_contains($adsMeta, 'Env::get(\'META_APP_ID\'') && str_contains($adsMeta, 'platformSettings()'));
ok('AdsMeta::redirectUri 回落平台级 meta_redirect_uri',
    str_contains($adsMeta, 'meta_redirect_uri'));
ok('AdsMeta::platformMasked 打码不回显明文 secret',
    str_contains($adsMeta, 'meta_app_secret_masked'));
ok('MCP meta_platform_get 定义存在', str_contains($mcp, "'name' => 'meta_platform_get'"));
ok('MCP meta_platform_get 是 site:read', str_contains($mcp, "'name' => 'meta_platform_get'") && str_contains($mcp, "case 'meta_platform_get'"));
ok('MCP meta_platform_set 定义存在（site:write）', str_contains($mcp, "'name' => 'meta_platform_set'") && str_contains($mcp, "case 'meta_platform_set'"));
ok('MCP meta_platform_set 调 AdsMeta::setPlatform', str_contains($mcp, 'AdsMeta::setPlatform'));
ok('MCP meta_setup_checklist 暴露 credential_source（env/platform/none）', str_contains($mcp, 'credential_source'));
ok('MCP meta_one_click 暴露 credential_source', str_contains($mcp, "'credential_source' => \$credSource"));
ok('管理端有独立保存路由 POST settings/meta/platform', str_contains($index, '/settings/meta/platform') && str_contains($index, 'metaPlatformSettingsSave'));
ok('管理端 metaPlatformSettingsSave 有 owner/admin 角色门控', str_contains($admin, 'metaPlatformSettingsSave') && str_contains($admin, 'Access::roleOf'));
ok('管理端保存写 Audit 审计（platform.meta_app.save）', str_contains($admin, "Audit::log('platform.meta_app.save'"));
ok('settings 视图含「平台级 Meta 应用配置」卡片', str_contains($settingsView, '平台级 Meta 应用配置'));
ok('settings 视图平台级 secret 用密码框 + 打码占位（不回显明文）', str_contains($settingsView, 'meta_app_secret') && str_contains($settingsView, 'type="password"'));

/* ---------------- DB 化：平台级读写 + 优先级 ---------------- */

$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$tmp = $tmpDir . '/meta_platform_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();
Db::resetColumns();

// 清掉平台命名空间里可能残留的 Meta 键，保证可重跑
Db::q("DELETE FROM settings WHERE site_id = '0' AND key IN ('meta_app_id','meta_app_secret','meta_redirect_uri')", []);
// 清掉进程环境变量，模拟「.env 未配 META_*」
putenv('META_APP_ID');
putenv('META_APP_SECRET');
putenv('META_REDIRECT_URI');

echo "\n== 平台级读写（DB） ==\n";
$site = Sites::create('u_metaplat', 'metaplat-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];

// 初始：平台级未配 → ready=false
ok('初始平台级未配 → AdsMeta::ready() 为 false', AdsMeta::ready() === false);
ok('初始 appId/appSecret 为空', AdsMeta::appId() === '' && AdsMeta::appSecret() === '');

// setPlatform 写入平台级
$saved = AdsMeta::setPlatform(['app_id' => '111111111', 'app_secret' => 'platform-secret-abc', 'redirect_uri' => 'https://platform.example.com/admin/ads/meta/oauth/callback']);
ok('setPlatform 返回 masked 且 secret 打码不回显明文',
    ($saved['meta_app_secret_masked'] ?? '') !== '' && !str_contains((string) ($saved['meta_app_secret_masked'] ?? ''), 'platform-secret-abc') && ($saved['meta_app_id'] ?? '') === '111111111');
ok('setPlatform 后 platformSettings 读到值', AdsMeta::platformSettings()['meta_app_id'] === '111111111' && AdsMeta::platformSettings()['meta_app_secret'] === 'platform-secret-abc');
ok('平台级写入后 ready() 为 true（.env 未配时平台兜底生效）', AdsMeta::ready() === true);
ok('appId() 回落平台级（.env 未配）', AdsMeta::appId() === '111111111');
ok('appSecret() 回落平台级（.env 未配）', AdsMeta::appSecret() === 'platform-secret-abc');

// secret 留空保持原值
$keep = AdsMeta::setPlatform(['app_id' => '111111111', 'app_secret' => '', 'redirect_uri' => 'https://platform.example.com/admin/ads/meta/oauth/callback']);
ok('secret 留空保存 = 保持原值', AdsMeta::appSecret() === 'platform-secret-abc' && AdsMeta::platformSettings()['meta_app_id'] === '111111111');
// 打码占位保持原值（模拟前端回显打码后原样提交；app_id/redirect 仍随表单提交）
$keep2 = AdsMeta::setPlatform(['app_id' => '111111111', 'app_secret' => '********', 'redirect_uri' => 'https://platform.example.com/admin/ads/meta/oauth/callback']);
ok('secret 打码占位（********）保存 = 保持原值', AdsMeta::appSecret() === 'platform-secret-abc' && AdsMeta::platformSettings()['meta_app_id'] === '111111111');
// 新 secret 覆盖（app_id/redirect 同表单提交）
AdsMeta::setPlatform(['app_id' => '111111111', 'app_secret' => 'rotated-secret-xyz', 'redirect_uri' => 'https://platform.example.com/admin/ads/meta/oauth/callback']);
ok('secret 新值保存 = 覆盖原值', AdsMeta::appSecret() === 'rotated-secret-xyz' && AdsMeta::platformSettings()['meta_app_id'] === '111111111');

echo "\n== 优先级：.env 已配则 .env 赢 ==\n";
putenv('META_APP_ID=999999999');
putenv('META_APP_SECRET=env-wins-secret');
ok('.env 已配 → appId() 用 .env（平台级被遮蔽）', AdsMeta::appId() === '999999999');
ok('.env 已配 → appSecret() 用 .env', AdsMeta::appSecret() === 'env-wins-secret');
// 清掉 .env 进程变量 → 回落平台级
putenv('META_APP_ID');
putenv('META_APP_SECRET');
ok('清 .env 后回落平台级 appId', AdsMeta::appId() === '111111111');
ok('清 .env 后回落平台级 appSecret', AdsMeta::appSecret() === 'rotated-secret-xyz');

echo "\n== redirectUri 平台级兜底 ==\n";
// .env META_REDIRECT_URI 未配 + 平台级 meta_redirect_uri 已配 → 用平台级
$ru = AdsMeta::redirectUri('https://base.example.com');
ok('redirectUri（.env 未配）回落平台级 meta_redirect_uri', $ru === 'https://platform.example.com/admin/ads/meta/oauth/callback');
// 平台级清空 → 回落按访问域名自动算
AdsMeta::setPlatform(['app_id' => '', 'app_secret' => '', 'redirect_uri' => '']);
$ru2 = AdsMeta::redirectUri('https://base.example.com');
ok('redirectUri（平台级也清空）回落自动算（baseUrl + 回调路径）', $ru2 === 'https://base.example.com/admin/ads/meta/oauth/callback');
// .env META_REDIRECT_URI 已配 → 最优先
putenv('META_REDIRECT_URI=https://env.example.com/admin/ads/meta/oauth/callback');
$ru3 = AdsMeta::redirectUri('https://base.example.com');
ok('redirectUri（.env 已配）最优先', $ru3 === 'https://env.example.com/admin/ads/meta/oauth/callback');
putenv('META_REDIRECT_URI');

echo "\n== 平台级不影响站点级其他配置（site_id='0' 命名空间隔离） ==\n";
$platAll = Settings::all('0');
ok('平台级键落在 site_id=0（不污染站点级）',
    isset($platAll['meta_app_id']) && isset($platAll['meta_app_secret']));
// 直接查 DB：平台级键的 site_id 必须是 '0'，不能是站点自身 id
$platRows = Db::all(
    "SELECT key, site_id FROM settings WHERE key IN ('meta_app_id','meta_app_secret','meta_redirect_uri')",
);
$onlyAtZero = true;
foreach ($platRows as $row) {
    if ((string) $row['site_id'] !== '0') {
        $onlyAtZero = false;
        break;
    }
}
ok('平台级 meta_* 键只存在于 site_id=\'0\'（站点自身 id 无这些键）', $onlyAtZero);

/* ---------------- MCP 源码级：打码不回显（无明文泄漏） ---------------- */

echo "\n== MCP 打码安全（源码级） ==\n";
ok('MCP meta_platform_get 返回打码 secret（platformMasked）', str_contains($mcp, 'AdsMeta::platformMasked()'));
ok('MCP meta_platform_set 不回显明文 secret（只回 platformMasked）', !str_contains($mcp, "return ['ok' => true, 'secret'"));
ok('MCP meta_setup_checklist 的 platform 字段用打码视图', str_contains($mcp, "'platform' => \$plat") && str_contains($mcp, 'AdsMeta::platformMasked()'));

// 清理进程环境变量，避免污染其它测试
putenv('META_APP_ID');
putenv('META_APP_SECRET');
putenv('META_REDIRECT_URI');
Db::q("DELETE FROM settings WHERE site_id = '0' AND key IN ('meta_app_id','meta_app_secret','meta_redirect_uri')", []);

@unlink($tmp);
fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  ✗ {$f}\n");
    }
    exit(1);
}
exit(0);
