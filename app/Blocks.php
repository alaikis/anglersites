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
                'desc' => '少量手写结构，按白名单净化',
                'fields' => [
                    ['key' => 'html', 'label' => 'HTML', 'type' => 'html', 'max' => 30000, 'required' => true],
                    ['key' => 'note', 'label' => '给自己留个备注', 'type' => 'text', 'max' => 120],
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
                    $out[$key] = mb_substr(Render::sanitizeHtml((string) (is_scalar($val) ? $val : ''), true), 0, (int) ($f['max'] ?? 20000));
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
    public const FREE_BLOCK_MIN_H = 120;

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
                            $soul = Db::one('SELECT conditions_json FROM variant_souls WHERE site_id = ? AND (id = ? OR name = ?) AND deleted_at IS NULL AND status = "active" LIMIT 1', [$siteId, $soulName, $soulName]);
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

            case 'html':
                return '<div class="blk blk-html" data-blk="' . $id . '">' . (string) ($d['html'] ?? '') . '</div>';
        }
        return '';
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
