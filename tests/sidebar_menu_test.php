<?php
/**
 * 后台侧边栏菜单回归测试：php tests/sidebar_menu_test.php
 *
 * 覆盖：
 *   1) 菜单渲染：aria-current / aria-controls / aria-label、navTop 外部链接、扩展项归一化与空分组过滤
 *   2) 无障碍：折叠态 flyout 键盘可开、移动端抽屉 inert/aria-hidden、Tab 焦点陷阱
 *   3) 状态：断点单一来源（--side-narrow）、首屏提前恢复侧栏/分组折叠状态、按站点命名空间 + 兼容旧 key
 *   4) 交互：折叠态点击图标不写分组折叠偏好、flyout 视口边界修正
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';

$pass = 0;
$fail = 0;
$failures = [];

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        fwrite(STDOUT, "PASS  {$name}\n");
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? ' | ' . $detail : '');
    fwrite(STDOUT, "FAIL  {$name}" . ($detail !== '' ? '  ' . $detail : '') . "\n");
}

$site = ['slug' => 'demo'];
$active = 'entries';
$navTop = [
    ['key' => 'dashboard', 'label' => '仪表盘', 'icon' => 'grid', 'href' => '/admin/s/demo'],
    ['key' => 'ext', 'label' => '外部链接', 'href' => 'https://example.test', 'external' => true],
    ['key' => 'bad-top', 'label' => '缺 href 顶部项'],
];
$navGroups = [
    [
        'key' => 'content',
        'icon' => 'file',
        'label' => '内容',
        'items' => [
            ['key' => 'entries', 'label' => '文章', 'icon' => 'file', 'href' => '/admin/s/demo/posts'],
            ['key' => 'bad-item', 'label' => '缺 href 子项'],
        ],
    ],
    ['key' => 'broken', 'label' => '空分组', 'items' => [['key' => 'x']]],
    ['key' => 'ops', 'label' => '运营', 'items' => [['key' => 'routes', 'href' => '/admin/s/demo/routes']]],
];

ob_start();
include $root . '/views/_sidebar.php';
$html = (string) ob_get_clean();

// 1) 渲染与归一化
ok('sidebar 带 aria-label 与 data-site', str_contains($html, 'aria-label="后台导航"') && str_contains($html, 'data-site="demo"'));
ok('当前项有 active + aria-current + aria-label', (bool) preg_match('/class="nav-item active"[^>]*href="\/admin\/s\/demo\/posts"[^>]*aria-current="page"/', $html) && str_contains($html, 'aria-label="文章"'));
ok('分组头有 aria-controls 且 body 有对应 id', str_contains($html, 'aria-controls="nav-group-body-content"') && str_contains($html, 'id="nav-group-body-content"'));
ok('顶部项支持 external 新窗口打开', str_contains($html, 'href="https://example.test"') && str_contains($html, 'target="_blank"'));
ok('缺 href 的非法项被过滤', !str_contains($html, '缺 href') && !str_contains($html, 'data-group="bad-top"'));
ok('空分组被过滤', !str_contains($html, '空分组') && !str_contains($html, 'data-group="broken"'));
ok('缺 icon 的分组/项兜底 i-file', str_contains($html, 'href="#i-file"'));

// 2) 静态实现检查
$css = (string) file_get_contents($root . '/public/assets/app.css');
$js = (string) file_get_contents($root . '/public/assets/admin.js');
$shell = (string) file_get_contents($root . '/views/admin_shell.php');

ok('CSS 折叠态 flyout 支持 focus-within 与点击 open', str_contains($css, '.nav-group:focus-within .nav-group-body') && str_contains($css, '.nav-group.open .nav-group-body'));
ok('CSS 用 --side-narrow 暴露断点（JS 单一来源）', str_contains($css, '--side-narrow:0') && str_contains($css, '--side-narrow:1'));
ok('JS 从 CSS 变量读断点，不再硬编码 960px', str_contains($js, '--side-narrow') && !preg_match('/max-width:\s*960px/', $js));
ok('JS 折叠态点击图标切换 flyout 且不写分组偏好', str_contains($js, "isRail()") && str_contains($js, 'willOpen') && str_contains($js, 'positionFlyout'));
ok('JS 做 flyout 视口边界修正', str_contains($js, '--flyout-top') && str_contains($js, 'getBoundingClientRect'));
ok('JS 管理移动端抽屉 inert 与 aria-hidden', str_contains($js, "'inert'") && str_contains($js, "'aria-hidden'"));
ok('JS 提供 Tab 焦点陷阱与焦点归还', str_contains($js, "ev.key === 'Tab'") && str_contains($js, 'closeMobileNav(true)'));
ok('JS 分组偏好按站点命名空间且兼容旧 key', str_contains($js, 'sidebarSite()') && str_contains($js, 'legacyKey'));
ok('HTML 首屏前恢复侧栏展开偏好', str_contains($shell, 'side-pref-open') && str_contains($shell, 'anglersites.sidebar'));
ok('HTML 首屏前恢复分组折叠状态', str_contains($shell, 'anglersites.nav.') && str_contains($shell, 'nav-group-head'));
ok('CSS 清理未使用 .side-fill', !str_contains($css, '.side-fill'));
ok('侧栏折叠态样式合并为单处（无尾部重复 flyout 块）', substr_count($css, 'body.side-collapsed .sidebar .nav-group .nav-group-body{display:none}') === 1);

fwrite(STDOUT, "\n---- {$pass} passed, {$fail} failed ----\n");
if ($fail > 0) {
    foreach ($failures as $f) {
        fwrite(STDOUT, "  - {$f}\n");
    }
    exit(1);
}
exit(0);
