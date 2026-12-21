<?php
/** 仪表盘 Meta 快速接入警示面板测试：php tests/dashboard_meta_warn_test.php */
declare(strict_types=1);
$root = dirname(__DIR__);
$pass = 0; $fail = 0; $failures = [];
function ok(string $n, bool $c, string $d = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; fwrite(STDOUT, "PASS  {$n}\n"); return; }
    $fail++; $failures[] = $n . ($d !== '' ? " — {$d}" : '');
    fwrite(STDOUT, "FAIL  {$n}" . ($d !== '' ? "  {$d}" : '') . "\n");
}

$admin = (string) file_get_contents($root . '/app/Controllers/Admin.php');
$dash  = (string) file_get_contents($root . '/views/pages/dashboard.php');
$shell = (string) file_get_contents($root . '/views/admin_shell.php');
$index = (string) file_get_contents($root . '/public/index.php');

/* 控制器 */
ok('Admin 有 metaWarnState', str_contains($admin, 'function metaWarnState'));
ok('metaWarnState 未配 .env 时强制显示 notready', str_contains($admin, "'kind' => 'notready'"));
ok('metaWarnState 过期强制显示（忽略关闭记忆）', str_contains($admin, '$dismissed = false; // 过期强制显示'));
ok('metaWarnState 正常连接态尊重关闭记忆', str_contains($admin, "'meta_dash_dismissed'"));
ok('Admin 有 dismissMetaDash', str_contains($admin, 'function dismissMetaDash'));
ok('dismissMetaDash 校验 CSRF 并写设置', str_contains($admin, "Settings::set(\$sid, 'meta_dash_dismissed', '1')"));

/* 路由 */
ok('路由注册 /ads/meta/dismiss', str_contains($index, "ads/meta/dismiss"));

/* 视图 */
ok('仪表盘渲染 metaWarn 面板', str_contains($dash, 'meta-warn') && str_contains($dash, '$metaWarn'));
ok('仪表盘传 metaWarn 给视图', str_contains($admin, "'metaWarn' => self::metaWarnState"));
ok('面板含关闭按钮 + 引导（notready 折叠帮助）', str_contains($dash, 'dismissMetaWarn') && str_contains($dash, 'meta-warn-help'));
ok('面板按状态切换 CTA 文案', str_contains($dash, '重新接入 Meta') && str_contains($dash, '管理 Meta 接入'));
ok('notready 默认文案无开发者术语（App ID/Secret 藏在折叠区）', str_contains($dash, '想让广告效果自动统计') && str_contains($dash, '点不了？先确认这两件事') && !str_contains($dash, 'developers.facebook.com'));
ok('notready CTA 改纯业务文案（了解如何开启）', str_contains($dash, '了解如何开启'));
ok('仪表盘脚本注入 CSRF 供关闭', str_contains($dash, '__META_DISMISS_CSRF'));

/* 样式 */
ok('admin_shell 注入 meta-warn 样式', str_contains($shell, '.meta-warn{'));

/* 服务层支撑 */
$adsmeta = (string) file_get_contents($root . '/app/AdsMeta.php');
ok('AdsMeta::status 提供 connected/token_state/accounts', str_contains($adsmeta, 'function status') && str_contains($adsmeta, "'accounts'"));
ok('AdsMeta::scanTokenExpiry 可被 cron 调用', str_contains($adsmeta, 'function scanTokenExpiry'));

/* 结构完整：锚点/div 平衡（防止未闭合 <a> 吞掉后续内容导致布局错乱） */
ok('dashboard.php 锚点标签平衡（无未闭合 <a>）', preg_match_all('/<a[\s>]/i', $dash) === preg_match_all('#</a>#i', $dash));
ok('dashboard.php div 标签平衡', preg_match_all('/<div[\s>]/i', $dash) === preg_match_all('#</div>#i', $dash));

fwrite(STDOUT, "\n========================\nPASS {$pass} / FAIL {$fail}\n");
if ($fail > 0) { foreach ($failures as $f) { fwrite(STDOUT, "  ✗ {$f}\n"); } exit(1); }
exit(0);
