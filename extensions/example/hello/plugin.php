<?php
/**
 * 示例扩展：演示扩展点怎么用。默认停用（后台「系统 → 扩展」里启用）。
 *
 * 可用扩展点（都在 Hooks 里注册，异常会被捕获并记日志，不会打挂站点）：
 *   page.html          filter  整页 HTML（前台）
 *   admin.nav.items    filter  后台导航分组（追加菜单项）
 *   admin.nav.top      filter  后台顶部导航
 *   analytics.event    filter  访问日志行（只能改 analytics_events 已有列）
 *   mcp.tools          filter  MCP 工具定义列表
 *   mcp.call           filter  接管 MCP 工具调用（返回 null 表示不处理）
 *   plugins.booted     emit    扩展加载完成（日志/初始化用）
 */
declare(strict_types=1);

if (!class_exists('Hooks')) {
    return;
}

// 1) 前台：在 </body> 前插一个隐藏标记，方便验证扩展生效
Hooks::on('page.html', static function (string $html, array $payload): string {
    $marker = '<div data-plugin="example/hello" style="display:none">hello</div>';
    if (str_contains($html, '</body>')) {
        return str_replace('</body>', $marker . '</body>', $html);
    }
    return $html . $marker;
}, 20);

// 2) 后台：系统分组里加一项（示例，不指向真实页面）
Hooks::on('admin.nav.items', static function (array $groups): array {
    foreach ($groups as $i => $g) {
        if ((string) ($g['key'] ?? '') === 'system') {
            $groups[$i]['items'][] = ['key' => 'example-hello', 'label' => '示例扩展', 'icon' => 'sparkles', 'href' => '#example-hello'];
        }
    }
    return $groups;
}, 20);

// 3) 访问日志：把示例页的流量打上 plugin 标签（只改已有列）
Hooks::on('analytics.event', static function (array $row): array {
    if (str_starts_with((string) ($row['path'] ?? ''), '/plugin-demo')) {
        $row['log_tag'] = 'plugin';
    }
    return $row;
}, 20);

// 4) MCP：声明一个只读工具
Hooks::on('mcp.tools', static function (array $tools): array {
    $tools[] = [
        'name' => 'plugin_hello',
        'description' => '示例扩展：返回 hello',
        'scope' => 'content:read',
        'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
    ];
    return $tools;
}, 20);

// 5) MCP：接管上面声明的工具
Hooks::on('mcp.call', static function ($out, array $payload) {
    if ((string) ($payload['name'] ?? '') === 'plugin_hello') {
        return ['hello' => 'world', 'plugin' => 'example/hello'];
    }
    return null;
}, 20);
