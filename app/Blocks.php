<?php
declare(strict_types=1);

/* ============================================================
 * 块编辑器：组件库 + 文档渲染 + 组件级分身
 *
 * 数据落在 entries.data_json 的 `_blocks` 键里，结构：
 *   {"_blocks": [{"id":"blk_xxx","type":"heading","data":{...}}, ...], "_blocks_rev": 3}
 * 每个块的 id 就是分身钥匙：variants 表里 target=block / target_ref=<块 id>
 * 的变体一旦命中，就用它的 payload_json 覆盖该块字段（含 `type` 可换组件）。
 *
 * 契约：
 *   - 组件类型白名单在 defs()，未知类型一律拒绝，不猜。
 *   - 所有文本渲染走 Str::h / Render::inline，raw HTML 组件走 Render::sanitizeHtml。
 *   - 渲染结果与原条目正文保持同一入口（Render::entryBody 优先读块文档）。
 * ============================================================ */

final class Blocks
{
    public const VERSION = 1;
    public const MAX_BLOCKS = 300;
    public const MAX_BYTES = 240000;

    /* ---------------- 组件库定义 ---------------- */

    /**
     * 组件定义。group 用于后台选择器分组，fields 决定表单与清洗规则。
     * field type: text / textarea / richtext / html / image / url / number /
     *             boolean / select / color / range / list
     */
    public static function defs(): array
    {
        return [
            'hero' => [
                'label' => '首屏横幅',
                'group' => '排版',
                'icon' => 'hero',
                'desc' => '大标题 + 一句话 + 按钮，用来开篇表态',
                'fields' => [
                    ['key' => 'title', 'label' => '主标题', 'type' => 'text', 'max' => 120, 'required' => true],
                    ['key' => 'subtitle', 'label' => '副标题', 'type' => 'textarea', 'max' => 300],
                    ['key' => 'image', 'label' => '背景图', 'type' => 'image'],
                    ['key' => 'button_text', 'label' => '按钮文字', 'type' => 'text', 'max' => 30],
                    ['key' => 'button_url', 'label' => '按钮链接', 'type' => 'url'],
                    ['key' => 'align', 'label' => '对齐', 'type' => 'select', 'options' => ['left' => '靠左', 'center' => '居中']],
                ],
            ],
            'heading' => [
                'label' => '标题',
                'group' => '排版',
                'icon' => 'heading',
                'desc' => '段落小标题',
                'fields' => [
                    ['key' => 'text', 'label' => '标题文字', 'type' => 'text', 'max' => 160, 'required' => true],
                    ['key' => 'level', 'label' => '级别', 'type' => 'select', 'options' => ['2' => 'H2', '3' => 'H3', '4' => 'H4']],
                    ['key' => 'anchor', 'label' => '锚点（可留空）', 'type' => 'text', 'max' => 40],
                ],
            ],
            'paragraph' => [
                'label' => '段落',
                'group' => '排版',
                'icon' => 'text',
                'desc' => '普通正文，支持换行与行内代码',
                'fields' => [
                    ['key' => 'text', 'label' => '正文', 'type' => 'textarea', 'max' => 8000, 'required' => true],
                    ['key' => 'size', 'label' => '字号', 'type' => 'select', 'options' => ['' => '默认', 'lg' => '大一点', 'sm' => '小一点']],
                ],
            ],
            'richtext' => [
                'label' => '富文本',
                'group' => '排版',
                'icon' => 'rich',
                'desc' => '带格式的正文段，HTML 会按白名单净化',
                'fields' => [
                    ['key' => 'html', 'label' => '内容', 'type' => 'richtext', 'max' => 40000, 'required' => true],
                ],
            ],
            'image' => [
                'label' => '图片',
                'group' => '媒体',
                'icon' => 'image',
                'desc' => '单张图，可带说明与链接',
                'fields' => [
                    ['key' => 'src', 'label' => '图片地址', 'type' => 'image', 'required' => true],
                    ['key' => 'alt', 'label' => '替代文字', 'type' => 'text', 'max' => 160],
                    ['key' => 'caption', 'label' => '图注', 'type' => 'text', 'max' => 200],
                    ['key' => 'link', 'label' => '点击跳转', 'type' => 'url'],
                    ['key' => 'width', 'label' => '宽度', 'type' => 'select', 'options' => ['normal' => '正文宽', 'wide' => '宽一点', 'full' => '通栏']],
                ],
            ],
            'gallery' => [
                'label' => '图库',
                'group' => '媒体',
                'icon' => 'gallery',
                'desc' => '多张图并排',
                'fields' => [
                    ['key' => 'columns', 'label' => '每行几张', 'type' => 'number', 'min' => 1, 'max' => 4],
                    ['key' => 'items', 'label' => '图片', 'type' => 'list', 'max_items' => 24, 'item' => [
                        ['key' => 'src', 'label' => '图片地址', 'type' => 'image'],
                        ['key' => 'alt', 'label' => '替代文字', 'type' => 'text', 'max' => 160],
                    ]],
                ],
            ],
            'video' => [
                'label' => '视频',
                'group' => '媒体',
                'icon' => 'video',
                'desc' => '视频文件或外链地址',
                'fields' => [
                    ['key' => 'src', 'label' => '视频地址', 'type' => 'url', 'required' => true],
                    ['key' => 'poster', 'label' => '封面图', 'type' => 'image'],
                    ['key' => 'caption', 'label' => '说明', 'type' => 'text', 'max' => 200],
                ],
            ],
            'quote' => [
                'label' => '引用',
                'group' => '排版',
                'icon' => 'quote',
                'desc' => '一段引文，可署名，可带出处链接',
                'fields' => [
                    ['key' => 'text', 'label' => '引文', 'type' => 'textarea', 'max' => 1200, 'required' => true],
                    ['key' => 'cite', 'label' => '署名', 'type' => 'text', 'max' => 80],
                    ['key' => 'cite_url', 'label' => '出处链接', 'type' => 'url'],
                ],
            ],
            'list' => [
                'label' => '列表',
                'group' => '排版',
                'icon' => 'list',
                'desc' => '有序或无序列表',
                'fields' => [
                    ['key' => 'ordered', 'label' => '用数字编号', 'type' => 'boolean'],
                    ['key' => 'items', 'label' => '条目', 'type' => 'list', 'max_items' => 40, 'item' => [
                        ['key' => 'text', 'label' => '文字', 'type' => 'text', 'max' => 300],
                    ]],
                ],
            ],
            'table' => [
                'label' => '表格',
                'group' => '数据',
                'icon' => 'table',
                'desc' => '对比、参数、价位都用它',
                'fields' => [
                    ['key' => 'head', 'label' => '表头（逗号隔开）', 'type' => 'text', 'max' => 400],
                    ['key' => 'rows', 'label' => '数据行', 'type' => 'list', 'max_items' => 40, 'item' => [
                        ['key' => 'cells', 'label' => '这一行（竖线隔开）', 'type' => 'text', 'max' => 600],
                    ]],
                ],
            ],
            'cards' => [
                'label' => '卡片组',
                'group' => '数据',
                'icon' => 'cards',
                'desc' => '两到四张并列小卡',
                'fields' => [
                    ['key' => 'items', 'label' => '卡片', 'type' => 'list', 'max_items' => 8, 'item' => [
                        ['key' => 'title', 'label' => '卡片标题', 'type' => 'text', 'max' => 80],
                        ['key' => 'text', 'label' => '卡片正文', 'type' => 'textarea', 'max' => 400],
                        ['key' => 'image', 'label' => '配图', 'type' => 'image'],
                        ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                    ]],
                ],
            ],
            'cta' => [
                'label' => '行动号召',
                'group' => '营销',
                'icon' => 'cta',
                'desc' => '一句号召 + 按钮',
                'fields' => [
                    ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 120],
                    ['key' => 'text', 'label' => '说明', 'type' => 'textarea', 'max' => 400],
                    ['key' => 'button_text', 'label' => '按钮文字', 'type' => 'text', 'max' => 30, 'required' => true],
                    ['key' => 'button_url', 'label' => '按钮链接', 'type' => 'url', 'required' => true],
                    ['key' => 'style', 'label' => '样式', 'type' => 'select', 'options' => ['solid' => '实心', 'outline' => '描边']],
                ],
            ],
            'faq' => [
                'label' => '问答',
                'group' => '营销',
                'icon' => 'faq',
                'desc' => '折叠问答，适合售前',
                'fields' => [
                    ['key' => 'items', 'label' => '问题', 'type' => 'list', 'max_items' => 30, 'item' => [
                        ['key' => 'q', 'label' => '问', 'type' => 'text', 'max' => 200],
                        ['key' => 'a', 'label' => '答', 'type' => 'textarea', 'max' => 1200],
                    ]],
                ],
            ],
            'notice' => [
                'label' => '提示条',
                'group' => '营销',
                'icon' => 'notice',
                'desc' => '一句提醒，别写太长',
                'fields' => [
                    ['key' => 'text', 'label' => '内容', 'type' => 'textarea', 'max' => 600, 'required' => true],
                    ['key' => 'tone', 'label' => '语气', 'type' => 'select', 'options' => ['info' => '说明', 'tip' => '建议', 'warn' => '注意']],
                ],
            ],
            'divider' => [
                'label' => '分隔线',
                'group' => '排版',
                'icon' => 'divider',
                'desc' => '喘口气',
                'fields' => [
                    ['key' => 'style', 'label' => '样式', 'type' => 'select', 'options' => ['line' => '细线', 'space' => '留白', 'dots' => '点点点']],
                ],
            ],
            'html' => [
                'label' => '自定义 HTML',
                'group' => '高级',
                'icon' => 'html',
                'desc' => '可改源码；默认按白名单净化，勾选「原样输出」才放行 style/script',
                'fields' => [
                    ['key' => 'html', 'label' => 'HTML 源码', 'type' => 'html', 'max' => 30000, 'required' => true],
                    ['key' => 'js', 'label' => '自定义 JS（进阶，直接执行，包在 IIFE 里）', 'type' => 'code', 'max' => 20000],
                    ['key' => 'allow_raw', 'label' => '原样输出（不套白名单，允许 style / script / 内联事件）', 'type' => 'boolean'],
                    ['key' => 'note', 'label' => '给自己留个备注', 'type' => 'text', 'max' => 120],
                ],
            ],
            /* ===== Elementor 标准控件补齐 ===== */
            'button' => [
                'label' => '按钮', 'group' => '排版', 'icon' => 'button', 'desc' => '独立按钮，三种样式与尺寸',
                'fields' => [
                    ['key' => 'text', 'label' => '按钮文字', 'type' => 'text', 'max' => 60, 'required' => true],
                    ['key' => 'url', 'label' => '链接', 'type' => 'url'],
                    ['key' => 'style', 'label' => '样式', 'type' => 'select', 'options' => ['solid' => '实心', 'outline' => '描边', 'link' => '文字链接']],
                    ['key' => 'size', 'label' => '尺寸', 'type' => 'select', 'options' => ['sm' => '小', 'md' => '中', 'lg' => '大']],
                    ['key' => 'align', 'label' => '对齐', 'type' => 'select', 'options' => ['left' => '靠左', 'center' => '居中', 'right' => '靠右']],
                ],
            ],
            'spacer' => [
                'label' => '间距', 'group' => '排版', 'icon' => 'spacer', 'desc' => '纵向留白',
                'fields' => [
                    ['key' => 'height', 'label' => '高度（px）', 'type' => 'number', 'min' => 4, 'max' => 300],
                ],
            ],
            'icon' => [
                'label' => '图标', 'group' => '排版', 'icon' => 'icon', 'desc' => '单个符号 / 字符图标，可加链接',
                'fields' => [
                    ['key' => 'symbol', 'label' => '符号', 'type' => 'text', 'max' => 8],
                    ['key' => 'size', 'label' => '字号（px）', 'type' => 'number', 'min' => 12, 'max' => 160],
                    ['key' => 'align', 'label' => '对齐', 'type' => 'select', 'options' => ['left' => '靠左', 'center' => '居中', 'right' => '靠右']],
                    ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                ],
            ],
            'image_box' => [
                'label' => '图文框', 'group' => '排版', 'icon' => 'image_box', 'desc' => '图片 + 标题 + 文案',
                'fields' => [
                    ['key' => 'image', 'label' => '图片', 'type' => 'image'],
                    ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 100],
                    ['key' => 'text', 'label' => '说明', 'type' => 'textarea', 'max' => 500],
                    ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                    ['key' => 'link_text', 'label' => '链接文字', 'type' => 'text', 'max' => 30],
                    ['key' => 'align', 'label' => '对齐', 'type' => 'select', 'options' => ['left' => '靠左', 'center' => '居中']],
                ],
            ],
            'icon_box' => [
                'label' => '图标框', 'group' => '排版', 'icon' => 'icon_box', 'desc' => '图标 + 标题 + 文案',
                'fields' => [
                    ['key' => 'symbol', 'label' => '符号', 'type' => 'text', 'max' => 8],
                    ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 100],
                    ['key' => 'text', 'label' => '说明', 'type' => 'textarea', 'max' => 500],
                    ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                    ['key' => 'link_text', 'label' => '链接文字', 'type' => 'text', 'max' => 30],
                    ['key' => 'align', 'label' => '对齐', 'type' => 'select', 'options' => ['left' => '靠左', 'center' => '居中']],
                ],
            ],
            'icon_list' => [
                'label' => '图标列表', 'group' => '排版', 'icon' => 'icon_list', 'desc' => '带符号的要点清单',
                'fields' => [
                    ['key' => 'items', 'label' => '条目', 'type' => 'list', 'max_items' => 20, 'item' => [
                        ['key' => 'symbol', 'label' => '符号', 'type' => 'text', 'max' => 8],
                        ['key' => 'text', 'label' => '文字', 'type' => 'text', 'max' => 300],
                        ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                    ]],
                ],
            ],
            'star_rating' => [
                'label' => '星级评分', 'group' => '排版', 'icon' => 'star_rating', 'desc' => '1–5 星',
                'fields' => [
                    ['key' => 'rating', 'label' => '星数', 'type' => 'number', 'min' => 1, 'max' => 5],
                    ['key' => 'label', 'label' => '说明文字', 'type' => 'text', 'max' => 60],
                ],
            ],
            'text_path' => [
                'label' => '路径文字', 'group' => '排版', 'icon' => 'text_path', 'desc' => '描边大字 / 装饰标题',
                'fields' => [
                    ['key' => 'text', 'label' => '文字', 'type' => 'text', 'max' => 120, 'required' => true],
                    ['key' => 'size', 'label' => '字号（px）', 'type' => 'number', 'min' => 16, 'max' => 140],
                    ['key' => 'align', 'label' => '对齐', 'type' => 'select', 'options' => ['left' => '靠左', 'center' => '居中', 'right' => '靠右']],
                ],
            ],
            'menu_anchor' => [
                'label' => '锚点', 'group' => '排版', 'icon' => 'menu_anchor', 'desc' => '页内跳转目标（#id）',
                'fields' => [
                    ['key' => 'anchor', 'label' => '锚点 ID', 'type' => 'text', 'max' => 40, 'required' => true],
                ],
            ],
            'progress' => [
                'label' => '进度条', 'group' => '排版', 'icon' => 'progress', 'desc' => '技能 / 目标完成度',
                'fields' => [
                    ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 80],
                    ['key' => 'percent', 'label' => '百分比（0-100）', 'type' => 'number', 'min' => 0, 'max' => 100],
                    ['key' => 'show_percent', 'label' => '显示百分比', 'type' => 'boolean'],
                    ['key' => 'tone', 'label' => '颜色', 'type' => 'select', 'options' => ['accent' => '主色', 'success' => '绿色', 'warn' => '橙色']],
                ],
            ],
            'counter' => [
                'label' => '计数器', 'group' => '排版', 'icon' => 'counter', 'desc' => '数据数字 + 后缀 + 标题',
                'fields' => [
                    ['key' => 'end', 'label' => '数字', 'type' => 'number', 'min' => 0, 'max' => 1000000000],
                    ['key' => 'prefix', 'label' => '前缀', 'type' => 'text', 'max' => 16],
                    ['key' => 'suffix', 'label' => '后缀', 'type' => 'text', 'max' => 16],
                    ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 80],
                ],
            ],
            'accordion' => [
                'label' => '折叠面板', 'group' => '排版', 'icon' => 'accordion', 'desc' => '多条可展开内容',
                'fields' => [
                    ['key' => 'items', 'label' => '面板', 'type' => 'list', 'max_items' => 20, 'item' => [
                        ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 120],
                        ['key' => 'content', 'label' => '内容', 'type' => 'textarea', 'max' => 2000],
                    ]],
                    ['key' => 'open_first', 'label' => '默认展开第一项', 'type' => 'boolean'],
                ],
            ],
            'toggle' => [
                'label' => '开关折叠', 'group' => '排版', 'icon' => 'toggle', 'desc' => '紧凑折叠列表',
                'fields' => [
                    ['key' => 'items', 'label' => '条目', 'type' => 'list', 'max_items' => 20, 'item' => [
                        ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 120],
                        ['key' => 'content', 'label' => '内容', 'type' => 'textarea', 'max' => 2000],
                    ]],
                    ['key' => 'open_first', 'label' => '默认展开第一项', 'type' => 'boolean'],
                ],
            ],
            'tabs' => [
                'label' => '标签页', 'group' => '排版', 'icon' => 'tabs', 'desc' => '多标签切换内容（纯 CSS）',
                'fields' => [
                    ['key' => 'items', 'label' => '标签', 'type' => 'list', 'max_items' => 12, 'item' => [
                        ['key' => 'title', 'label' => '标签名', 'type' => 'text', 'max' => 60],
                        ['key' => 'content', 'label' => '内容', 'type' => 'textarea', 'max' => 2000],
                    ]],
                ],
            ],
            'table_of_contents' => [
                'label' => '目录', 'group' => '排版', 'icon' => 'table_of_contents', 'desc' => '页内锚点目录',
                'fields' => [
                    ['key' => 'title', 'label' => '目录标题', 'type' => 'text', 'max' => 60],
                    ['key' => 'items', 'label' => '条目', 'type' => 'list', 'max_items' => 30, 'item' => [
                        ['key' => 'label', 'label' => '名称', 'type' => 'text', 'max' => 120],
                        ['key' => 'anchor', 'label' => '锚点 ID', 'type' => 'text', 'max' => 60],
                    ]],
                ],
            ],
            'image_carousel' => [
                'label' => '图片轮播', 'group' => '媒体', 'icon' => 'image_carousel', 'desc' => '横向滑动图片组',
                'fields' => [
                    ['key' => 'visible', 'label' => '可见张数', 'type' => 'number', 'min' => 1, 'max' => 4],
                    ['key' => 'items', 'label' => '图片', 'type' => 'list', 'max_items' => 24, 'item' => [
                        ['key' => 'src', 'label' => '图片', 'type' => 'image'],
                        ['key' => 'alt', 'label' => '替代文字', 'type' => 'text', 'max' => 160],
                        ['key' => 'caption', 'label' => '图注', 'type' => 'text', 'max' => 200],
                    ]],
                ],
            ],
            'slides' => [
                'label' => '幻灯片', 'group' => '媒体', 'icon' => 'slides', 'desc' => '大图 + 标题/文案/按钮',
                'fields' => [
                    ['key' => 'items', 'label' => '页', 'type' => 'list', 'max_items' => 12, 'item' => [
                        ['key' => 'image', 'label' => '图片', 'type' => 'image'],
                        ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 100],
                        ['key' => 'text', 'label' => '文案', 'type' => 'textarea', 'max' => 400],
                        ['key' => 'button_text', 'label' => '按钮文字', 'type' => 'text', 'max' => 30],
                        ['key' => 'button_url', 'label' => '按钮链接', 'type' => 'url'],
                    ]],
                ],
            ],
            'embed' => [
                'label' => '嵌入', 'group' => '媒体', 'icon' => 'embed', 'desc' => 'iframe 嵌入外部页面',
                'fields' => [
                    ['key' => 'url', 'label' => '嵌入地址', 'type' => 'url', 'required' => true],
                    ['key' => 'ratio', 'label' => '比例', 'type' => 'select', 'options' => ['16x9' => '16:9', '4x3' => '4:3', '1x1' => '1:1']],
                ],
            ],
            'google_map' => [
                'label' => '地图', 'group' => '媒体', 'icon' => 'google_map', 'desc' => '地点 / 坐标地图',
                'fields' => [
                    ['key' => 'query', 'label' => '地点或经纬度', 'type' => 'text', 'max' => 200, 'required' => true],
                    ['key' => 'zoom', 'label' => '缩放（3-20）', 'type' => 'number', 'min' => 3, 'max' => 20],
                    ['key' => 'height', 'label' => '高度（px）', 'type' => 'number', 'min' => 200, 'max' => 700],
                ],
            ],
            'price_list' => [
                'label' => '价格清单', 'group' => '数据', 'icon' => 'price_list', 'desc' => '带价格的项目清单',
                'fields' => [
                    ['key' => 'items', 'label' => '项目', 'type' => 'list', 'max_items' => 20, 'item' => [
                        ['key' => 'title', 'label' => '名称', 'type' => 'text', 'max' => 100],
                        ['key' => 'description', 'label' => '说明', 'type' => 'text', 'max' => 200],
                        ['key' => 'price', 'label' => '价格', 'type' => 'text', 'max' => 30],
                        ['key' => 'image', 'label' => '配图', 'type' => 'image'],
                    ]],
                ],
            ],
            'price_table' => [
                'label' => '价格表', 'group' => '数据', 'icon' => 'price_table', 'desc' => '套餐价格卡',
                'fields' => [
                    ['key' => 'title', 'label' => '套餐名', 'type' => 'text', 'max' => 60],
                    ['key' => 'price', 'label' => '价格', 'type' => 'text', 'max' => 30],
                    ['key' => 'period', 'label' => '周期', 'type' => 'text', 'max' => 30],
                    ['key' => 'features', 'label' => '包含内容', 'type' => 'list', 'max_items' => 20, 'item' => [
                        ['key' => 'text', 'label' => '条目', 'type' => 'text', 'max' => 120],
                    ]],
                    ['key' => 'button_text', 'label' => '按钮文字', 'type' => 'text', 'max' => 30],
                    ['key' => 'button_url', 'label' => '按钮链接', 'type' => 'url'],
                    ['key' => 'featured', 'label' => '推荐高亮', 'type' => 'boolean'],
                ],
            ],
            'testimonial' => [
                'label' => '评价', 'group' => '营销', 'icon' => 'testimonial', 'desc' => '引语 + 作者 + 头像',
                'fields' => [
                    ['key' => 'quote', 'label' => '评价内容', 'type' => 'textarea', 'max' => 1200, 'required' => true],
                    ['key' => 'author', 'label' => '姓名', 'type' => 'text', 'max' => 60],
                    ['key' => 'role', 'label' => '身份 / 公司', 'type' => 'text', 'max' => 80],
                    ['key' => 'avatar', 'label' => '头像', 'type' => 'image'],
                    ['key' => 'rating', 'label' => '星级（0-5）', 'type' => 'number', 'min' => 0, 'max' => 5],
                ],
            ],
            'team_member' => [
                'label' => '团队成员', 'group' => '营销', 'icon' => 'team_member', 'desc' => '头像 + 姓名 + 简介',
                'fields' => [
                    ['key' => 'image', 'label' => '照片', 'type' => 'image'],
                    ['key' => 'name', 'label' => '姓名', 'type' => 'text', 'max' => 60, 'required' => true],
                    ['key' => 'role', 'label' => '职位', 'type' => 'text', 'max' => 80],
                    ['key' => 'bio', 'label' => '简介', 'type' => 'textarea', 'max' => 600],
                    ['key' => 'link', 'label' => '链接', 'type' => 'url'],
                    ['key' => 'link_text', 'label' => '链接文字', 'type' => 'text', 'max' => 30],
                ],
            ],
            'flip_box' => [
                'label' => '翻转卡片', 'group' => '营销', 'icon' => 'flip_box', 'desc' => '悬停翻面显示背面',
                'fields' => [
                    ['key' => 'front_image', 'label' => '正面图片', 'type' => 'image'],
                    ['key' => 'front_title', 'label' => '正面标题', 'type' => 'text', 'max' => 80],
                    ['key' => 'front_text', 'label' => '正面文案', 'type' => 'textarea', 'max' => 300],
                    ['key' => 'back_title', 'label' => '背面标题', 'type' => 'text', 'max' => 80],
                    ['key' => 'back_text', 'label' => '背面文案', 'type' => 'textarea', 'max' => 400],
                    ['key' => 'back_button_text', 'label' => '背面按钮文字', 'type' => 'text', 'max' => 30],
                    ['key' => 'back_button_url', 'label' => '背面按钮链接', 'type' => 'url'],
                ],
            ],
            'countdown' => [
                'label' => '倒计时', 'group' => '营销', 'icon' => 'countdown', 'desc' => '倒计时（服务端按当前时间计算）',
                'fields' => [
                    ['key' => 'until', 'label' => '截止时间（YYYY-MM-DD HH:MM）', 'type' => 'text', 'max' => 40, 'required' => true],
                    ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 80],
                    ['key' => 'expired_text', 'label' => '到期文案', 'type' => 'text', 'max' => 60],
                    ['key' => 'days_label', 'label' => '天标签', 'type' => 'text', 'max' => 12],
                    ['key' => 'hours_label', 'label' => '时标签', 'type' => 'text', 'max' => 12],
                    ['key' => 'minutes_label', 'label' => '分标签', 'type' => 'text', 'max' => 12],
                    ['key' => 'seconds_label', 'label' => '秒标签', 'type' => 'text', 'max' => 12],
                ],
            ],
            'share_buttons' => [
                'label' => '分享按钮', 'group' => '营销', 'icon' => 'share_buttons', 'desc' => '一键分享当前页',
                'fields' => [
                    ['key' => 'items', 'label' => '平台', 'type' => 'list', 'max_items' => 8, 'item' => [
                        ['key' => 'network', 'label' => '网络', 'type' => 'select', 'options' => [
                            'facebook' => 'Facebook', 'x' => 'X / Twitter', 'telegram' => 'Telegram',
                            'whatsapp' => 'WhatsApp', 'linkedin' => 'LinkedIn', 'email' => 'Email', 'reddit' => 'Reddit',
                        ]],
                        ['key' => 'label', 'label' => '文字（可选）', 'type' => 'text', 'max' => 20],
                    ]],
                ],
            ],
            'social_icons' => [
                'label' => '社交图标', 'group' => '营销', 'icon' => 'social_icons', 'desc' => '社交平台入口按钮',
                'fields' => [
                    ['key' => 'items', 'label' => '账号', 'type' => 'list', 'max_items' => 12, 'item' => [
                        ['key' => 'network', 'label' => '平台', 'type' => 'select', 'options' => [
                            'facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X / Twitter',
                            'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'linkedin' => 'LinkedIn',
                            'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'pinterest' => 'Pinterest',
                        ]],
                        ['key' => 'url', 'label' => '链接', 'type' => 'url'],
                    ]],
                ],
            ],
            'contact_form' => [
                'label' => '联系表单', 'group' => '营销', 'icon' => 'contact_form', 'desc' => '内嵌 [[contact:form]] 联系表单',
                'fields' => [
                    ['key' => 'title', 'label' => '标题', 'type' => 'text', 'max' => 80],
                ],
            ],
            'shortcode' => [
                'label' => '短代码', 'group' => '高级', 'icon' => 'shortcode', 'desc' => '插入 [[...]] 短代码，由前台解析',
                'fields' => [
                    ['key' => 'code', 'label' => '短代码', 'type' => 'text', 'max' => 300, 'required' => true],
                    ['key' => 'note', 'label' => '备注', 'type' => 'text', 'max' => 120],
                ],
            ],
        ];
    }

    /** 后台选择器用的精简目录 */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::defs() as $type => $def) {
            $out[] = [
                'type' => $type,
                'label' => $def['label'],
                'group' => $def['group'],
                'icon' => $def['icon'],
                'desc' => $def['desc'],
                'fields' => $def['fields'],
            ];
        }
        return $out;
    }

    public static function def(string $type): ?array
    {
        return self::defs()[$type] ?? null;
    }

    /** 分组后的目录，供选择器按组渲染 */
    public static function grouped(): array
    {
        $groups = [];
        foreach (self::catalog() as $item) {
            $groups[$item['group']][] = $item;
        }
        return $groups;
    }

    public static function newId(): string
    {
        return 'blk_' . bin2hex(random_bytes(6));
    }

    /* ---------------- 清洗 ---------------- */

    /**
     * 单个块规范化：类型必须在白名单，字段按定义洗一遍。
     * @return array|null null 表示这一块不合法，整块丢掉
     */
    public static function normalize(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $type = trim((string) ($raw['type'] ?? ''));
        $def = self::def($type);
        if ($def === null) {
            return null;
        }
        $id = trim((string) ($raw['id'] ?? ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9_\-]{4,40}$/', $id)) {
            $id = self::newId();
        }
        $in = is_array($raw['data'] ?? null) ? $raw['data'] : [];
        $data = self::cleanFields($def['fields'], $in);
        $block = ['id' => $id, 'type' => $type, 'data' => $data];
        $style = self::cleanStyle(is_array($raw['style'] ?? null) ? $raw['style'] : []);
        if ($style !== []) {
            $block['style'] = $style;
        }
        $note = trim((string) ($raw['note'] ?? ''));
        if ($note !== '') {
            $block['note'] = mb_substr(strip_tags($note), 0, 120);
        }
        // 自由布局坐标：清洗后非空才写，无布局的 legacy 块保持原样（不写该键）
        $layout = self::cleanLayout(is_array($raw['layout'] ?? null) ? $raw['layout'] : []);
        if ($layout !== []) {
            $block['layout'] = $layout;
        }
        return $block;
    }

    /**
     * 自由布局坐标清洗（Wix 式自由画布）：
     *   mode 白名单 flow/free（非法归 flow），x/y/w/h 钳到 [0,99999]，z 钳到 [0,999]；
     *   未知键一律丢弃，全空输入返回空数组（调用方据此决定是否写该键）。
     */
    public static function cleanLayout(array $in): array
    {
        // 全空输入视为无布局：返回空数组，调用方（normalize）据此不写 layout 键
        if ($in === []) {
            return [];
        }
        $mode = in_array((string) ($in['mode'] ?? ''), ['flow', 'free'], true) ? (string) $in['mode'] : 'flow';
        $out = ['mode' => $mode];
        foreach (['x', 'y', 'w', 'h'] as $k) {
            $out[$k] = isset($in[$k]) ? max(0, min(99999, (int) $in[$k])) : 0;
        }
        $out['z'] = isset($in['z']) ? max(0, min(999, (int) $in['z'])) : 0;
        // flow + 全零坐标 = 无定位信息（legacy 块编辑器无条件提交空串即此形态）→ 返回空数组，
        // normalize 据此不写 layout 键，保证「无 layout 不写 / 旧数据字节级不变」。
        // free 模式或任一非零坐标携带定位信息，必须保留 layout。
        if ($out['mode'] === 'flow' && $out['x'] === 0 && $out['y'] === 0 && $out['w'] === 0 && $out['h'] === 0 && $out['z'] === 0) {
            return [];
        }
        return $out;
    }

    /**
     * 整份文档规范化：类型白名单、数量上限、体积上限。
     * 超上限直接抛错，别悄悄截断用户内容。
     */
    public static function normalizeDocument(mixed $in): array
    {
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        foreach ($in as $raw) {
            $block = self::normalize($raw);
            if ($block === null) {
                continue;
            }
            $out[] = $block;
            if (count($out) > self::MAX_BLOCKS) {
                throw new HttpError('单页块数超过上限 ' . self::MAX_BLOCKS . '，先拆页', 422);
            }
        }
        $bytes = strlen((string) json_encode($out, JSON_UNESCAPED_UNICODE));
        if ($bytes > self::MAX_BYTES) {
            throw new HttpError('正文内容超过 ' . (int) (self::MAX_BYTES / 1000) . 'KB，先精简', 422);
        }
        return $out;
    }

    private static function cleanFields(array $fields, array $in): array
    {
        $out = [];
        foreach ($fields as $f) {
            $key = (string) $f['key'];
            $type = (string) $f['type'];
            $val = $in[$key] ?? null;
            switch ($type) {
                case 'text':
                    $out[$key] = self::clip(strip_tags((string) (is_scalar($val) ? $val : '')), (int) ($f['max'] ?? 300));
                    break;
                case 'textarea':
                    $out[$key] = self::clip(strip_tags((string) (is_scalar($val) ? $val : '')), (int) ($f['max'] ?? 2000));
                    break;
                  case 'richtext':
                  case 'html':
                      $raw = (string) (is_scalar($val) ? $val : '');
                      // 自定义 HTML 块显式勾了「原样输出」才跳过白名单（站点所有者自己写的代码）
                      $loose = !empty($in['allow_raw']);
                      $out[$key] = mb_substr($loose ? $raw : Render::sanitizeHtml($raw, true), 0, (int) ($f['max'] ?? 20000));
                      break;
                  case 'code':
                      $out[$key] = mb_substr((string) (is_scalar($val) ? $val : ''), 0, (int) ($f['max'] ?? 20000));
                      break;
                case 'image':
                case 'url':
                    $out[$key] = self::safeUrl((string) (is_scalar($val) ? $val : ''));
                    break;
                case 'number':
                    $n = (int) ($val ?? 0);
                    $min = (int) ($f['min'] ?? 0);
                    $max = (int) ($f['max'] ?? 999);
                    $out[$key] = max($min, min($max, $n));
                    break;
                case 'boolean':
                    $out[$key] = !empty($val) && $val !== 'false' && $val !== '0';
                    break;
                case 'select':
                    $opts = (array) ($f['options'] ?? []);
                    $v = (string) (is_scalar($val) ? $val : '');
                    $out[$key] = array_key_exists($v, $opts) ? $v : (string) array_key_first($opts);
                    break;
                case 'list':
                    $rows = self::listRows($val, (array) ($f['item'] ?? []));
                    $limit = (int) ($f['max_items'] ?? 20);
                    $items = [];
                    foreach ($rows as $row) {
                        if (!is_array($row) || count($items) >= $limit) {
                            continue;
                        }
                        $clean = self::cleanFields((array) ($f['item'] ?? []), $row);
                        if (implode('', array_map(static fn($x): string => is_scalar($x) ? (string) $x : '', $clean)) === '') {
                            continue;
                        }
                        $items[] = $clean;
                    }
                    $out[$key] = $items;
                    break;
                default:
                    $out[$key] = '';
            }
            if (!empty($f['required']) && ($out[$key] === '' || $out[$key] === [])) {
                $out[$key] = $out[$key] ?? '';
            }
        }
        return $out;
    }

    /**
     * 列表字段的两种输入形态：
     *   - 数组：正常结构（API / 高级编辑）
     *   - 字符串：后台的「一行一条」，子字段按定义顺序用 | 分隔（小白友好）
     */
    private static function listRows(mixed $val, array $item): array
    {
        if (is_array($val)) {
            return $val;
        }
        $text = trim((string) (is_scalar($val) ? $val : ''));
        if ($text === '') {
            return [];
        }
        $keys = array_map(static fn($f): string => (string) $f['key'], $item);
        $rows = [];
        foreach (preg_split('/\r?\n/', $text) as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            $cells = array_map('trim', explode('|', $line));
            $row = [];
            foreach ($keys as $i => $k) {
                $row[$k] = $cells[$i] ?? '';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * 分身 payload 清洗：只留该组件的字段（含可选的 type 换组件）。
     * 越界键直接丢掉，不写进库——免得后台随便填个键就污染渲染。
     */
    public static function cleanPayload(array $payload, string $baseType): array
    {
        $type = trim((string) ($payload['type'] ?? ''));
        $def = $type !== '' ? self::def($type) : self::def($baseType);
        if ($def === null) {
            $def = self::def($baseType);
            $type = '';
        }
        if ($def === null) {
            return [];
        }
        $known = [];
        foreach ($def['fields'] as $f) {
            $known[(string) $f['key']] = true;
        }
        $picked = [];
        foreach ($payload as $k => $v) {
            $k = (string) $k;
            if ($k === 'type') {
                continue;
            }
            if (isset($known[$k])) {
                $picked[$k] = $v;
            }
        }
        $out = self::cleanFields($def['fields'], $picked);
        if ($type !== '') {
            $out['type'] = $type;
        }
        return $out;
    }

    private static function clip(string $s, int $max): string
    {
        $s = trim($s);
        return $max > 0 ? mb_substr($s, 0, $max) : $s;
    }

    /** 只放行 http(s)、站内相对路径和 mailto，其它一律置空 */
    public static function safeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (strlen($url) > 2000) {
            return '';
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $url;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https', 'mailto'], true)) {
            return $url;
        }
        return '';
    }

    /* ---------------- 存取 ---------------- */

    public static function documentOf(array $entry): array
    {
        $data = is_array($entry['data'] ?? null) ? $entry['data'] : [];
        $blocks = $data['_blocks'] ?? [];
        return is_array($blocks) ? $blocks : [];
    }

    /**
     * 只写 _blocks 与 _blocks_rev，不碰集合字段（字段走原来的表单）。
     * 用 CAS 更新，rev 冲突时返回 false，让上层提示「被别人改过」。
     * @return int|false 新 rev
     */
    public static function saveDocument(string $siteId, array $entry, array $blocks): int|false
    {
        $data = is_array($entry['data'] ?? null) ? $entry['data'] : [];
        $data['_blocks'] = $blocks;
        $data['_blocks_rev'] = (int) ($data['_blocks_rev'] ?? 0) + 1;
        $rev = (int) ($entry['rev'] ?? 0);
        $now = gmdate('c');
        $stmt = Db::pdo()->prepare(
            'UPDATE entries SET data_json = ?, rev = ?, updated_at = ? WHERE id = ? AND site_id = ? AND rev = ? AND deleted_at IS NULL'
        );
        $stmt->execute([
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $rev + 1,
            $now,
            (string) $entry['id'],
            $siteId,
            $rev,
        ]);
        if ($stmt->rowCount() < 1) {
            return false;
        }
        return $rev + 1;
    }

    /* ---------------- 渲染 ---------------- */

    /**
     * 自由布局画布基线宽（设计单位）：画布按 1200 设计单位宽排版，
     * 横坐标 x/w 按 (值/1200*100)% 百分比换算，纵坐标 y/h 直接取 px。
     * 窄屏降级钩子由 .blk-doc--free 承载（见 app.css 媒体查询）。
     */
    public const CANVAS_W = 1200;
    /** 自由布局容器高度在最大 (y+h) 之上预留的边距（px） */
    public const FREE_MARGIN = 24;
    /**
     * 自由块 h=0（auto 高度）时容器高度计算所用的单块高度下限（设计单位 = px）。
     * h=0 是新建 free 块的默认形态：cleanLayout 默认 h=0，编辑器切 free / applyFreePos 均不写 h，
     * 此时块 absolute 定位、高度由内容撑开；绝对定位子元素不撑高父容器，
     * 若按 y+h=0 计算容器 min-height 会近乎塌缩，内容溢出容器底部与后续内容重叠。
     * 故取一个典型内容块的下限（约 120px，覆盖标题/短段落）作为 headroom。
     */
    public const FREE_BLOCK_MIN_H = 240;

    /**
     * 自由布局坐标→CSS 片段：x/w 走 1200 基线百分比，y/h 走 px。
     * 数值一律取整 + Str::h 转义，防 CSS 注入；越界由上游 cleanLayout 钳制。
     */
    public static function freeCss(array $layout): string
    {
        // 坐标取整后再走 1200 基线百分比 / px，Str::h 转义防注入；越界由 cleanLayout 钳制
        $x = max(0, min(99999, (int) ($layout['x'] ?? 0)));
        $y = max(0, min(99999, (int) ($layout['y'] ?? 0)));
        $w = max(0, min(99999, (int) ($layout['w'] ?? 0)));
        $z = max(0, min(999, (int) ($layout['z'] ?? 0)));
        $pct = static fn(int $v): string => Str::h((int) round($v * 100 / self::CANVAS_W)) . '%';
        $css = ['position:absolute'];
        $css[] = 'left:' . $pct($x);
        $css[] = 'top:' . Str::h($y) . 'px';
        $css[] = 'width:' . $pct($w);
        if ($z > 0) {
            $css[] = 'z-index:' . Str::h($z);
        }
        return implode(';', $css);
    }

    /**
     * 自由布局文档容器高度：取所有 free 块 (y+h) 最大值 + 边距，钳到 [0,99999]。
     * h=0 视为 auto 高度（编辑器新建 free 块的默认形态，cleanLayout / applyFreePos 均不写 h）：
     * 块 absolute 定位、高度由内容撑开，而绝对定位子元素不撑高父容器，若按 y+0 计算容器会塌缩、
     * 内容溢出底部与后续内容重叠。故 h=0 的块按 FREE_BLOCK_MIN_H 下限预留 headroom，
     * 保证容器至少容纳一个典型内容块的高度（详见 FREE_BLOCK_MIN_H 常量说明）。
     */
    public static function freeDocHeight(array $blocks): int
    {
        $max = 0;
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $layout = is_array($block['layout'] ?? null) ? $block['layout'] : [];
            if ((string) ($layout['mode'] ?? '') !== 'free') {
                continue;
            }
            $y = max(0, min(99999, (int) ($layout['y'] ?? 0)));
            $h = max(0, min(99999, (int) ($layout['h'] ?? 0)));
            // h=0 = auto 高度：用 FREE_BLOCK_MIN_H 下限兜底，避免容器塌缩导致内容溢出
            $effectiveH = $h > 0 ? $h : self::FREE_BLOCK_MIN_H;
            $max = max($max, $y + $effectiveH);
        }
        return $max === 0 ? 0 : min(99999, $max + self::FREE_MARGIN);
    }

    /**
     * 整份文档渲染，含组件级分身。
     * 分身在 Variants 表，target=block + target_ref=块 id；命中即覆盖该块。
     * 任一块 layout.mode=free 时切换为画布模式：容器 .blk-doc--free
     * （position:relative + 计算高度），free 块绝对定位，flow 块保持堆叠。
     */
    public static function renderDocument(array $blocks, array $ctx, ?string $siteId = null, ?string $entryId = null): string
    {
        if ($blocks === []) {
            return '';
        }
        // 先解析每个块：渲染 + 判定布局模式（变体保留块自身 layout，只覆盖内容/字段）
        $parsed = [];
        $hasFree = false;
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null)) {
                continue;
            }
            // when 条件门控：null/空 = 通过；"soul:xxx" = 灵魂；数组 = 内联条件
            $when = $block['when'] ?? null;
            if ($when !== null && $when !== '') {
                $conds = null;
                if (is_string($when)) {
                    if (str_starts_with($when, 'soul:')) {
                        $soulName = substr($when, 5);
                        if ($siteId !== null) {
                            $soul = Db::one('SELECT conditions_json FROM audience_groups WHERE site_id = ? AND (id = ? OR name = ?) AND deleted_at IS NULL AND status = "active" LIMIT 1', [$siteId, $soulName, $soulName]);
                            if ($soul !== null) {
                                $decoded = json_decode((string) $soul['conditions_json'], true);
                                $conds = is_array($decoded) ? $decoded : null;
                            }
                        }
                    } else {
                        $decoded = json_decode($when, true);
                        $conds = is_array($decoded) ? $decoded : null;
                    }
                } elseif (is_array($when)) {
                    $conds = $when;
                }
                if ($conds !== null && !\Conditions::matches($conds, $ctx)) {
                    continue; // 条件不命中，跳过此块
                }
            }
            $block = self::applyVariant($block, $siteId, $entryId, $ctx);
            $html = self::renderBlock($block, $ctx);
            if (trim($html) === '') {
                continue;
            }
            $layout = is_array($block['layout'] ?? null) ? $block['layout'] : [];
            $mode = (string) ($layout['mode'] ?? 'flow');
            if ($mode === 'free') {
                $hasFree = true;
            }
            $parsed[] = ['block' => $block, 'html' => $html, 'layout' => $layout, 'mode' => $mode];
        }
        if ($parsed === []) {
            return '';
        }
        if (!$hasFree) {
            // 回归基线：无自由布局 → 旧 .blk-doc 顺序输出，字节级不变
            $out = [];
            foreach ($parsed as $p) {
                $ref = (string) ($p['block']['id'] ?? '');
                $css = self::styleToCss(is_array($p['block']['style'] ?? null) ? $p['block']['style'] : []);
                $attr = $css !== '' ? ' style="' . htmlspecialchars($css, ENT_QUOTES) . '"' : '';
                $out[] = '<div class="blk-wrap" data-blkref="' . htmlspecialchars($ref, ENT_QUOTES) . '"' . $attr . '>' . $p['html'] . '</div>';
            }
            return '<div class="blk-doc">' . implode("\n", $out) . '</div>';
        }
        // 画布模式：free 块绝对定位，flow 块块级堆叠（窄屏由 CSS 降级）
        $height = self::freeDocHeight(array_map(static fn($p) => $p['block'], $parsed));
        $docStyle = ' position:relative;min-height:' . Str::h($height) . 'px;';
        $lines = [];
        foreach ($parsed as $p) {
            $ref = (string) ($p['block']['id'] ?? '');
            $style = self::styleToCss(is_array($p['block']['style'] ?? null) ? $p['block']['style'] : []);
            if ($p['mode'] === 'free') {
                $style = $style !== '' ? $style . ';' . self::freeCss($p['layout']) : self::freeCss($p['layout']);
            }
            $attr = $style !== '' ? ' style="' . htmlspecialchars($style, ENT_QUOTES) . '"' : '';
            $lines[] = '<div class="blk-wrap" data-blkref="' . htmlspecialchars($ref, ENT_QUOTES) . '"' . $attr . '>' . $p['html'] . '</div>';
        }
        return '<div class="blk-doc blk-doc--free"' . ($docStyle !== '' ? ' style="' . htmlspecialchars(trim($docStyle, ' ;'), ENT_QUOTES) . '"' : '') . '>'
            . implode("\n", $lines) . '</div>';
    }

    /** 组件级分身：命中就用 payload 覆盖本块字段；payload 里的 type 可以整块换组件 */
    /** 逐块设计样式：白名单净化（颜色 #hex、尺寸范围、枚举），非法丢弃 */
    public static function cleanStyle(array $in): array
    {
        $out = [];
        foreach (['bg', 'color'] as $k) {
            if (isset($in[$k]) && is_string($in[$k]) && preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', trim($in[$k]))) {
                $out[$k] = strtolower(trim($in[$k]));
            }
        }
        $ranges = [
            'font_size' => [12, 72], 'line_height' => [10, 25],
            'padding' => [0, 120], 'margin' => [0, 120],
            'radius' => [0, 48], 'max_width' => [320, 1400],
        ];
        foreach ($ranges as $k => $mm) {
            if (isset($in[$k]) && is_numeric($in[$k]) && (string) $in[$k] !== '') {
                $out[$k] = max($mm[0], min($mm[1], (int) $in[$k]));
            }
        }
        if (isset($in['font_family']) && in_array($in['font_family'], ['sans', 'serif', 'mono'], true)) {
            $out['font_family'] = $in['font_family'];
        }
        if (isset($in['align']) && in_array($in['align'], ['left', 'center', 'right'], true)) {
            $out['align'] = $in['align'];
        }
        return $out;
    }

    /** 样式 → 受控内联 CSS（仅白名单键） */
    public static function styleToCss(array $style): string
    {
        $css = [];
        $hex = '/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/';
        if (!empty($style['bg']) && is_string($style['bg']) && preg_match($hex, $style['bg'])) { $css[] = 'background-color:' . $style['bg']; }
        if (!empty($style['color']) && is_string($style['color']) && preg_match($hex, $style['color'])) { $css[] = 'color:' . $style['color']; }
        if (!empty($style['font_size'])) { $css[] = 'font-size:' . (int) $style['font_size'] . 'px'; }
        if (!empty($style['font_family'])) {
            $map = [
                'sans' => '-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif',
                'serif' => 'Georgia,"Times New Roman",serif',
                'mono' => 'ui-monospace,Menlo,monospace',
            ];
            $css[] = 'font-family:' . ($map[$style['font_family']] ?? $map['sans']);
        }
        if (!empty($style['line_height'])) { $css[] = 'line-height:' . ((int) $style['line_height'] / 10); }
        if (isset($style['padding']) && (string) $style['padding'] !== '') { $css[] = 'padding:' . (int) $style['padding'] . 'px'; }
        if (isset($style['margin']) && (string) $style['margin'] !== '') { $css[] = 'margin:' . (int) $style['margin'] . 'px'; }
        if (!empty($style['radius'])) { $css[] = 'border-radius:' . (int) $style['radius'] . 'px'; }
        if (!empty($style['max_width'])) { $css[] = 'max-width:' . (int) $style['max_width'] . 'px'; }
        if (!empty($style['align'])) { $css[] = 'text-align:' . $style['align']; }
        return implode(';', $css);
    }

    public static function applyVariant(array $block, ?string $siteId, ?string $entryId, array $ctx): array
    {
        if ($siteId === null || $entryId === null || $siteId === '' || $entryId === '') {
            return $block;
        }
        $ref = (string) ($block['id'] ?? '');
        if ($ref === '') {
            return $block;
        }
        try {
            [$variant] = Variants::forBlock($siteId, $entryId, $ref, $ctx);
        } catch (Throwable) {
            return $block;
        }
        if (!is_array($variant)) {
            return $block;
        }
        $payload = json_decode((string) ($variant['payload_json'] ?? '{}'), true);
        if (!is_array($payload) || $payload === []) {
            return $block;
        }
        if (($payload['__mode'] ?? '') === 'snapshot' && is_array($payload['block'] ?? null)) {
            $snap = (array) $payload['block'];
            $stype = (string) ($snap['type'] ?? $block['type']);
            $sdef = self::def($stype);
            if ($sdef !== null) {
                $orig = is_array($block['data'] ?? null) ? $block['data'] : [];
                $sdata = is_array($snap['data'] ?? null) ? $snap['data'] : [];
                $inherit = is_array($payload['inherit'] ?? null) ? $payload['inherit'] : [];
                foreach ($inherit as $k) {
                    if (is_string($k) && $k !== '' && array_key_exists($k, $orig)) {
                        $sdata[$k] = $orig[$k];
                    }
                }
                $result = [
                    'id' => $block['id'],
                    'type' => $stype,
                    'data' => self::cleanFields($sdef['fields'], $sdata),
                    'style' => is_array($snap['style'] ?? null) ? $snap['style'] : (is_array($block['style'] ?? null) ? $block['style'] : []),
                    '_variant' => (string) ($variant['name'] ?? ''),
                ];
                // 变体只覆盖内容/字段，不覆盖块自身的布局定位：原 layout 原样带回
                if (is_array($block['layout'] ?? null)) {
                    $result['layout'] = $block['layout'];
                }
                return $result;
            }
        }
        $type = (string) ($payload['type'] ?? $block['type']);
        $def = self::def($type);
        if ($def === null) {
            return $block;
        }
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $merged = $type === $block['type'] ? array_merge($data, $payload) : $payload;
        $clean = self::cleanFields($def['fields'], $merged);
        $result = [
            'id' => $block['id'],
            'type' => $type,
            'data' => $clean,
            '_variant' => (string) ($variant['name'] ?? ''),
        ];
        // 变体只覆盖内容/字段，不覆盖块自身的布局定位：原 layout 原样带回
        if (is_array($block['layout'] ?? null)) {
            $result['layout'] = $block['layout'];
        }
        return $result;
    }

    /** 单块渲染 */
    public static function renderBlock(array $block, array $ctx = []): string
    {
        $type = (string) ($block['type'] ?? '');
        $def = self::def($type);
        if ($def === null) {
            return '';
        }
        $d = is_array($block['data'] ?? null) ? $block['data'] : [];
        $h = static fn($v): string => Str::h($v);
        $id = $h((string) ($block['id'] ?? ''));
        $inline = static fn(string $s): string => Render::inline($s);

        switch ($type) {
            case 'hero':
                $align = ($d['align'] ?? 'left') === 'center' ? 'center' : 'left';
                $img = (string) ($d['image'] ?? '');
                $style = $img !== '' ? ' style="background-image:url(' . $h($img) . ')"' : '';
                $html = '<section class="blk blk-hero blk-hero-' . $align . '"' . $style . ' data-blk="' . $id . '"><div class="blk-hero-inner">';
                if (($d['title'] ?? '') !== '') {
                    $html .= '<h2>' . $inline((string) $d['title']) . '</h2>';
                }
                if (($d['subtitle'] ?? '') !== '') {
                    $html .= '<p class="blk-hero-sub">' . nl2br($inline((string) $d['subtitle'])) . '</p>';
                }
                $html .= self::button((string) ($d['button_text'] ?? ''), (string) ($d['button_url'] ?? ''), 'solid');
                return $html . '</div></section>';

            case 'heading':
                $level = (string) ($d['level'] ?? '2');
                $level = in_array($level, ['2', '3', '4'], true) ? $level : '2';
                $anchor = trim((string) ($d['anchor'] ?? ''));
                $attr = $anchor !== '' ? ' id="' . $h($anchor) . '"' : '';
                return '<h' . $level . ' class="blk blk-heading"' . $attr . ' data-blk="' . $id . '">' . $inline((string) ($d['text'] ?? '')) . '</h' . $level . '>';

            case 'paragraph':
                $size = (string) ($d['size'] ?? '');
                $cls = 'blk blk-p' . ($size !== '' ? ' blk-p-' . $h($size) : '');
                return '<p class="' . $cls . '" data-blk="' . $id . '">' . nl2br($inline((string) ($d['text'] ?? ''))) . '</p>';

            case 'richtext':
                return '<div class="blk blk-rich" data-blk="' . $id . '">' . (string) ($d['html'] ?? '') . '</div>';

            case 'image':
                $src = (string) ($d['src'] ?? '');
                if ($src === '') {
                    return '';
                }
                $width = (string) ($d['width'] ?? 'normal');
                $cls = 'blk blk-image blk-image-' . $h(in_array($width, ['normal', 'wide', 'full'], true) ? $width : 'normal');
                $img = '<img src="' . $h($src) . '" alt="' . $h((string) ($d['alt'] ?? '')) . '" loading="lazy">';
                if ((string) ($d['link'] ?? '') !== '') {
                    $img = '<a href="' . $h((string) $d['link']) . '">' . $img . '</a>';
                }
                $cap = (string) ($d['caption'] ?? '');
                return '<figure class="' . $cls . '" data-blk="' . $id . '">' . $img
                    . ($cap !== '' ? '<figcaption>' . $inline($cap) . '</figcaption>' : '') . '</figure>';

            case 'gallery':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                if ($items === []) {
                    return '';
                }
                $cols = max(1, min(4, (int) ($d['columns'] ?? 2)));
                $html = '<div class="blk blk-gallery" style="--blk-cols:' . $cols . '" data-blk="' . $id . '">';
                foreach ($items as $it) {
                    $src = (string) ($it['src'] ?? '');
                    if ($src === '') {
                        continue;
                    }
                    $html .= '<img src="' . $h($src) . '" alt="' . $h((string) ($it['alt'] ?? '')) . '" loading="lazy">';
                }
                return $html . '</div>';

            case 'video':
                $src = (string) ($d['src'] ?? '');
                if ($src === '') {
                    return '';
                }
                $cap = (string) ($d['caption'] ?? '');
                return '<figure class="blk blk-video" data-blk="' . $id . '"><video src="' . $h($src) . '"'
                    . ((string) ($d['poster'] ?? '') !== '' ? ' poster="' . $h((string) $d['poster']) . '"' : '')
                    . ' controls preload="metadata" playsinline></video>'
                    . ($cap !== '' ? '<figcaption>' . $inline($cap) . '</figcaption>' : '') . '</figure>';

            case 'quote':
                $cite = (string) ($d['cite'] ?? '');
                $citeUrl = self::safeUrl((string) ($d['cite_url'] ?? ''));
                if ($citeUrl !== '') {
                    $citeHtml = '<a class="blk-cite-link" href="' . $h($citeUrl) . '" target="_blank" rel="noopener nofollow">'
                        . $inline($cite !== '' ? $cite : $citeUrl) . '</a>';
                } else {
                    $citeHtml = $inline($cite);
                }
                return '<blockquote class="blk blk-quote" data-blk="' . $id . '">' . nl2br($inline((string) ($d['text'] ?? '')))
                    . ($citeHtml !== '' ? '<cite>— ' . $citeHtml . '</cite>' : '') . '</blockquote>';

            case 'list':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                $tag = !empty($d['ordered']) ? 'ol' : 'ul';
                $html = '<' . $tag . ' class="blk blk-list" data-blk="' . $id . '">';
                foreach ($items as $it) {
                    $t = (string) ($it['text'] ?? '');
                    if ($t === '') {
                        continue;
                    }
                    $html .= '<li>' . $inline($t) . '</li>';
                }
                return $html . '</' . $tag . '>';

            case 'table':
                $head = array_values(array_filter(array_map('trim', explode(',', (string) ($d['head'] ?? ''))), static fn($x): bool => $x !== ''));
                $rows = is_array($d['rows'] ?? null) ? $d['rows'] : [];
                if ($head === [] && $rows === []) {
                    return '';
                }
                $html = '<div class="blk blk-table-wrap" data-blk="' . $id . '"><table class="blk-table">';
                if ($head !== []) {
                    $html .= '<thead><tr>';
                    foreach ($head as $th) {
                        $html .= '<th>' . $inline($th) . '</th>';
                    }
                    $html .= '</tr></thead>';
                }
                $html .= '<tbody>';
                foreach ($rows as $row) {
                    $cells = array_map('trim', explode('|', (string) ($row['cells'] ?? '')));
                    $html .= '<tr>';
                    foreach ($cells as $cell) {
                        $html .= '<td>' . $inline($cell) . '</td>';
                    }
                    $html .= '</tr>';
                }
                return $html . '</tbody></table></div>';

            case 'cards':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                if ($items === []) {
                    return '';
                }
                $html = '<div class="blk blk-cards" data-blk="' . $id . '">';
                foreach ($items as $it) {
                    $html .= '<article class="blk-card">';
                    if ((string) ($it['image'] ?? '') !== '') {
                        $html .= '<img src="' . $h((string) $it['image']) . '" alt="" loading="lazy">';
                    }
                    if ((string) ($it['title'] ?? '') !== '') {
                        $html .= '<h3>' . $inline((string) $it['title']) . '</h3>';
                    }
                    if ((string) ($it['text'] ?? '') !== '') {
                        $html .= '<p>' . nl2br($inline((string) $it['text'])) . '</p>';
                    }
                    if ((string) ($it['link'] ?? '') !== '') {
                        $html .= '<a class="blk-card-link" href="' . $h((string) $it['link']) . '">查看 →</a>';
                    }
                    $html .= '</article>';
                }
                return $html . '</div>';

            case 'cta':
                $style = ($d['style'] ?? 'solid') === 'outline' ? 'outline' : 'solid';
                $html = '<section class="blk blk-cta" data-blk="' . $id . '">';
                if ((string) ($d['title'] ?? '') !== '') {
                    $html .= '<h3>' . $inline((string) $d['title']) . '</h3>';
                }
                if ((string) ($d['text'] ?? '') !== '') {
                    $html .= '<p>' . nl2br($inline((string) $d['text'])) . '</p>';
                }
                $html .= self::button((string) ($d['button_text'] ?? ''), (string) ($d['button_url'] ?? ''), $style);
                return $html . '</section>';

            case 'faq':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                if ($items === []) {
                    return '';
                }
                $html = '<div class="blk blk-faq" data-blk="' . $id . '">';
                foreach ($items as $it) {
                    $q = (string) ($it['q'] ?? '');
                    if ($q === '') {
                        continue;
                    }
                    $html .= '<details><summary>' . $inline($q) . '</summary><div class="blk-faq-a">'
                        . nl2br($inline((string) ($it['a'] ?? ''))) . '</div></details>';
                }
                return $html . '</div>';

            case 'notice':
                $tone = in_array((string) ($d['tone'] ?? 'info'), ['info', 'tip', 'warn'], true) ? (string) $d['tone'] : 'info';
                return '<div class="blk blk-notice blk-notice-' . $tone . '" data-blk="' . $id . '">'
                    . nl2br($inline((string) ($d['text'] ?? ''))) . '</div>';

            case 'divider':
                $style = in_array((string) ($d['style'] ?? 'line'), ['line', 'space', 'dots'], true) ? (string) $d['style'] : 'line';
                return '<div class="blk blk-divider blk-divider-' . $style . '" data-blk="' . $id . '"></div>';

            case 'button':
                $text = (string) ($d['text'] ?? '');
                if (trim($text) === '') {
                    return '';
                }
                $style = (string) ($d['style'] ?? 'solid');
                $style = in_array($style, ['solid', 'outline', 'link'], true) ? $style : 'solid';
                $size = (string) ($d['size'] ?? 'md');
                $size = in_array($size, ['sm', 'md', 'lg'], true) ? $size : 'md';
                $align = (string) ($d['align'] ?? 'left');
                $align = in_array($align, ['left', 'center', 'right'], true) ? $align : 'left';
                $url = self::safeUrl((string) ($d['url'] ?? ''));
                $inner = '<span class="blk-btn-text">' . $inline($text) . '</span>';
                $btn = $url !== ''
                    ? '<a class="blk-btn blk-btn--' . $style . ' blk-btn--' . $size . '" href="' . $h($url) . '">' . $inner . '</a>'
                    : '<span class="blk-btn blk-btn--' . $style . ' blk-btn--' . $size . '">' . $inner . '</span>';
                return '<div class="blk blk-button blk-button--' . $align . '" data-blk="' . $id . '">' . $btn . '</div>';

            case 'spacer':
                $height = max(4, min(300, (int) ($d['height'] ?? 40)));
                return '<div class="blk blk-spacer" style="height:' . $height . 'px" data-blk="' . $id . '"></div>';

            case 'icon':
                $sym = trim((string) ($d['symbol'] ?? ''));
                if ($sym === '') {
                    $sym = '★';
                }
                $size = max(12, min(160, (int) ($d['size'] ?? 32)));
                $align = (string) ($d['align'] ?? 'left');
                $align = in_array($align, ['left', 'center', 'right'], true) ? $align : 'left';
                $glyph = '<span class="blk-icon-glyph" style="font-size:' . $size . 'px">' . $h($sym) . '</span>';
                $link = self::safeUrl((string) ($d['link'] ?? ''));
                if ($link !== '') {
                    $glyph = '<a class="blk-icon-link" href="' . $h($link) . '">' . $glyph . '</a>';
                }
                return '<div class="blk blk-icon blk-icon--' . $align . '" data-blk="' . $id . '">' . $glyph . '</div>';

            case 'image_box':
                $img = (string) ($d['image'] ?? '');
                $title = (string) ($d['title'] ?? '');
                $text = (string) ($d['text'] ?? '');
                $link = self::safeUrl((string) ($d['link'] ?? ''));
                $linkText = trim((string) ($d['link_text'] ?? ''));
                $align = (string) ($d['align'] ?? 'left') === 'center' ? 'center' : 'left';
                $html = '<div class="blk blk-image-box blk-image-box--' . $align . '" data-blk="' . $id . '">';
                if ($img !== '') {
                    $html .= '<figure class="blk-image-box-media"><img src="' . $h($img) . '" alt="' . $h($title) . '" loading="lazy"></figure>';
                }
                $html .= '<div class="blk-image-box-body">';
                if ($title !== '') {
                    $html .= '<h3>' . $inline($title) . '</h3>';
                }
                if ($text !== '') {
                    $html .= '<p>' . nl2br($inline($text)) . '</p>';
                }
                if ($link !== '' && $linkText !== '') {
                    $html .= '<a class="blk-text-link" href="' . $h($link) . '">' . $inline($linkText) . '</a>';
                }
                return $html . '</div></div>';

            case 'icon_box':
                $sym = trim((string) ($d['symbol'] ?? ''));
                if ($sym === '') {
                    $sym = '★';
                }
                $title = (string) ($d['title'] ?? '');
                $text = (string) ($d['text'] ?? '');
                $link = self::safeUrl((string) ($d['link'] ?? ''));
                $linkText = trim((string) ($d['link_text'] ?? ''));
                $align = (string) ($d['align'] ?? 'left') === 'center' ? 'center' : 'left';
                $html = '<div class="blk blk-icon-box blk-icon-box--' . $align . '" data-blk="' . $id . '">'
                    . '<span class="blk-icon-box-badge">' . $h($sym) . '</span><div class="blk-icon-box-body">';
                if ($title !== '') {
                    $html .= '<h3>' . $inline($title) . '</h3>';
                }
                if ($text !== '') {
                    $html .= '<p>' . nl2br($inline($text)) . '</p>';
                }
                if ($link !== '' && $linkText !== '') {
                    $html .= '<a class="blk-text-link" href="' . $h($link) . '">' . $inline($linkText) . '</a>';
                }
                return $html . '</div></div>';

            case 'icon_list':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                if ($items === []) {
                    return '';
                }
                $html = '<ul class="blk blk-icon-list" data-blk="' . $id . '">';
                foreach ($items as $it) {
                    $t = (string) ($it['text'] ?? '');
                    if ($t === '') {
                        continue;
                    }
                    $sym = trim((string) ($it['symbol'] ?? ''));
                    if ($sym === '') {
                        $sym = '✓';
                    }
                    $link = self::safeUrl((string) ($it['link'] ?? ''));
                    $body = $link !== '' ? '<a href="' . $h($link) . '">' . $inline($t) . '</a>' : $inline($t);
                    $html .= '<li><span class="blk-icon-list-icon">' . $h($sym) . '</span><span>' . $body . '</span></li>';
                }
                return $html . '</ul>';

            case 'star_rating':
                $rating = max(1, min(5, (int) ($d['rating'] ?? 5)));
                $label = trim((string) ($d['label'] ?? ''));
                $stars = '';
                for ($i = 1; $i <= 5; $i++) {
                    $stars .= '<span class="blk-star' . ($i <= $rating ? ' is-on' : '') . '">' . ($i <= $rating ? '★' : '☆') . '</span>';
                }
                return '<div class="blk blk-rating" data-blk="' . $id . '" aria-label="' . $rating . ' out of 5">'
                    . '<span class="blk-rating-stars">' . $stars . '</span>'
                    . ($label !== '' ? '<span class="blk-rating-label">' . $inline($label) . '</span>' : '') . '</div>';

            case 'text_path':
                $text = trim((string) ($d['text'] ?? ''));
                if ($text === '') {
                    return '';
                }
                $size = max(16, min(140, (int) ($d['size'] ?? 48)));
                $align = (string) ($d['align'] ?? 'left');
                $align = in_array($align, ['left', 'center', 'right'], true) ? $align : 'left';
                return '<div class="blk blk-text-path blk-text-path--' . $align . '" data-blk="' . $id . '">'
                    . '<span class="blk-text-path-text" style="font-size:' . $size . 'px">' . $inline($text) . '</span></div>';

            case 'menu_anchor':
                $anchor = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($d['anchor'] ?? ''));
                if ($anchor === '' || $anchor === null) {
                    return '';
                }
                return '<span class="blk blk-anchor" id="' . $h((string) $anchor) . '" data-blk="' . $id . '"></span>';

            case 'progress':
                $pct = max(0, min(100, (int) ($d['percent'] ?? 0)));
                $title = trim((string) ($d['title'] ?? ''));
                $tone = in_array((string) ($d['tone'] ?? 'accent'), ['accent', 'success', 'warn'], true) ? (string) $d['tone'] : 'accent';
                $show = !empty($d['show_percent']);
                $html = '<div class="blk blk-progress" data-blk="' . $id . '"><div class="blk-progress-head">'
                    . '<span class="blk-progress-title">' . $inline($title) . '</span>'
                    . ($show ? '<span class="blk-progress-value">' . $pct . '%</span>' : '') . '</div>'
                    . '<div class="blk-progress-track"><div class="blk-progress-bar blk-progress-bar--' . $tone . '" style="width:' . $pct . '%"></div></div></div>';
                return $html;

            case 'counter':
                $end = max(0, min(1000000000, (int) ($d['end'] ?? 0)));
                $prefix = (string) ($d['prefix'] ?? '');
                $suffix = (string) ($d['suffix'] ?? '');
                $title = trim((string) ($d['title'] ?? ''));
                return '<div class="blk blk-counter" data-blk="' . $id . '">'
                    . '<div class="blk-counter-num">' . $inline($prefix) . number_format($end) . $inline($suffix) . '</div>'
                    . ($title !== '' ? '<div class="blk-counter-title">' . $inline($title) . '</div>' : '') . '</div>';

            case 'accordion':
            case 'toggle':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                if ($items === []) {
                    return '';
                }
                $openFirst = !empty($d['open_first']);
                $html = '<div class="blk blk-' . $type . '" data-blk="' . $id . '">';
                $n = 0;
                foreach ($items as $it) {
                    $title = trim((string) ($it['title'] ?? ''));
                    if ($title === '') {
                        continue;
                    }
                    $open = ($openFirst && $n === 0) ? ' open' : '';
                    $html .= '<details class="blk-' . $type . '-item"' . $open . '><summary>' . $inline($title) . '</summary>'
                        . '<div class="blk-' . $type . '-body">' . nl2br($inline((string) ($it['content'] ?? ''))) . '</div></details>';
                    $n++;
                }
                return $html . '</div>';

            case 'tabs':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                $items = array_values(array_filter($items, static fn($x): bool => is_array($x) && trim((string) ($x['title'] ?? '')) !== ''));
                if ($items === []) {
                    return '';
                }
                $safeId = preg_replace('/[^A-Za-z0-9_\-]/', '', $id) ?: 'tabs';
                $html = '<div class="blk blk-tabs" data-blk="' . $id . '">';
                foreach ($items as $i => $it) {
                    $html .= '<input class="blk-tabs-radio" type="radio" name="blk-tabs-' . $h($safeId) . '" id="blk-tabs-' . $h($safeId) . '-' . $i . '"' . ($i === 0 ? ' checked' : '') . '>';
                }
                $html .= '<div class="blk-tabs-nav">';
                foreach ($items as $i => $it) {
                    $html .= '<label class="blk-tabs-label" for="blk-tabs-' . $h($safeId) . '-' . $i . '">' . $inline((string) $it['title']) . '</label>';
                }
                $html .= '</div><div class="blk-tabs-panels">';
                foreach ($items as $it) {
                    $html .= '<div class="blk-tabs-panel">' . nl2br($inline((string) ($it['content'] ?? ''))) . '</div>';
                }
                return $html . '</div></div>';

            case 'table_of_contents':
                $items = array_values(array_filter(is_array($d['items'] ?? null) ? $d['items'] : [], static fn($x): bool => is_array($x) && (trim((string) ($x['anchor'] ?? '')) !== '' || trim((string) ($x['label'] ?? '')) !== '')));
                if ($items === []) {
                    return '';
                }
                $title = trim((string) ($d['title'] ?? ''));
                $html = '<nav class="blk blk-toc" data-blk="' . $id . '">'
                    . ($title !== '' ? '<div class="blk-toc-title">' . $inline($title) . '</div>' : '') . '<ol class="blk-toc-list">';
                foreach ($items as $it) {
                    $anchor = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($it['anchor'] ?? ''));
                    $label = trim((string) ($it['label'] ?? ''));
                    if ($label === '') {
                        $label = (string) $anchor;
                    }
                    $html .= '<li><a href="#' . $h((string) $anchor) . '">' . $inline($label) . '</a></li>';
                }
                return $html . '</ol></nav>';

            case 'image_carousel':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                $visible = max(1, min(4, (int) ($d['visible'] ?? 3)));
                $html = '<div class="blk blk-carousel" style="--blk-cols:' . $visible . '" data-blk="' . $id . '"><div class="blk-carousel-track">';
                $count = 0;
                foreach ($items as $it) {
                    $src = (string) ($it['src'] ?? '');
                    if ($src === '') {
                        continue;
                    }
                    $cap = (string) ($it['caption'] ?? '');
                    $html .= '<figure class="blk-carousel-slide"><img src="' . $h($src) . '" alt="' . $h((string) ($it['alt'] ?? '')) . '" loading="lazy">'
                        . ($cap !== '' ? '<figcaption>' . $inline($cap) . '</figcaption>' : '') . '</figure>';
                    $count++;
                }
                return $count > 0 ? $html . '</div></div>' : '';

            case 'slides':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                $html = '<div class="blk blk-slides" data-blk="' . $id . '"><div class="blk-slides-track">';
                $count = 0;
                foreach ($items as $it) {
                    $img = (string) ($it['image'] ?? '');
                    $title = trim((string) ($it['title'] ?? ''));
                    $text = trim((string) ($it['text'] ?? ''));
                    $btnText = trim((string) ($it['button_text'] ?? ''));
                    $btnUrl = self::safeUrl((string) ($it['button_url'] ?? ''));
                    if ($img === '' && $title === '') {
                        continue;
                    }
                    $html .= '<article class="blk-slide"' . ($img !== '' ? ' style="background-image:url(' . $h($img) . ')"' : '') . '><div class="blk-slide-body">';
                    if ($title !== '') {
                        $html .= '<h3>' . $inline($title) . '</h3>';
                    }
                    if ($text !== '') {
                        $html .= '<p>' . nl2br($inline($text)) . '</p>';
                    }
                    if ($btnText !== '' && $btnUrl !== '') {
                        $html .= '<a class="blk-btn blk-btn--solid blk-btn--md" href="' . $h($btnUrl) . '">' . $inline($btnText) . '</a>';
                    }
                    $html .= '</div></article>';
                    $count++;
                }
                return $count > 0 ? $html . '</div></div>' : '';

            case 'embed':
                $url = (string) ($d['url'] ?? '');
                if (!preg_match('#^https?://#i', $url)) {
                    return '';
                }
                $ratio = (string) ($d['ratio'] ?? '16x9');
                $ratio = in_array($ratio, ['16x9', '4x3', '1x1'], true) ? $ratio : '16x9';
                return '<div class="blk blk-embed blk-embed--' . $ratio . '" data-blk="' . $id . '"><iframe src="' . $h($url) . '" loading="lazy" allowfullscreen referrerpolicy="no-referrer"></iframe></div>';

            case 'google_map':
                $q = trim((string) ($d['query'] ?? ''));
                if ($q === '') {
                    return '';
                }
                $zoom = max(3, min(20, (int) ($d['zoom'] ?? 14)));
                $height = max(200, min(700, (int) ($d['height'] ?? 360)));
                $src = 'https://www.google.com/maps?q=' . rawurlencode($q) . '&z=' . $zoom . '&output=embed';
                return '<div class="blk blk-map" style="height:' . $height . 'px" data-blk="' . $id . '"><iframe src="' . $h($src) . '" loading="lazy" allowfullscreen referrerpolicy="no-referrer"></iframe></div>';

            case 'price_list':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                if ($items === []) {
                    return '';
                }
                $html = '<ul class="blk blk-price-list" data-blk="' . $id . '">';
                foreach ($items as $it) {
                    $title = trim((string) ($it['title'] ?? ''));
                    if ($title === '') {
                        continue;
                    }
                    $img = (string) ($it['image'] ?? '');
                    $html .= '<li class="blk-price-list-item">'
                        . ($img !== '' ? '<img class="blk-price-list-img" src="' . $h($img) . '" alt="' . $h($title) . '" loading="lazy">' : '')
                        . '<div class="blk-price-list-main"><div class="blk-price-list-head"><span class="blk-price-list-title">' . $inline($title) . '</span>'
                        . '<span class="blk-price-list-dots"></span><span class="blk-price-list-price">' . $inline((string) ($it['price'] ?? '')) . '</span></div>'
                        . ((string) ($it['description'] ?? '') !== '' ? '<div class="blk-price-list-desc">' . $inline((string) $it['description']) . '</div>' : '')
                        . '</div></li>';
                }
                return $html . '</ul>';

            case 'price_table':
                $title = trim((string) ($d['title'] ?? ''));
                $price = trim((string) ($d['price'] ?? ''));
                $period = trim((string) ($d['period'] ?? ''));
                $features = is_array($d['features'] ?? null) ? $d['features'] : [];
                $featured = !empty($d['featured']);
                $btnText = trim((string) ($d['button_text'] ?? ''));
                $btnUrl = self::safeUrl((string) ($d['button_url'] ?? ''));
                $html = '<div class="blk blk-price-table' . ($featured ? ' is-featured' : '') . '" data-blk="' . $id . '">'
                    . ($title !== '' ? '<div class="blk-price-table-name">' . $inline($title) . '</div>' : '')
                    . '<div class="blk-price-table-price"><span class="blk-price-table-amount">' . $inline($price) . '</span>'
                    . ($period !== '' ? '<span class="blk-price-table-period">' . $inline($period) . '</span>' : '') . '</div>';
                if ($features !== []) {
                    $html .= '<ul class="blk-price-table-features">';
                    foreach ($features as $f) {
                        $t = trim((string) ($f['text'] ?? ''));
                        if ($t !== '') {
                            $html .= '<li>' . $inline($t) . '</li>';
                        }
                    }
                    $html .= '</ul>';
                }
                if ($btnText !== '' && $btnUrl !== '') {
                    $html .= '<a class="blk-btn blk-btn--solid blk-btn--md" href="' . $h($btnUrl) . '">' . $inline($btnText) . '</a>';
                }
                return $html . '</div>';

            case 'testimonial':
                $quote = trim((string) ($d['quote'] ?? ''));
                if ($quote === '') {
                    return '';
                }
                $rating = max(0, min(5, (int) ($d['rating'] ?? 0)));
                $html = '<figure class="blk blk-testimonial" data-blk="' . $id . '">';
                if ($rating > 0) {
                    $html .= '<div class="blk-rating-stars">' . str_repeat('★', $rating) . str_repeat('☆', 5 - $rating) . '</div>';
                }
                $html .= '<blockquote class="blk-testimonial-quote">' . nl2br($inline($quote)) . '</blockquote>';
                $author = trim((string) ($d['author'] ?? ''));
                $role = trim((string) ($d['role'] ?? ''));
                $avatar = (string) ($d['avatar'] ?? '');
                if ($author !== '' || $role !== '' || $avatar !== '') {
                    $html .= '<figcaption class="blk-testimonial-meta">'
                        . ($avatar !== '' ? '<img class="blk-testimonial-avatar" src="' . $h($avatar) . '" alt="' . $h($author) . '" loading="lazy">' : '')
                        . '<div><strong class="blk-testimonial-author">' . $inline($author) . '</strong>'
                        . ($role !== '' ? '<span class="blk-testimonial-role">' . $inline($role) . '</span>' : '') . '</div></figcaption>';
                }
                return $html . '</figure>';

            case 'team_member':
                $name = trim((string) ($d['name'] ?? ''));
                if ($name === '') {
                    return '';
                }
                $img = (string) ($d['image'] ?? '');
                $html = '<div class="blk blk-team" data-blk="' . $id . '">'
                    . ($img !== '' ? '<img class="blk-team-photo" src="' . $h($img) . '" alt="' . $h($name) . '" loading="lazy">' : '')
                    . '<div class="blk-team-name">' . $inline($name) . '</div>';
                if ((string) ($d['role'] ?? '') !== '') {
                    $html .= '<div class="blk-team-role">' . $inline((string) $d['role']) . '</div>';
                }
                if ((string) ($d['bio'] ?? '') !== '') {
                    $html .= '<p class="blk-team-bio">' . nl2br($inline((string) $d['bio'])) . '</p>';
                }
                $link = self::safeUrl((string) ($d['link'] ?? ''));
                $linkText = trim((string) ($d['link_text'] ?? ''));
                if ($link !== '' && $linkText !== '') {
                    $html .= '<a class="blk-text-link" href="' . $h($link) . '">' . $inline($linkText) . '</a>';
                }
                return $html . '</div>';

            case 'flip_box':
                $frontImg = (string) ($d['front_image'] ?? '');
                $frontTitle = trim((string) ($d['front_title'] ?? ''));
                $frontText = trim((string) ($d['front_text'] ?? ''));
                $backTitle = trim((string) ($d['back_title'] ?? ''));
                $backText = trim((string) ($d['back_text'] ?? ''));
                $backBtnText = trim((string) ($d['back_button_text'] ?? ''));
                $backBtnUrl = self::safeUrl((string) ($d['back_button_url'] ?? ''));
                $html = '<div class="blk blk-flip-box" data-blk="' . $id . '"><div class="blk-flip-inner"><div class="blk-flip-front">';
                if ($frontImg !== '') {
                    $html .= '<img class="blk-flip-img" src="' . $h($frontImg) . '" alt="' . $h($frontTitle) . '" loading="lazy">';
                }
                if ($frontTitle !== '') {
                    $html .= '<h3>' . $inline($frontTitle) . '</h3>';
                }
                if ($frontText !== '') {
                    $html .= '<p>' . nl2br($inline($frontText)) . '</p>';
                }
                $html .= '</div><div class="blk-flip-back">';
                if ($backTitle !== '') {
                    $html .= '<h3>' . $inline($backTitle) . '</h3>';
                }
                if ($backText !== '') {
                    $html .= '<p>' . nl2br($inline($backText)) . '</p>';
                }
                if ($backBtnText !== '' && $backBtnUrl !== '') {
                    $html .= '<a class="blk-btn blk-btn--solid blk-btn--sm" href="' . $h($backBtnUrl) . '">' . $inline($backBtnText) . '</a>';
                }
                return $html . '</div></div></div>';

            case 'countdown':
                $untilRaw = trim((string) ($d['until'] ?? ''));
                if ($untilRaw === '') {
                    return '';
                }
                $until = strtotime($untilRaw);
                if ($until === false) {
                    return '';
                }
                $remain = max(0, $until - time());
                $days = intdiv($remain, 86400);
                $hours = intdiv($remain % 86400, 3600);
                $mins = intdiv($remain % 3600, 60);
                $secs = $remain % 60;
                $title = trim((string) ($d['title'] ?? ''));
                $html = '<div class="blk blk-countdown" data-blk="' . $id . '">'
                    . ($title !== '' ? '<div class="blk-countdown-title">' . $inline($title) . '</div>' : '');
                if ($remain <= 0) {
                    $expired = trim((string) ($d['expired_text'] ?? ''));
                    $html .= '<div class="blk-countdown-expired">' . $inline($expired !== '' ? $expired : 'Ended') . '</div>';
                } else {
                    $labels = [
                        'days' => trim((string) ($d['days_label'] ?? '')) ?: 'Days',
                        'hours' => trim((string) ($d['hours_label'] ?? '')) ?: 'Hours',
                        'minutes' => trim((string) ($d['minutes_label'] ?? '')) ?: 'Minutes',
                        'seconds' => trim((string) ($d['seconds_label'] ?? '')) ?: 'Seconds',
                    ];
                    $html .= '<div class="blk-countdown-grid">'
                        . '<div class="blk-countdown-unit"><strong>' . $days . '</strong><span>' . $inline($labels['days']) . '</span></div>'
                        . '<div class="blk-countdown-unit"><strong>' . sprintf('%02d', $hours) . '</strong><span>' . $inline($labels['hours']) . '</span></div>'
                        . '<div class="blk-countdown-unit"><strong>' . sprintf('%02d', $mins) . '</strong><span>' . $inline($labels['minutes']) . '</span></div>'
                        . '<div class="blk-countdown-unit"><strong>' . sprintf('%02d', $secs) . '</strong><span>' . $inline($labels['seconds']) . '</span></div>'
                        . '</div>';
                }
                return $html . '</div>';

            case 'share_buttons':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                if ($items === []) {
                    return '';
                }
                $url = rawurlencode(self::currentUrl());
                $networks = [
                    'facebook' => 'https://www.facebook.com/sharer/sharer.php?u=' . $url,
                    'x' => 'https://twitter.com/intent/tweet?url=' . $url,
                    'telegram' => 'https://t.me/share/url?url=' . $url,
                    'whatsapp' => 'https://wa.me/?text=' . $url,
                    'linkedin' => 'https://www.linkedin.com/sharing/share-offsite/?url=' . $url,
                    'email' => 'mailto:?body=' . $url,
                    'reddit' => 'https://www.reddit.com/submit?url=' . $url,
                ];
                $labels = ['facebook' => 'Facebook', 'x' => 'X', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'linkedin' => 'LinkedIn', 'email' => 'Email', 'reddit' => 'Reddit'];
                $html = '<div class="blk blk-share" data-blk="' . $id . '">';
                foreach ($items as $it) {
                    $net = (string) ($it['network'] ?? '');
                    if (!isset($networks[$net])) {
                        continue;
                    }
                    $label = trim((string) ($it['label'] ?? ''));
                    if ($label === '') {
                        $label = $labels[$net];
                    }
                    $html .= '<a class="blk-share-btn blk-share-btn--' . $net . '" href="' . $h($networks[$net]) . '" target="_blank" rel="noopener nofollow">' . $inline($label) . '</a>';
                }
                return $html . '</div>';

            case 'social_icons':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                $glyphs = ['facebook' => 'f', 'instagram' => 'IG', 'x' => 'X', 'youtube' => 'YT', 'tiktok' => 'TT', 'linkedin' => 'in', 'telegram' => 'TG', 'whatsapp' => 'WA', 'pinterest' => 'PT'];
                $html = '<div class="blk blk-socials" data-blk="' . $id . '">';
                $count = 0;
                foreach ($items as $it) {
                    $net = (string) ($it['network'] ?? '');
                    $link = self::safeUrl((string) ($it['url'] ?? ''));
                    if (!isset($glyphs[$net]) || $link === '') {
                        continue;
                    }
                    $html .= '<a class="blk-social blk-social--' . $net . '" href="' . $h($link) . '" target="_blank" rel="noopener nofollow" aria-label="' . $h($net) . '"><span>' . $h($glyphs[$net]) . '</span></a>';
                    $count++;
                }
                return $count > 0 ? $html . '</div>' : '';

            case 'contact_form':
                $title = trim((string) ($d['title'] ?? ''));
                return '<div class="blk blk-contact-form" data-blk="' . $id . '">'
                    . ($title !== '' ? '<h3 class="blk-contact-form-title">' . $inline($title) . '</h3>' : '')
                    . '[[contact:form]]</div>';

            case 'shortcode':
                $code = trim((string) ($d['code'] ?? ''));
                if ($code === '') {
                    return '';
                }
                return '<div class="blk blk-shortcode" data-blk="' . $id . '">' . $code . '</div>';

            case 'html':
                $htmlOut = '<div class="blk blk-html" data-blk="' . $id . '">' . (string) ($d['html'] ?? '') . '</div>';
                $js = trim((string) ($d['js'] ?? ''));
                if ($js !== '') {
                    $htmlOut .= '<script>(function(){' . "\n" . $js . "\n" . '})();</script>';
                }
                return $htmlOut;
        }
        return '';
    }

    /** 当前请求 URL（分享按钮用；CLI/测试无 Host 时回退空） */
    private static function currentUrl(): string
    {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '' || preg_match('/[^A-Za-z0-9.\-:\[\]]/', $host)) {
            return '';
        }
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        return ($https ? 'https' : 'http') . '://' . $host . $uri;
    }

    private static function button(string $text, string $url, string $style): string
    {
        if ($text === '' || $url === '') {
            return '';
        }
        $cls = $style === 'outline' ? 'btn btn-outline' : 'btn';
        return '<a class="' . $cls . ' blk-btn" href="' . Str::h($url) . '">' . Str::h($text) . '</a>';
    }

    /** 块的一行摘要，后台列表用 */
    public static function summary(array $block): string
    {
        $d = is_array($block['data'] ?? null) ? $block['data'] : [];
        foreach (['title', 'text', 'html', 'src', 'head', 'caption'] as $k) {
            $v = $d[$k] ?? '';
            if (is_string($v) && trim($v) !== '') {
                $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags($v)));
                return mb_strlen($plain) > 48 ? mb_substr($plain, 0, 48) . '…' : $plain;
            }
        }
        foreach (['items', 'rows'] as $k) {
            if (is_array($d[$k] ?? null) && $d[$k] !== []) {
                return '共 ' . count($d[$k]) . ' 项';
            }
        }
        return '';
    }
}
