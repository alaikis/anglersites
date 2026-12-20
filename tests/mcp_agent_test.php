<?php
/** MCP 智能体能力测试（源码级）：php tests/mcp_agent_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? ' —— ' . $d : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? '  ' . $d : '') . "\n");
}
$mcp = (string) file_get_contents($root . '/app/Controllers/Mcp.php');
$tpl = (string) file_get_contents($root . '/app/Templates.php');

ok('MCP 支持账号+密码(Basic)', str_contains($mcp, 'function basicCredentials') && str_contains($mcp, 'Basic '));
ok('MCP Basic 用 password_verify 校验', str_contains($mcp, 'password_verify'));
ok('MCP Basic 支持 ?site= 选站点', str_contains($mcp, "Req::query('site')"));
ok('模板工具含 create/get/update', str_contains($mcp, 'template_create') && str_contains($mcp, 'template_update') && str_contains($mcp, 'template_get'));
ok('template_create 传 body(编辑模板文件)', str_contains($mcp, "\$in['body']"));
ok('shapeTemplate 返回 body', str_contains($mcp, "'body' => (string) (\$tpl['body']"));
ok('内置默认主色改科技风 #4f46e5', str_contains($tpl, "'default' => '#4f46e5'"));
ok('内置默认内容宽度 1040', str_contains($tpl, "'default' => 1040"));
ok('内置官方Demo模板 demo()', str_contains($tpl, 'function demo()') && str_contains($tpl, "'official-demo'"));
ok('Demo 含官网骨架 as-hero/as-grid', str_contains($tpl, 'as-hero') && str_contains($tpl, 'as-grid'));
ok('Demo 含动态列表标签 [[list:posts]]', str_contains($tpl, '[[list:posts'));
ok('active() 支持 official-demo', str_contains($tpl, "if (\$key === 'official-demo')"));
ok('内置常规主题 token 预设 tokenPresets()', str_contains($tpl, 'function tokenPresets') && str_contains($tpl, "'tech'") && str_contains($tpl, "'magazine'"));
ok('MCP theme_presets 工具', str_contains($mcp, "'name' => 'theme_presets'") && str_contains($mcp, "case 'theme_presets'"));
ok('skills 含「模板设计 SOP」', str_contains($mcp, '模板设计 SOP'));
ok('skills 含「内容 AI 生成 SOP」', str_contains($mcp, '内容 AI 生成 SOP'));
ok('skills 强制单选/多选 + 录入决策', str_contains($mcp, '单选') && str_contains($mcp, '多选') && str_contains($mcp, '录入'));
ok('MCP 媒体工具存在', str_contains($mcp, "'name' => 'media_list'") && str_contains($mcp, "'name' => 'media_upload'") && str_contains($mcp, "'name' => 'media_trash'"));
ok('MCP 广告配置工具存在', str_contains($mcp, "'name' => 'ads_config_get'") && str_contains($mcp, "'name' => 'ads_config_set'"));
ok('MCP 多账户工具存在', str_contains($mcp, "'name' => 'ads_accounts_list'") && str_contains($mcp, "'name' => 'ads_account_create'") && str_contains($mcp, "'name' => 'ads_events_list'") && str_contains($mcp, "'name' => 'ads_consent'"));
ok('MCP 多账户 dispatch 存在', str_contains($mcp, "case 'ads_accounts_list'") && str_contains($mcp, "case 'ads_account_create'") && str_contains($mcp, "case 'ads_account_update'") && str_contains($mcp, "case 'ads_events_list'") && str_contains($mcp, "case 'ads_consent'"));
ok('MCP 资产/响应槽工具存在', str_contains($mcp, "'name' => 'asset_create'") && str_contains($mcp, "'name' => 'ad_slot_create'") && str_contains($mcp, "'name' => 'ad_response_create'"));
ok('MCP 媒体/广告分发存在', str_contains($mcp, "case 'media_upload'") && str_contains($mcp, "case 'ads_config_set'") && str_contains($mcp, "case 'ad_response_create'"));
$storage = (string) file_get_contents($root . '/app/Storage.php');
ok('媒体 MCP 支持受控内容保存', str_contains($storage, 'function storeContent'));
ok('媒体受控保存复用现有媒体白名单', str_contains($storage, "'image/png'") && str_contains($storage, "'video/mp4'"));
ok('skills 含「媒体与广告快配 SOP」', str_contains($mcp, '媒体与广告快配 SOP'));

/* 多站点管理 MCP 面 */
ok('MCP 多站点 sites_list 工具', str_contains($mcp, "'name' => 'sites_list'") && str_contains($mcp, "case 'sites_list'"));
ok('MCP 多站点 site_create 工具', str_contains($mcp, "'name' => 'site_create'") && str_contains($mcp, "case 'site_create'"));
ok('MCP 多站点 site_domain_add 工具', str_contains($mcp, "'name' => 'site_domain_add'") && str_contains($mcp, "case 'site_domain_add'"));
ok('MCP 多站点按账号解析当前用户', str_contains($mcp, 'function mcpCurrentUser') && str_contains($mcp, 'function resolveSiteKeyForUser'));
ok('MCP skills 含「多站点管理」章节', str_contains($mcp, '多站点管理（跨站点）'));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
