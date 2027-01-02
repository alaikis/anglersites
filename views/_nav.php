<?php
/**
 * 后台侧边栏导航数据（唯一事实来源）
 * 被 views/admin_shell.php 引入；图标 id 对应 views/_icons.php 中的 <symbol id="i-<icon>">。
 *
 * 分组原则：
 *   内容 = 数据生产（内容类型 → 文章 → 分类 → 素材）
 *   运营 = 运行时表现（响应、受众条件组、路由、统计）
 *   外观 = 呈现层（模板、域名）
 *   系统 = 配置与开发接入在
 * 置顶的 $navTop 不参与分组，作为首页入口单列。
 *
 * @var array $site
 */
$base = '/admin/s/' . $site['slug'];

$navTop = [
    ['key' => 'dashboard', 'label' => '仪表盘', 'icon' => 'grid', 'href' => $base],
    ['key' => 'setup', 'label' => '开通向导', 'icon' => 'check', 'href' => $base . '/setup'],
];

$navGroups = [
    [
        'key' => 'content',
        'icon' => 'file',
        'label' => '内容',
        'items' => [
            ['key' => 'ai',          'label' => 'AI 助手',   'icon' => 'sparkles', 'href' => $base . '/ai'],
            ['key' => 'entries',     'label' => '文章',     'icon' => 'file',   'href' => $base . '/posts'],
            ['key' => 'pages',       'label' => '页面',     'icon' => 'file',   'href' => $base . '/pages'],
            ['key' => 'media',       'label' => '媒体库',   'icon' => 'image',  'href' => $base . '/media'],
            ['key' => 'collections', 'label' => '内容类型', 'icon' => 'layers', 'href' => $base . '/collections'],
            ['key' => 'taxonomy',    'label' => '分类与标签', 'icon' => 'tag',  'href' => $base . '/taxonomy'],
        ],
    ],
    [
        'key' => 'ops',
        'icon' => 'branch',
        'label' => '运营',
        'items' => [
            ['key' => 'responses', 'label' => '动态响应', 'icon' => 'chat',   'href' => $base . '/responses'],
            ['key' => 'souls',     'label' => '受众条件组', 'icon' => 'users', 'href' => $base . '/souls'],
            ['key' => 'routes',    'label' => '短链路由', 'icon' => 'branch', 'href' => $base . '/routes'],
            ['key' => 'analytics', 'label' => '访问统计', 'icon' => 'chart',  'href' => $base . '/analytics'],
            ['key' => 'notifications', 'label' => '通知中心', 'icon' => 'bell', 'href' => $base . '/notifications'],
            ['key' => 'preview',   'label' => '测试面板', 'icon' => 'sparkles', 'href' => $base . '/preview'],
        ],
    ],
    [
        'key' => 'shop',
        'icon' => 'shop',
        'label' => '商城',
        'items' => [
            ['key' => 'shop-products', 'label' => '商品', 'icon' => 'shop', 'href' => $base . '/shop/products'],
            ['key' => 'shop-categories', 'label' => '分类', 'icon' => 'tag', 'href' => $base . '/shop/categories'],
            ['key' => 'shop-shipping', 'label' => '运费', 'icon' => 'layers', 'href' => $base . '/shop/shipping'],
            ['key' => 'shop-reviews', 'label' => '评价', 'icon' => 'chat', 'href' => $base . '/shop/reviews'],
            ['key' => 'shop-orders', 'label' => '订单', 'icon' => 'file', 'href' => $base . '/shop/orders'],
            ['key' => 'shop-customers', 'label' => '客户', 'icon' => 'users', 'href' => $base . '/shop/customers'],
            ['key' => 'shop-abandoned', 'label' => '弃单', 'icon' => 'bell', 'href' => $base . '/shop/abandoned'],
            ['key' => 'shop-report', 'label' => '销售报表', 'icon' => 'chart', 'href' => $base . '/shop/report'],
            ['key' => 'shop-coupons', 'label' => '优惠券', 'icon' => 'tag', 'href' => $base . '/shop/coupons'],
            ['key' => 'shop-gift-cards', 'label' => '礼品卡', 'icon' => 'gift', 'href' => $base . '/shop/gift-cards'],
            ['key' => 'shop-digital', 'label' => '数字商品', 'icon' => 'box', 'href' => $base . '/shop/digital'],
            ['key' => 'shop-bundles', 'label' => '捆绑销售', 'icon' => 'grid', 'href' => $base . '/shop/bundles'],
            ['key' => 'shop-subscriptions', 'label' => '订阅', 'icon' => 'repeat', 'href' => $base . '/shop/subscriptions'],
            ['key' => 'shop-settings', 'label' => '商城设置', 'icon' => 'settings', 'href' => $base . '/shop/settings'],
        ],
    ],
    [
        'key' => 'look',
        'icon' => 'palette',
        'label' => '外观',
        'items' => [
            ['key' => 'templates',    'label' => '模板外观', 'icon' => 'palette', 'href' => $base . '/templates'],
            ['key' => 'template-library', 'label' => '模板库', 'icon' => 'layers', 'href' => $base . '/templates/library'],
            ['key' => 'theme-templates', 'label' => '主题模板', 'icon' => 'palette', 'href' => $base . '/templates/theme'],
            ['key' => 'template-transfer', 'label' => '导入导出', 'icon' => 'branch', 'href' => $base . '/templates/transfer'],
            ['key' => 'page-designs', 'label' => '整页设计', 'icon' => 'grid',   'href' => $base . '/page-designs'],
            ['key' => 'domains',      'label' => '域名',     'icon' => 'globe',   'href' => $base . '/domains'],
        ],
    ],
    [
        'key' => 'system',
        'icon' => 'settings',
        'label' => '系统',
        'items' => [
            ['key' => 'settings', 'label' => '设置与令牌', 'icon' => 'settings', 'href' => $base . '/settings'],
            ['key' => 'i18n',     'label' => '多语言',     'icon' => 'globe',    'href' => $base . '/languages'],
            ['key' => 'access',   'label' => '访问控制',   'icon' => 'key',      'href' => $base . '/access'],
            ['key' => 'tokens',   'label' => 'API 令牌',   'icon' => 'key',      'href' => $base . '/settings#tokens'],
            ['key' => 'docs',     'label' => '使用文档',   'icon' => 'book',     'href' => $base . '/docs'],
            ['key' => 'plugins',  'label' => '扩展',       'icon' => 'sparkles', 'href' => $base . '/plugins'],
            ['key' => 'mcp',      'label' => 'MCP 端点',   'icon' => 'terminal', 'href' => '/mcp', 'external' => true],
        ],
    ],
];

// 扩展点：第三方扩展可追加导航项（结构与内置项相同：key/label/icon/href）
if (class_exists('Hooks')) {
    $navGroups = Hooks::filter('admin.nav.items', $navGroups, ['site' => $site]);
    $navTop = Hooks::filter('admin.nav.top', $navTop, ['site' => $site]);
}
