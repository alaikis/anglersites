<?php
/**
 * 每页顶部的一句话提示（唯一事实来源）
 *
 * 目的：新人进后台不需要看文档，看一眼就知道「这页能做什么、下一步点哪」。
 * 结构：key = 页面标识（与 _nav.php 的 key、Admin::ctx 的 active 对齐）
 *   what  = 这页能做什么（一句话，别写成功能清单）
 *   next  = 下一步去哪（1~3 个，path 是相对 /admin/s/{slug} 的后缀）
 *
 * @var string $active
 */
return (static function (string $active): array {
    $map = [
        'dashboard' => [
            'what' => '站点的总入口：今天来了多少人、有哪些草稿没发、最近改了什么。',
            'next' => [
                ['label' => '看开通向导', 'path' => '/setup'],
                ['label' => '写一条内容', 'path' => '/entries'],
            ],
        ],
        'setup' => [
            'what' => '四步把站开起来：建站 → 选皮肤 → 建第一条内容 → 绑域名。做完这四步，站就能对外用了。',
            'next' => [
                ['label' => '回仪表盘', 'path' => ''],
            ],
        ],
        'ai' => [
            'what' => '让 AI 帮你起草内容、拼页面块、整理素材；它交付的都是草稿，发不发由你点。',
            'next' => [
                ['label' => '看 AI 运行记录', 'path' => '/ai/runs'],
                ['label' => '去文章', 'path' => '/entries'],
            ],
        ],
        'collections' => [
            'what' => '内容类型 = 定义「一类页面长什么样」：有哪些字段、列表怎么排、详情怎么展示。',
            'next' => [
                ['label' => '建好类型去写文章', 'path' => '/entries'],
            ],
        ],
        'entries' => [
            'what' => '站点里所有页面和文章都在这：新建一条就等于多一个能访问的页面。',
            'next' => [
                ['label' => '调外观', 'path' => '/templates'],
                ['label' => '给访客看不同版本', 'path' => '/souls'],
            ],
        ],
        'pages' => [
            'what' => '独立页面（关于、联系、条款等），不走博客列表，每条都是一个可直接访问的固定页面。',
            'next' => [
                ['label' => '调外观', 'path' => '/templates'],
                ['label' => '看整页设计', 'path' => '/page-designs'],
            ],
        ],
        'taxonomy' => [
            'what' => '给内容分类、打标签，前台就能按类目和标签聚合出一批页面。',
            'next' => [
                ['label' => '回文章', 'path' => '/entries'],
            ],
        ],
        'media' => [
            'what' => '上传 APK、图片、视频、文件；上传后这里拿到的「标识」可以在响应和内容里引用。',
            'next' => [
                ['label' => '把文件挂到动态响应', 'path' => '/responses'],
            ],
        ],
        'responses' => [
            'what' => '决定访客最终拿到什么：下载包、落地页、还是跳转，并按条件分池、兜底轮换。',
            'next' => [
                ['label' => '给访客发短链', 'path' => '/routes'],
                ['label' => '看命中数据', 'path' => '/analytics'],
            ],
        ],
        'souls' => [
            'what' => '受众条件组 = 把一组访客条件存起来反复用，内容变体直接引用它，不用每条都重写。',
            'next' => [
                ['label' => '去文章挂内容变体', 'path' => '/entries'],
            ],
        ],
        'routes' => [
            'what' => '短链把 /r/名称 指到内容、下载或跳转，可以按地区、来源分流。',
            'next' => [
                ['label' => '配置响应槽', 'path' => '/responses'],
            ],
        ],
        'analytics' => [
            'what' => '看访客从哪来、用什么设备、哪条响应被命中；机器判定只用来统计和剔除，不参与内容选择。',
            'next' => [
                ['label' => '调整响应', 'path' => '/responses'],
            ],
        ],
        'templates' => [
            'what' => '选皮肤、调颜色字体宽度；改的是前台看起来的样子，不动内容本身。',
            'next' => [
                ['label' => '绑自己的域名', 'path' => '/domains'],
            ],
        ],
        'domains' => [
            'what' => '绑定自己的域名，前台才有对外地址；也可以先用系统给的地址看效果。',
            'next' => [
                ['label' => '回开通向导', 'path' => '/setup'],
            ],
        ],
        'settings' => [
            'what' => '站点名字、对外地址、联系信息这些基础设置，改完立刻生效。',
            'next' => [
                ['label' => '看使用文档', 'path' => '/docs'],
            ],
        ],
        'tokens' => [
            'what' => 'API 令牌给外部工具用；不要贴到公开地方，泄露了就在这里重发一个。',
            'next' => [
                ['label' => '看使用文档', 'path' => '/docs'],
            ],
        ],
        'docs' => [
            'what' => '所有页面和接口的说明书；遇到不会填的字段，回这里查。',
            'next' => [
                ['label' => '回仪表盘', 'path' => ''],
            ],
        ],
    ];

    if (isset($map[$active])) {
        return $map[$active];
    }
    // 子页面（文章编辑、模板编辑等）用所属主页面的一句话，避免出现空白条
    $fallback = [
        'entry' => 'entries',
        'collection' => 'collections',
        'template' => 'templates',
        'ai_' => 'ai',
        'response' => 'responses',
        'soul' => 'souls',
        'taxonomy' => 'taxonomy',
        'media' => 'media',
        'domain' => 'domains',
        'setting' => 'settings',
        'route' => 'routes',
        'analytics' => 'analytics',
    ];
    foreach ($fallback as $prefix => $target) {
        if (str_starts_with($active, (string) $prefix) && isset($map[$target])) {
            return $map[$target];
        }
    }
    return [
        'what' => '这里改的是本站点的设置和内容。',
        'next' => [
            ['label' => '回仪表盘', 'path' => ''],
        ],
    ];
})($active ?? '');
