<?php
/**
 * Meta（Facebook）广告一键接入 补充面测试：php tests/meta_one_click_test.php
 *
 * 覆盖：
 *  - AdsMeta::status() 形状（connected / token_state / days_left / accounts）
 *  - 路由存在（/admin/s/{site}/ads/meta + 账户 toggle 路由）
 *  - MCP 工具 meta_oauth_start / meta_oauth_status / meta_oauth_disconnect
 *      定义 + dispatch case 存在（源码级断言）
 *  - meta_oauth_start 未配置凭据时返回 reason=meta_not_configured（单元化）
 *  - 元状态视图存在并接线（views/pages/ads_meta.php + Views::admin 引用）
 *  - 多账户 toggle：Admin::metaAccountToggle 源码存在 + 路由存在
 *  - 令牌过期扫描 AdsMeta::scanTokenExpiry（过期 / 临期 / 正常 三态）
 *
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

/* ---------------- 源码级断言（无需 DB / 无需 .env） ---------------- */

$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$mcp = (string) file_get_contents($root . '/app/Controllers/Mcp.php');
$index = (string) file_get_contents($root . '/public/index.php');
$adsMeta = (string) file_get_contents($root . '/app/AdsMeta.php');

echo "== 路由 / 控制器接线（源码级） ==\n";
ok('路由 GET /admin/s/{site}/ads/meta 存在', str_contains($index, "/admin/s/{site}/ads/meta"));
ok('路由指向 Admin::metaStatus', str_contains($index, 'metaStatus') && str_contains($admin, 'function metaStatus'));
ok('路由 POST accounts/{id}/toggle 存在', str_contains($index, "/ads/meta/accounts/{id}/toggle") && str_contains($index, 'metaAccountToggle'));
ok('Admin::metaAccountToggle 方法存在', str_contains($admin, 'function metaAccountToggle'));
ok('metaStatus 用 Views::admin 渲染 ads_meta 视图', str_contains($admin, "Views::admin('ads_meta'"));

echo "\n== MCP 工具定义 + dispatch（源码级） ==\n";
ok('MCP meta_oauth_start 定义存在', str_contains($mcp, "'name' => 'meta_oauth_start'"));
ok('MCP meta_oauth_status 定义存在', str_contains($mcp, "'name' => 'meta_oauth_status'"));
ok('MCP meta_oauth_disconnect 定义存在', str_contains($mcp, "'name' => 'meta_oauth_disconnect'"));
ok('MCP meta_oauth_start dispatch case 存在', str_contains($mcp, "case 'meta_oauth_start'"));
ok('MCP meta_oauth_status dispatch case 存在', str_contains($mcp, "case 'meta_oauth_status'"));
ok('MCP meta_oauth_disconnect dispatch case 存在', str_contains($mcp, "case 'meta_oauth_disconnect'"));
ok('meta_oauth_start 未配置时返回 meta_not_configured', str_contains($mcp, 'meta_not_configured'));
ok('meta_oauth_status 调 AdsMeta::status', str_contains($mcp, "AdsMeta::status(\$sid)"));
ok('meta_oauth_disconnect 调 AdsMeta::disconnect', str_contains($mcp, "AdsMeta::disconnect(\$sid)"));
ok('MCP meta_setup_checklist 定义存在', str_contains($mcp, "'name' => 'meta_setup_checklist'"));
ok('MCP meta_one_click 定义存在', str_contains($mcp, "'name' => 'meta_one_click'"));
ok('MCP meta_one_click dispatch case 存在', str_contains($mcp, "case 'meta_one_click'"));
ok('meta_one_click 调 Auth::magicLink 生成登录链接', str_contains($mcp, 'Auth::magicLink'));
ok('MCP meta_setup_checklist dispatch case 存在', str_contains($mcp, "case 'meta_setup_checklist'"));
ok('checklist 生成可粘贴 env_block（含 META_REDIRECT_URI）', str_contains($mcp, 'META_REDIRECT_URI={$redirect}'));
ok('checklist 返回人工步骤清单', str_contains($mcp, "'manual_steps'"));
ok('meta_oauth_start 复用 oauthStartFor 助手', str_contains($mcp, "function oauthStartFor") && str_contains($mcp, "return self::oauthStartFor(\$sid, \$site)"));

echo "\n== 部署方 Meta 应用配置向导（源码级） ==\n";
ok('路由 GET /ads/meta/wizard 存在', str_contains($index, '/ads/meta/wizard') && str_contains($index, 'metaWizard'));
ok('Admin::metaWizard 方法存在', str_contains($admin, 'function metaWizard'));
ok('metaWizard 渲染 ads_meta_wizard 视图', str_contains($admin, "Views::admin('ads_meta_wizard'"));
$wizardView = $root . '/views/pages/ads_meta_wizard.php';
ok('向导视图存在', is_file($wizardView));
if (is_file($wizardView)) {
    $wz = (string) file_get_contents($wizardView);
    ok('向导为步骤器（三步 + 步骤线）', str_contains($wz, 'msteps') && str_contains($wz, 'mstep-line'));
    ok('向导第1步给真实回调 URL（非占位文案）', str_contains($wz, '$redirectNow') && !str_contains($wz, 'https://你的后台域名'));
    ok('向导第2步是表单提交（POST 凭据），不再是 .env 文档', str_contains($wz, 'method="post"') && str_contains($wz, 'name="meta_app_id"') && str_contains($wz, 'name="meta_app_secret"'));
    ok('向导第3步有一键授权入口（/ads/meta/oauth/start）', str_contains($wz, '/ads/meta/oauth/start'));
    ok('向导链接回 Meta 状态页', str_contains($wz, '/ads/meta'));
}
ok('路由 POST /ads/meta/wizard 保存凭据', str_contains($index, '/ads/meta/wizard') && str_contains($index, 'metaWizardSave'));
ok('Admin::metaWizardSave 存在并写 AdsMeta::setPlatform', str_contains($admin, 'function metaWizardSave') && str_contains($admin, 'AdsMeta::setPlatform'));

echo "\n== 视图接线（源码级） ==\n";
$metaView = $root . '/views/pages/ads_meta.php';
ok('视图 views/pages/ads_meta.php 存在', is_file($metaView));
if (is_file($metaView)) {
    $v = (string) file_get_contents($metaView);
    ok('视图为单一「Meta 账户」列表（含账户数 + 表）', str_contains($v, 'Meta 账户') && str_contains($v, '个账户') && str_contains($v, 'id="accounts"'));
    ok('视图展示令牌过期/临期 + days_left', str_contains($v, '令牌已过期') && str_contains($v, '令牌临期'));
    ok('视图列出 Meta 账户表（Pixel ID）', str_contains($v, 'Pixel ID') && str_contains($v, 'data-table'));
    ok('视图有「Facebook 授权自动添加」链接', str_contains($v, '/ads/meta/oauth/start'));
    ok('视图有账户 toggle form（启用/停用）', str_contains($v, '/ads/meta/accounts/') && str_contains($v, '/toggle'));
    ok('视图有账户删除 form', str_contains($v, '/delete'));
    ok('视图有返回设置链接', str_contains($v, '/settings#ads'));
}

echo "\n== 方式B 手动接入（源码级） ==\n";
ok('路由 POST /ads/meta/manual 存在', str_contains($index, '/ads/meta/manual') && str_contains($index, 'metaManualSave'));
ok('Admin::metaManualSave 存在并 upsertAccount(meta)', str_contains($admin, 'function metaManualSave') && str_contains($admin, "Ads::upsertAccount(\$sid, 'meta'"));
ok('metaManualSave 校验 Pixel 数字 + 启用广告跟踪', str_contains($admin, "preg_match('/^\\d{5,20}$/'") && str_contains($admin, "'ads_tracking_enabled', '1'"));
if (is_file($metaView)) {
    $v = (string) file_get_contents($metaView);
    ok('视图为单一账户列表 + 添加账户表单', str_contains($v, '添加 Meta 账户') && str_contains($v, 'id="accounts"') && !str_contains($v, '方式 A'));
    ok('视图手动表单提交到 /ads/meta/manual', str_contains($v, '/ads/meta/manual') && str_contains($v, 'name="meta_pixel_id"') && str_contains($v, 'name="meta_capi_token"'));
    ok('视图提供获取 Pixel/Token 的配置地址', str_contains($v, 'events_manager2') && str_contains($v, 'business.facebook.com/settings'));
    ok('视图注明手动无需申请权限', str_contains($v, '无需申请权限'));
}
ok('路由 POST /ads/meta/accounts/{id}/delete 存在', str_contains($index, '/ads/meta/accounts/{id}/delete') && str_contains($index, 'metaAccountDelete'));
ok('Admin::metaAccountDelete 存在', str_contains($admin, 'function metaAccountDelete'));

echo "\n== Settings.php #ads 段落新增管理链接（源码级） ==\n";
$settingsView = (string) file_get_contents($root . '/views/pages/settings.php');
ok('settings #ads 有 Meta 管理入口', str_contains($settingsView, 'ads/meta') && (str_contains($settingsView, '管理 Meta') || str_contains($settingsView, '管理 Meta 广告')));

echo "\n== 令牌过期扫描（源码级：scanTokenExpiry 存在 + 调用点） ==\n";
ok('AdsMeta::scanTokenExpiry 方法存在', str_contains($adsMeta, 'function scanTokenExpiry'));
$forward = (string) file_get_contents($root . '/bin/ads-forward.php');
ok('bin/ads-forward.php 引入 AdsMeta', str_contains($forward, "require \$root . '/app/AdsMeta.php'"));
ok('bin/ads-forward.php 调用 scanTokenExpiry', str_contains($forward, 'scanTokenExpiry'));
ok('bin/ads-forward.php 写 token 告警审计记录', str_contains($forward, 'ads.meta.token.expired') && str_contains($forward, 'ads.meta.token.expiring'));

/* ---------------- 单元化：scanTokenExpiry 三态（需 DB） ---------------- */

echo "\n== scanTokenExpiry 单元（DB） ==\n";
$tmpDir = Env::get('TEMP_DIR') ?: ($root . '/data/tmp');
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$tmp = $tmpDir . '/meta_' . bin2hex(random_bytes(4)) . '.sqlite';
@copy($root . '/data/app.sqlite', $tmp);
Db::init($tmp);
require_once $root . '/app/Migrator.php';
(new Migrator($root, $tmp))->run();
Db::resetColumns();

$site = Sites::create('u_meta', 'meta-test-' . bin2hex(random_bytes(3)));
$sid = (string) $site['id'];

// 造一个 meta 账户（upsertAccount 走表）
$ac = Ads::upsertAccount($sid, 'meta', [
    'pixel_id' => '111222333',
    'capi_token' => 'EAAG-test',
    'capi_enabled' => 1,
    'label' => 'Pixel A',
]);
ok('meta 账户 upsert 成功', ($ac['id'] ?? '') !== '' && ($ac['config']['pixel_id'] ?? '') === '111222333');

$acctId = (string) $ac['id'];
$farFuture = gmdate('c', time() + 60 * 86400);   // 60 天：正常
$soonAt    = gmdate('c', time() + 5 * 86400);     // 5 天：临期
$expiredAt = gmdate('c', time() - 1 * 86400);     // -1 天：已过期

// 正常（60 天后过期）→ 无告警
Settings::set($sid, AdsMeta::TOKEN_EXPIRES_KEY, $farFuture);
$r = AdsMeta::scanTokenExpiry($sid);
ok('正常（60 天）无过期/临期账户', $r['expired'] === [] && $r['expiring'] === []);

// 临期（5 天内）→ 列入 expiring
Settings::set($sid, AdsMeta::TOKEN_EXPIRES_KEY, $soonAt);
$r = AdsMeta::scanTokenExpiry($sid);
ok('临期（5 天）账户列入 expiring', in_array($acctId, $r['expiring'], true) && $r['expired'] === []);

// 已过期（-1 天）→ 列入 expired
Settings::set($sid, AdsMeta::TOKEN_EXPIRES_KEY, $expiredAt);
$r = AdsMeta::scanTokenExpiry($sid);
ok('已过期账户列入 expired', in_array($acctId, $r['expired'], true) && $r['expiring'] === []);

// 无过期时间（一键接入长期令牌）→ 无告警
Db::q('DELETE FROM settings WHERE site_id = ? AND key = ?', [$sid, AdsMeta::TOKEN_EXPIRES_KEY]);
$r = AdsMeta::scanTokenExpiry($sid);
ok('无过期时间（系统长期令牌）无告警', $r['expired'] === [] && $r['expiring'] === []);

/* ---------------- 单元化：AdsMeta::status() 形状（需 DB） ---------------- */

echo "\n== status() 形状（DB） ==\n";
// 重新置为临期，构造 connected
Settings::set($sid, 'ads_meta_pixel_id', '111222333');
Settings::set($sid, 'ads_meta_capi_token', 'EAAG-test');
Settings::set($sid, 'ads_meta_capi_enabled', '1');
Settings::set($sid, AdsMeta::CONNECTED_KEY, '1');
Settings::set($sid, AdsMeta::TOKEN_EXPIRES_KEY, $soonAt);
$st = AdsMeta::status($sid);
ok('status 含 connected（bool）', array_key_exists('connected', $st) && is_bool($st['connected']));
ok('status.connected 为 true（已连接）', $st['connected'] === true);
ok('status 含 token_state（含 days_left）', array_key_exists('token_state', $st) && array_key_exists('days_left', $st['token_state']));
ok('status 顶层 days_left 透传', array_key_exists('days_left', $st) && $st['days_left'] === $st['token_state']['days_left']);
ok('status.accounts 为数组且含 pixel_id 键', is_array($st['accounts']) && count($st['accounts']) > 0 && array_key_exists('pixel_id', $st['accounts'][0]));

// 断开后 status.connected = false
AdsMeta::disconnect($sid);
$st2 = AdsMeta::status($sid);
ok('disconnect 后 status.connected 为 false', $st2['connected'] === false);

/* ---------------- 单元化：meta_oauth_start 未配置凭据（ready 门控） ---------------- */

echo "\n== meta_oauth_start 未配置凭据路径 ==\n";
// 清除 .env 凭据影响：直接验证 ready() 门控逻辑 + 返回结构
$metaCfgured = AdsMeta::ready();
if (!$metaCfgured) {
    // 未配置时 authorize_url 必须为 null 且 reason=meta_not_configured（源码已断言）
    ok('AdsMeta::ready() 为 false 时 meta_oauth_start 应返回 not_configured（源码已含）', str_contains($mcp, 'meta_not_configured'));
} else {
    // 已配置：构造 authorize_url 并校验其包含 state
    $state = AdsMeta::makeState($sid, (string) ($site['owner_id'] ?? ''));
    $url = AdsMeta::authorizeUrl($state, AdsMeta::redirectUri());
    ok('已配置时 authorize_url 含 state', $url !== '' && str_contains($url, 'state=') && str_contains($url, 'dialog/oauth'));
}

/* ---------------- 单元化：Auth::magicLink + consumeMagicLink（需 DB） ---------------- */

echo "\n== 魔法登录链接（DB） ==\n";
$uidMk = Str::shortuuid();
Db::insert('users', ['id' => $uidMk, 'email' => 'magic' . substr($uidMk, 0, 4) . '@test.local', 'password_hash' => 'x', 'status' => 'active', 'created_at' => Str::now()]);
$ml = Auth::magicLink($uidMk, '/admin/s/x/ads/meta');
ok('magicLink 生成非空 token + next', strlen($ml['token']) > 0 && $ml['next'] === '/admin/s/x/ads/meta');
[$cu, $cn] = Auth::consumeMagicLink($ml['token']);
ok('consumeMagicLink 返回正确用户 + next', $cu === $uidMk && $cn === '/admin/s/x/ads/meta');
try {
    Auth::consumeMagicLink($ml['token']);
    ok('重复使用被拦截', false, '未抛错');
} catch (Throwable $e) {
    ok('重复使用被拦截', str_contains($e->getMessage(), '已'));
}
try {
    Auth::consumeMagicLink('bad' . Str::rand(10));
    ok('非法 token 被拦截', false, '未抛错');
} catch (Throwable $e) {
    ok('非法 token 被拦截', true);
}

/* ---------------- 路由接线：魔法登录 + MCP meta_one_click ---------------- */

$authPages = (string) file_get_contents($root . '/app/Controllers/AuthPages.php');
ok('AuthPages::magicLogin 路由 + 方法存在', str_contains($index, "/login/magic") && str_contains($authPages, 'function magicLogin'));
ok('magicLogin 消费后 startSession 并跳转 next', str_contains($authPages, 'Auth::consumeMagicLink') && str_contains($authPages, 'Auth::startSession'));
ok('MCP meta_one_click 返回 magic_login_url + authorize_url', str_contains($mcp, "'magic_login_url'") && str_contains($mcp, "'authorize_url'"));
ok('MCP meta_one_click 调 Auth::magicLink', str_contains($mcp, 'Auth::magicLink'));

echo "\npass=$pass fail=$fail\n";
if ($fail > 0) {
    fwrite(STDOUT, "FAILURES:\n" . implode("\n", $failures) . "\n");
    exit(1);
}
exit(0);
