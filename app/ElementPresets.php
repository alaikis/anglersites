<?php
declare(strict_types=1);

/* ============================================================
 * Elementor 常规模板库（内置预设）
 *
 * 通用页面/区块预设，不绑定任何具体站点；编辑器配置端点下发，
 * 插入时由前端重新生成节点 ID，可再存为模板库自定义模板。
 * ============================================================ */

final class ElementPresets
{
    /**
     * @return array<int,array{id:string,name:string,type:string,desc:string,doc:array}>
     */
    public static function all(): array
    {
        $out = [];
        foreach (self::raw() as $preset) {
            try {
                $doc = ElementDocument::normalizeDoc($preset['doc']);
            } catch (Throwable) {
                continue;
            }
            if (($doc['sections'] ?? []) === []) {
                continue;
            }
            $out[] = [
                'id' => (string) $preset['id'],
                'name' => (string) $preset['name'],
                'type' => (string) $preset['type'],
                'desc' => (string) $preset['desc'],
                'doc' => $doc,
            ];
        }
        return $out;
    }

    public static function get(string $id): ?array
    {
        foreach (self::all() as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    private static function section(array $columns, array $settings = []): array
    {
        $cols = [];
        foreach ($columns as $i => $col) {
            $cols[] = [
                'id' => 'col_pre_' . $col['id'],
                'width' => (int) ($col['width'] ?? 1),
                'blocks' => $col['blocks'],
            ];
        }
        return [
            'id' => 'sec_pre_' . ($settings['id'] ?? 'main'),
            'settings' => array_diff_key($settings, ['id' => true]),
            'columns' => $cols,
        ];
    }

    private static function blk(string $id, string $type, array $data, array $style = []): array
    {
        $b = ['id' => 'blk_pre_' . $id, 'type' => $type, 'data' => $data];
        if ($style !== []) {
            $b['style'] = $style;
        }
        return $b;
    }

    private static function raw(): array
    {
        $hero = [
            'id' => 'hero-split',
            'name' => 'Hero 裂变首屏（左文右图）',
            'type' => 'section',
            'desc' => '主标题 + 副标题 + 行动按钮 + 配图，两列布局',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'l', 'width' => 1, 'blocks' => [
                    self::blk('h_title', 'heading', ['text' => '把好物传递给下一个人', 'level' => '2', 'anchor' => '']),
                    self::blk('h_sub', 'paragraph', ['text' => "轻量发布、可信交易、快速成交。\n用一句话讲清你的核心价值。", 'size' => 'lg']),
                    self::blk('h_btn', 'button', ['text' => '立即开始', 'url' => '#', 'style' => 'solid', 'size' => 'lg', 'align' => 'left']),
                ]],
                ['id' => 'r', 'width' => 1, 'blocks' => [
                    self::blk('h_img', 'image', ['src' => '', 'alt' => 'Hero 配图', 'caption' => '', 'link' => '', 'width' => 'normal']),
                ]],
            ], ['id' => 'hero', 'bg' => '#ffffff', 'padding' => '72 0', 'max_width' => 1160, 'gap' => 16])]],
        ];

        $features = [
            'id' => 'features-3',
            'name' => '三栏核心卖点',
            'type' => 'section',
            'desc' => '3 个图标说明卡并排展示核心价值',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'c1', 'width' => 1, 'blocks' => [self::blk('f1', 'icon_box', ['symbol' => '⚡', 'title' => '快速上手', 'text' => '几分钟完成配置，无需开发。', 'link' => '', 'link_text' => '', 'align' => 'left'])]],
                ['id' => 'c2', 'width' => 1, 'blocks' => [self::blk('f2', 'icon_box', ['symbol' => '🛡', 'title' => '安全可信', 'text' => '全程受控与校验，守护每一次操作。', 'link' => '', 'link_text' => '', 'align' => 'left'])]],
                ['id' => 'c3', 'width' => 1, 'blocks' => [self::blk('f3', 'icon_box', ['symbol' => '📈', 'title' => '持续增长', 'text' => '数据驱动优化，让效果可衡量。', 'link' => '', 'link_text' => '', 'align' => 'left'])]],
            ], ['id' => 'features', 'bg' => '#f9fafb', 'padding' => '56 0', 'max_width' => 1160, 'gap' => 16])]],
        ];

        $mediaText = [
            'id' => 'image-text',
            'name' => '图文介绍（左图右文）',
            'type' => 'section',
            'desc' => '图片与标题、正文、按钮组合，适合产品/服务介绍',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'l', 'width' => 1, 'blocks' => [
                    self::blk('it_img', 'image', ['src' => '', 'alt' => '介绍图片', 'caption' => '', 'link' => '', 'width' => 'normal']),
                ]],
                ['id' => 'r', 'width' => 1, 'blocks' => [
                    self::blk('it_title', 'heading', ['text' => '为什么选择我们', 'level' => '2', 'anchor' => '']),
                    self::blk('it_text', 'paragraph', ['text' => '在这里描述你的产品优势、服务流程或品牌故事。', 'size' => '']),
                    self::blk('it_btn', 'button', ['text' => '了解更多', 'url' => '#', 'style' => 'outline', 'size' => 'md', 'align' => 'left']),
                ]],
            ], ['id' => 'imagetext', 'bg' => '#ffffff', 'padding' => '56 0', 'max_width' => 1160, 'gap' => 20])]],
        ];

        $stats = [
            'id' => 'stats-4',
            'name' => '数据统计四栏',
            'type' => 'section',
            'desc' => '4 个数字指标，突出成果与规模',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'c1', 'width' => 1, 'blocks' => [self::blk('s1', 'counter', ['end' => 120, 'prefix' => '', 'suffix' => '+', 'title' => '服务客户'])]],
                ['id' => 'c2', 'width' => 1, 'blocks' => [self::blk('s2', 'counter', ['end' => 98, 'prefix' => '', 'suffix' => '%', 'title' => '满意度'])]],
                ['id' => 'c3', 'width' => 1, 'blocks' => [self::blk('s3', 'counter', ['end' => 24, 'prefix' => '', 'suffix' => 'h', 'title' => '响应时间'])]],
                ['id' => 'c4', 'width' => 1, 'blocks' => [self::blk('s4', 'counter', ['end' => 12, 'prefix' => '', 'suffix' => '年', 'title' => '行业经验'])]],
            ], ['id' => 'stats', 'bg' => '#111827', 'padding' => '48 0', 'max_width' => 1160, 'gap' => 12])]],
        ];

        $testimonials = [
            'id' => 'testimonials-2',
            'name' => '用户评价两栏',
            'type' => 'section',
            'desc' => '两条客户评价并排，含头像与星级',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'c1', 'width' => 1, 'blocks' => [self::blk('t1', 'testimonial', ['quote' => '用了一周，成交效率明显提升，操作也很简单。', 'author' => '李女士', 'role' => '自由卖家', 'avatar' => '', 'rating' => 5])]],
                ['id' => 'c2', 'width' => 1, 'blocks' => [self::blk('t2', 'testimonial', ['quote' => '页面清爽、发布很快，客户反馈非常正面。', 'author' => '王先生', 'role' => '小店主', 'avatar' => '', 'rating' => 5])]],
            ], ['id' => 'testimonials', 'bg' => '#ffffff', 'padding' => '56 0', 'max_width' => 1040, 'gap' => 16])]],
        ];

        $pricing = [
            'id' => 'pricing-3',
            'name' => '套餐价格三栏',
            'type' => 'section',
            'desc' => '基础 / 标准 / 高级三档套餐',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'c1', 'width' => 1, 'blocks' => [self::blk('p1', 'price_table', ['title' => '基础版', 'price' => '¥0', 'period' => '/月', 'features' => [['text' => '基础功能'], ['text' => '1 个站点']], 'button_text' => '免费开始', 'button_url' => '#'])]],
                ['id' => 'c2', 'width' => 1, 'blocks' => [self::blk('p2', 'price_table', ['title' => '标准版', 'price' => '¥99', 'period' => '/月', 'features' => [['text' => '全部基础功能'], ['text' => '5 个站点'], ['text' => '优先支持']], 'button_text' => '立即订阅', 'button_url' => '#'])]],
                ['id' => 'c3', 'width' => 1, 'blocks' => [self::blk('p3', 'price_table', ['title' => '高级版', 'price' => '¥299', 'period' => '/月', 'features' => [['text' => '全部标准功能'], ['text' => '不限站点'], ['text' => '专属顾问']], 'button_text' => '联系销售', 'button_url' => '#'])]],
            ], ['id' => 'pricing', 'bg' => '#f9fafb', 'padding' => '56 0', 'max_width' => 1080, 'gap' => 16])]],
        ];

        $faq = [
            'id' => 'faq-list',
            'name' => '常见问题 FAQ',
            'type' => 'section',
            'desc' => '标题 + 可折叠问答列表',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'c1', 'width' => 1, 'blocks' => [
                    self::blk('fq_title', 'heading', ['text' => '常见问题', 'level' => '2', 'anchor' => 'faq']),
                    self::blk('fq_list', 'faq', ['items' => [
                        ['q' => '如何开始使用？', 'a' => '点击页面按钮完成注册即可开始。'],
                        ['q' => '支持哪些设备？', 'a' => '支持手机、平板和桌面浏览器。'],
                        ['q' => '可以随时取消吗？', 'a' => '可以，在账户设置中一键管理订阅。'],
                    ]]),
                ]],
            ], ['id' => 'faq', 'bg' => '#ffffff', 'padding' => '56 0', 'max_width' => 860, 'gap' => 0])]],
        ];

        $cta = [
            'id' => 'cta-banner',
            'name' => '行动号召横幅 CTA',
            'type' => 'section',
            'desc' => '标题 + 说明 + 按钮，引导转化',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'c1', 'width' => 1, 'blocks' => [
                    self::blk('cta_main', 'cta', ['title' => '准备好开始了吗？', 'text' => '现在加入，几分钟内上线你的第一个页面。', 'button_text' => '免费试用', 'button_url' => '#', 'style' => 'solid']),
                ]],
            ], ['id' => 'cta', 'bg' => '#eef2ff', 'padding' => '48 0', 'max_width' => 960, 'gap' => 0])]],
        ];

        $contact = [
            'id' => 'contact-section',
            'name' => '联系我们（左文右表单）',
            'type' => 'section',
            'desc' => '联系方式说明 + 联系表单',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'l', 'width' => 1, 'blocks' => [
                    self::blk('ct_title', 'heading', ['text' => '联系我们', 'level' => '2', 'anchor' => 'contact']),
                    self::blk('ct_text', 'paragraph', ['text' => '有任何问题或合作意向，填写表单我们会尽快回复。', 'size' => '']),
                    self::blk('ct_list', 'list', ['items' => [['text' => '工作日 9:00 - 18:00'], ['text' => '支持邮件与在线留言']]]),
                ]],
                ['id' => 'r', 'width' => 1, 'blocks' => [
                    self::blk('ct_form', 'contact_form', ['title' => '发送消息']),
                ]],
            ], ['id' => 'contact', 'bg' => '#f9fafb', 'padding' => '56 0', 'max_width' => 1040, 'gap' => 20])]],
        ];

        $gallery = [
            'id' => 'gallery-showcase',
            'name' => '图片展示画廊',
            'type' => 'section',
            'desc' => '标题 + 图片网格，适合作品/商品展示',
            'doc' => ['version' => 2, 'sections' => [self::section([
                ['id' => 'c1', 'width' => 1, 'blocks' => [
                    self::blk('g_title', 'heading', ['text' => '精选展示', 'level' => '2', 'anchor' => 'gallery']),
                    self::blk('g_items', 'gallery', ['columns' => 3, 'items' => [
                        ['src' => '', 'alt' => '展示图 1'],
                        ['src' => '', 'alt' => '展示图 2'],
                        ['src' => '', 'alt' => '展示图 3'],
                    ]]),
                ]],
            ], ['id' => 'gallery', 'bg' => '#ffffff', 'padding' => '56 0', 'max_width' => 1080, 'gap' => 0])]],
        ];

        return [$hero, $features, $mediaText, $stats, $testimonials, $pricing, $faq, $cta, $contact, $gallery];
    }
}
