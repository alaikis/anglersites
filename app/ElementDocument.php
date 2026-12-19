<?php
declare(strict_types=1);

/* ============================================================
 * Elementor 统一文档模型 v2
 *
 * 兼容扩展 page_designs 的 sections → columns → blocks 结构：
 *   - 结构节点：container（可嵌套，深度 ≤3）、template_ref、loop
 *   - 组件节点：沿用 Blocks::defs() 的 16 种组件
 *   - 扩展字段：style / responsive(tablet,mobile) / when / bindings
 * 旧 page_designs 文档与 entries._blocks 扁平数组经兼容适配器读写，
 * 不迁移存量数据；所有输入按白名单清洗，超限抛 HttpError(422)。
 * ============================================================ */

final class ElementDocument
{
    public const VERSION = 2;
    public const MAX_SECTIONS = 100;
    public const MAX_COLS = 4;
    public const MAX_BLOCKS = 300;
    public const MAX_NODES = 1000;
    public const MAX_CONTAINER_DEPTH = 3;
    public const MAX_TEMPLATE_DEPTH = 5;
    public const MAX_LOOP_LIMIT = 50;
    public const MAX_LOOP_OFFSET = 1000;
    public const MAX_BYTES = 512000;
    public const ENTRY_MAX_BYTES = 240000;

    public const BINDING_SOURCES = ['entry_field', 'site_field', 'term_field', 'token', 'template_tag'];

    private const ID_RE = '/^[A-Za-z0-9_\-]{4,40}$/';
    private const TEMPLATE_ID_RE = '/^etpl_[A-Za-z0-9]{4,30}$/';
    private const SOUL_RE = '/^[A-Za-z0-9_\-]{1,60}$/';
    private const LOOP_COLLECTION_RE = '/^[A-Za-z0-9][A-Za-z0-9_\-]{0,39}$/';

    /* ---------------- ID ---------------- */

    public static function newId(string $prefix): string
    {
        $prefix = rtrim($prefix, '_');
        if ($prefix === '') {
            $prefix = 'el';
        }
        return $prefix . '_' . bin2hex(random_bytes(6));
    }

    /* ---------------- 文档规范化 ---------------- */

    /**
     * 规范化整份文档。
     * @param mixed $raw 原始文档（v2 / 旧 v1 sections / 旧 _blocks）
     * @param bool  $entry 条目正文模式：仅允许单 section + 单 column，字节上限 240000
     * @return array{version:int,sections:array<int,array>}
     */
    public static function normalizeDoc(mixed $raw, bool $entry = false): array
    {
        if (!is_array($raw)) {
            return ['version' => self::VERSION, 'sections' => []];
        }
        if (!isset($raw['sections']) && isset($raw['_blocks']) && is_array($raw['_blocks'])) {
            $raw = ['sections' => [[
                'id' => self::newId('sec'),
                'settings' => [],
                'columns' => [[
                    'id' => self::newId('col'),
                    'width' => 1,
                    'blocks' => $raw['_blocks'],
                ]],
            ]]];
        }
        $rawSections = is_array($raw['sections'] ?? null) ? $raw['sections'] : [];
        if ($entry && count($rawSections) > 1) {
            throw new HttpError('条目文档仅支持单个 section', 422);
        }
        if (count($rawSections) > self::MAX_SECTIONS) {
            throw new HttpError('section 数超过上限 ' . self::MAX_SECTIONS, 422);
        }

        $nodeCount = 0;
        $sections = [];
        foreach ($rawSections as $sec) {
            if (!is_array($sec)) {
                continue;
            }
            $sections[] = self::normalizeSection($sec, $nodeCount, $entry);
        }

        $doc = ['version' => self::VERSION, 'sections' => $sections];
        $bytes = strlen((string) json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $limit = $entry ? self::ENTRY_MAX_BYTES : self::MAX_BYTES;
        if ($bytes > $limit) {
            throw new HttpError($entry ? '条目文档超过 ' . (self::ENTRY_MAX_BYTES / 1000) . 'KB 上限' : '文档超过大小上限', 422);
        }
        return $doc;
    }

    /** 模板文档规范化（与页面文档共用上限/白名单） */
    public static function normalizeTemplateDoc(mixed $raw): array
    {
        return self::normalizeDoc($raw, false);
    }

    /**
     * entries._blocks 扁平数组 → 统一文档（单 section + 单 column）。
     */
    public static function fromEntryBlocks(array $blocks): array
    {
        return self::normalizeDoc([
            'sections' => [[
                'id' => self::newId('sec'),
                'settings' => [],
                'columns' => [[
                    'id' => self::newId('col'),
                    'width' => 1,
                    'blocks' => $blocks,
                ]],
            ]],
        ], true);
    }

    /**
     * 统一文档 → entries._blocks 扁平数组；仅接受单 section + 单 column。
     */
    public static function toEntryBlocks(array $doc): array
    {
        $norm = self::normalizeDoc($doc, true);
        $sections = $norm['sections'] ?? [];
        if ($sections === []) {
            return [];
        }
        if (count($sections) > 1) {
            throw new HttpError('条目文档仅支持单个 section', 422);
        }
        $cols = is_array($sections[0]['columns'] ?? null) ? $sections[0]['columns'] : [];
        if (count($cols) > 1) {
            throw new HttpError('条目文档仅支持单个 column', 422);
        }
        if ($cols === []) {
            return [];
        }
        return is_array($cols[0]['blocks'] ?? null) ? $cols[0]['blocks'] : [];
    }

    /**
     * 在统一文档（v2 或旧 entries._blocks 扁平数组）里按 ID 找节点。
     * 支持 sec_xxx / col_xxx / blk_xxx / el_xxx（container、loop、template_ref 等组件节点 id）。
     * 命中返回 [节点数组, 路径数组]；路径是「从 section 根到该节点的坐标」，
     * 例如 [sec, col, block, containerBlock, ...]；未命中返回 null。
     *
     * 说明：
     *  - section / column 节点本身也带 id，可直接按 sec_/col_ 命中；
     *  - 组件 / container / loop / template_ref 节点都挂在 blocks / empty_blocks 列表下，
     *    递归查找覆盖嵌套（container 内嵌、loop 空态）。
     *
     * @return array{node:array,path:array<int, mixed>}|null
     */
    public static function findNodeById(mixed $doc, string $id): ?array
    {
        $id = trim($id);
        if ($id === '' || !preg_match(self::ID_RE, $id)) {
            return null;
        }
        // 扁平数组（entries._blocks）→ 包成单 section/单 column 再找
        if (array_is_list($doc)) {
            $wrapped = ['sections' => [[
                'id' => 'sec_flatroot',
                'settings' => [],
                'columns' => [['id' => 'col_flatroot', 'width' => 1, 'blocks' => $doc]],
            ]]];
            $doc = self::normalizeDoc($wrapped, false);
        }
        if (!is_array($doc) || !is_array($doc['sections'] ?? null)) {
            return null;
        }
        foreach ($doc['sections'] as $i => $sec) {
            if (!is_array($sec)) {
                continue;
            }
            // section 本身
            if ((string) ($sec['id'] ?? '') === $id) {
                return ['node' => $sec, 'path' => ['sections', $i]];
            }
            // 逐 column：column 本身 + 其 blocks（递归 container/loop）
            foreach ((array) ($sec['columns'] ?? []) as $j => $col) {
                if (!is_array($col)) {
                    continue;
                }
                if ((string) ($col['id'] ?? '') === $id) {
                    return ['node' => $col, 'path' => ['sections', $i, 'columns', $j]];
                }
                $found = self::findNodeInBlockList(
                    is_array($col['blocks'] ?? null) ? $col['blocks'] : [],
                    $id,
                    ['sections', $i, 'columns', $j, 'blocks']
                );
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    private static function findNodeInBlockList(array $blocks, string $id, array $basePath): ?array
    {
        foreach ($blocks as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            if ((string) ($node['id'] ?? '') === $id) {
                $path = $basePath;
                $path[] = $i;
                return ['node' => $node, 'path' => $path];
            }
            // container / loop：递归 blocks
            if (is_array($node['blocks'] ?? null)) {
                $path = $basePath;
                $path[] = $i;
                $path[] = 'blocks';
                $found = self::findNodeInBlockList($node['blocks'], $id, $path);
                if ($found !== null) {
                    return $found;
                }
            }
            // loop：递归 empty_blocks
            if ((string) ($node['type'] ?? '') === 'loop' && is_array($node['empty_blocks'] ?? null)) {
                $path = $basePath;
                $path[] = $i;
                $path[] = 'empty_blocks';
                $found = self::findNodeInBlockList($node['empty_blocks'], $id, $path);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * 按 ID 把节点替换为新 payload（原地修改，返回是否替换成功）。
     * 路径语义与 findNodeById 一致；新节点须保持同类型（section/column/block）。
     * @param array{node:array,path:array<int, mixed>} $found findNodeById 的返回值
     */
    public static function replaceNodeById(mixed &$doc, string $id, array $newNode): bool
    {
        $found = self::findNodeById($doc, $id);
        if ($found === null) {
            return false;
        }
        $path = $found['path'];
        if (count($path) < 2) {
            return false;
        }
        // section / column：直接替换
        if (count($path) === 2) {
            $doc['sections'][$path[1]] = $newNode;
            return true;
        }
        if (count($path) === 4 && $path[2] === 'columns') {
            $doc['sections'][$path[1]][$path[2]][$path[3]] = $newNode;
            return true;
        }
        // blocks / 嵌套：沿路径下钻到父列表
        $ref = &$doc;
        $depth = count($path);
        for ($k = 0; $k < $depth - 1; $k++) {
            $key = $path[$k];
            if (!is_array($ref) || !array_key_exists($key, $ref)) {
                return false;
            }
            $ref = &$ref[$key];
        }
        // 末位是列表下标
        $last = $path[$depth - 1];
        if (is_array($ref) && array_key_exists($last, $ref)) {
            $ref[$last] = $newNode;
            return true;
        }
        return false;
    }

    /**
     * 按 ID 取出节点 payload（快照用）。未命中返回 null。
     * 返回的 node 即快照 doc 里的节点本体；调用方一般包一层 {node, node_id} 存 doc_json。
     */
    public static function nodePayloadById(mixed $doc, string $id): ?array
    {
        $found = self::findNodeById($doc, $id);
        return $found !== null ? ['node' => $found['node'], 'node_id' => $id] : null;
    }

    /* ---------------- 节点规范化 ---------------- */

    private static function normalizeSection(array $sec, int &$nodeCount, bool $entry): array
    {
        self::bumpNode($nodeCount);
        $id = self::cleanId($sec['id'] ?? '', 'sec');
        $settings = self::cleanSectionSettings(is_array($sec['settings'] ?? null) ? $sec['settings'] : []);
        $rawCols = is_array($sec['columns'] ?? null) ? $sec['columns'] : [];
        if ($rawCols === [] && is_array($sec['blocks'] ?? null)) {
            // 旧格式：blocks 直接在 section 下 → 包一层单 column
            $rawCols = [[
                'id' => self::newId('col'),
                'width' => 1,
                'blocks' => $sec['blocks'],
            ]];
        }
        if ($entry && count($rawCols) > 1) {
            throw new HttpError('条目文档仅支持单个 column', 422);
        }
        if (count($rawCols) > self::MAX_COLS) {
            throw new HttpError('列数超过上限 ' . self::MAX_COLS, 422);
        }
        $cols = [];
        foreach ($rawCols as $col) {
            if (!is_array($col)) {
                continue;
            }
            $cols[] = self::normalizeColumn($col, $nodeCount, $entry);
        }
        $out = ['id' => $id, 'settings' => $settings];
        self::attachCommonStyle($out, $sec);
        $out['columns'] = $cols;
        return $out;
    }

    private static function normalizeColumn(array $col, int &$nodeCount, bool $entry): array
    {
        self::bumpNode($nodeCount);
        $id = self::cleanId($col['id'] ?? '', 'col');
        $width = max(1, min(self::MAX_COLS, (int) ($col['width'] ?? 1)));
        $blocks = self::normalizeBlockList(
            is_array($col['blocks'] ?? null) ? $col['blocks'] : [],
            $nodeCount,
            0,
            false,
            $entry
        );
        $out = ['id' => $id, 'width' => $width];
        self::attachCommonStyle($out, $col);
        $out['blocks'] = $blocks;
        return $out;
    }

    private static function normalizeBlockList(
        array $rawBlocks,
        int &$nodeCount,
        int $containerDepth,
        bool $insideLoop,
        bool $entry
    ): array {
        $out = [];
        foreach ($rawBlocks as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $node = self::normalizeNode($raw, $nodeCount, $containerDepth, $insideLoop, $entry);
            if ($node === null) {
                continue;
            }
            $out[] = $node;
            if (count($out) > self::MAX_BLOCKS) {
                throw new HttpError('单列表块数超过上限 ' . self::MAX_BLOCKS, 422);
            }
        }
        return $out;
    }

    private static function normalizeNode(
        array $raw,
        int &$nodeCount,
        int $containerDepth,
        bool $insideLoop,
        bool $entry
    ): ?array {
        $type = trim((string) (is_scalar($raw['type'] ?? null) ? $raw['type'] : ''));
        if ($type === '') {
            return null;
        }

        // 组件节点：复用 Blocks::normalize，保留扩展字段
        if (Blocks::def($type) !== null) {
            $block = Blocks::normalize($raw);
            if ($block === null) {
                return null;
            }
            $when = self::cleanWhen($raw['when'] ?? null);
            if ($when !== null) {
                $block['when'] = $when;
            }
            $responsive = self::cleanResponsive($raw['responsive'] ?? null);
            if ($responsive !== []) {
                $block['responsive'] = $responsive;
            }
            $bindings = self::cleanBindings($type, $raw['bindings'] ?? null);
            if ($bindings !== []) {
                $block['bindings'] = $bindings;
            }
            self::bumpNode($nodeCount);
            return $block;
        }

        switch ($type) {
            case 'container':
                if ($containerDepth >= self::MAX_CONTAINER_DEPTH) {
                    return null;
                }
                self::bumpNode($nodeCount);
                $out = [
                    'id' => self::cleanId($raw['id'] ?? '', 'el'),
                    'type' => 'container',
                    'settings' => self::cleanContainerSettings(is_array($raw['settings'] ?? null) ? $raw['settings'] : []),
                ];
                self::attachCommonStyle($out, $raw);
                $out['blocks'] = self::normalizeBlockList(
                    is_array($raw['blocks'] ?? null) ? $raw['blocks'] : [],
                    $nodeCount,
                    $containerDepth + 1,
                    $insideLoop,
                    $entry
                );
                return $out;

            case 'loop':
                if ($insideLoop) {
                    return null;
                }
                $settings = self::cleanLoopSettings(is_array($raw['settings'] ?? null) ? $raw['settings'] : []);
                if ($settings === []) {
                    return null;
                }
                self::bumpNode($nodeCount);
                $out = [
                    'id' => self::cleanId($raw['id'] ?? '', 'el'),
                    'type' => 'loop',
                    'settings' => $settings,
                ];
                self::attachCommonStyle($out, $raw);
                $out['blocks'] = self::normalizeBlockList(
                    is_array($raw['blocks'] ?? null) ? $raw['blocks'] : [],
                    $nodeCount,
                    $containerDepth,
                    true,
                    $entry
                );
                $out['empty_blocks'] = self::normalizeBlockList(
                    is_array($raw['empty_blocks'] ?? null) ? $raw['empty_blocks'] : [],
                    $nodeCount,
                    $containerDepth,
                    true,
                    $entry
                );
                return $out;

            case 'template_ref':
                $templateId = trim((string) (is_scalar($raw['template_id'] ?? null) ? $raw['template_id'] : ''));
                if ($templateId === '' || !preg_match(self::TEMPLATE_ID_RE, $templateId)) {
                    return null;
                }
                self::bumpNode($nodeCount);
                $out = [
                    'id' => self::cleanId($raw['id'] ?? '', 'el'),
                    'type' => 'template_ref',
                    'template_id' => $templateId,
                ];
                $layout = Blocks::cleanLayout(is_array($raw['layout'] ?? null) ? $raw['layout'] : []);
                if ($layout !== []) {
                    $out['layout'] = $layout;
                }
                self::attachCommonStyle($out, $raw);
                return $out;

            default:
                return null;
        }
    }

    /** style / responsive / when 通用附加（仅写非空值） */
    private static function attachCommonStyle(array &$out, array $raw): void
    {
        $style = self::cleanStyle($raw['style'] ?? null);
        if ($style !== []) {
            $out['style'] = $style;
        }
        $responsive = self::cleanResponsive($raw['responsive'] ?? null);
        if ($responsive !== []) {
            $out['responsive'] = $responsive;
        }
        $when = self::cleanWhen($raw['when'] ?? null);
        if ($when !== null) {
            $out['when'] = $when;
        }
    }

    private static function bumpNode(int &$nodeCount, int $add = 1): void
    {
        $nodeCount += $add;
        if ($nodeCount > self::MAX_NODES) {
            throw new HttpError('文档节点数超过上限 ' . self::MAX_NODES, 422);
        }
    }

    private static function cleanId(mixed $raw, string $prefix): string
    {
        $id = trim((string) (is_scalar($raw) ? $raw : ''));
        if ($id !== '' && preg_match(self::ID_RE, $id)) {
            return $id;
        }
        return self::newId($prefix);
    }

    /* ---------------- 设置/样式/条件/绑定清洗 ---------------- */

    public static function cleanStyle(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        return Blocks::cleanStyle($raw);
    }

    public static function cleanResponsive(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (['tablet', 'mobile'] as $device) {
            if (!is_array($raw[$device] ?? null)) {
                continue;
            }
            $style = Blocks::cleanStyle($raw[$device]);
            if ($style !== []) {
                $out[$device] = $style;
            }
        }
        return $out;
    }

    /**
     * 组件字段绑定清洗：仅允许该组件字段 key、白名单 source 与合法 key。
     */
    public static function cleanBindings(string $widgetType, mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $def = Blocks::def($widgetType);
        if ($def === null) {
            return [];
        }
        $allowed = [];
        foreach ($def['fields'] as $f) {
            $allowed[(string) $f['key']] = true;
        }
        $out = [];
        foreach ($raw as $fieldKey => $binding) {
            $fieldKey = (string) $fieldKey;
            if (!isset($allowed[$fieldKey]) || !is_array($binding)) {
                continue;
            }
            $source = strtolower(trim((string) (is_scalar($binding['source'] ?? null) ? $binding['source'] : '')));
            if (!in_array($source, self::BINDING_SOURCES, true)) {
                continue;
            }
            $key = trim((string) (is_scalar($binding['key'] ?? null) ? $binding['key'] : ''));
            if ($key === '') {
                continue;
            }
            if ($source === 'template_tag') {
                if (strlen($key) > 100 || !preg_match('/^[a-z][a-z0-9_]*:[^\[\]<>]*$/i', $key)) {
                    continue;
                }
            } elseif (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $key) || str_starts_with($key, '_')) {
                continue;
            }
            $clean = ['source' => $source, 'key' => $key];
            $args = self::cleanBindingArgs($binding['args'] ?? null);
            if ($args !== []) {
                $clean['args'] = $args;
            }
            $out[$fieldKey] = $clean;
        }
        return $out;
    }

    private static function cleanBindingArgs(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (count($out) >= 10) {
                break;
            }
            $k = (string) $k;
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,20}$/', $k)) {
                continue;
            }
            if (is_string($v)) {
                $out[$k] = mb_substr(trim($v), 0, 200);
            } elseif (is_int($v) || is_float($v) || is_bool($v)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * when 条件清洗：内联条件数组、JSON 字符串或 soul:<name>；
     * 非法结构/含机器判定字段一律丢弃返回 null。
     */
    public static function cleanWhen(mixed $raw): mixed
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
            if (str_starts_with($raw, 'soul:')) {
                $name = substr($raw, 5);
                return preg_match(self::SOUL_RE, $name) ? 'soul:' . $name : null;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return null;
            }
            return self::validateConditionArray($decoded);
        }
        if (is_array($raw)) {
            return self::validateConditionArray($raw);
        }
        return null;
    }

    private static function validateConditionArray(array $conds): ?array
    {
        if ($conds === [] || ($conds['all'] ?? null) === []) {
            return null;
        }
        $errs = Conditions::validate($conds);
        if ($errs !== []) {
            return null;
        }
        return $conds;
    }

    private static function cleanSectionSettings(array $in): array
    {
        $out = [];
        if (isset($in['bg']) && is_string($in['bg']) && preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', trim($in['bg']))) {
            $out['bg'] = strtolower(trim($in['bg']));
        }
        if (isset($in['padding']) && is_string($in['padding'])) {
            $val = trim($in['padding']);
            if (preg_match('/^\d+(\s\d+)?$/', $val)) {
                $out['padding'] = $val;
            }
        }
        if (isset($in['max_width']) && is_numeric($in['max_width'])) {
            $out['max_width'] = max(320, min(1400, (int) $in['max_width']));
        }
        if (isset($in['gap']) && is_numeric($in['gap'])) {
            $out['gap'] = max(0, min(100, (int) $in['gap']));
        }
        return $out;
    }

    private static function cleanContainerSettings(array $in): array
    {
        $out = [];
        $direction = $in['direction'] ?? 'column';
        $out['direction'] = in_array($direction, ['column', 'row'], true) ? $direction : 'column';
        if (isset($in['gap']) && is_numeric($in['gap'])) {
            $out['gap'] = max(0, min(100, (int) $in['gap']));
        }
        $align = $in['align'] ?? 'stretch';
        $out['align'] = in_array($align, ['stretch', 'flex-start', 'center', 'flex-end'], true) ? $align : 'stretch';
        $justify = $in['justify'] ?? 'flex-start';
        $out['justify'] = in_array($justify, ['flex-start', 'center', 'flex-end', 'space-between'], true) ? $justify : 'flex-start';
        if (isset($in['wrap'])) {
            $out['wrap'] = (bool) $in['wrap'];
        }
        if (isset($in['max_width']) && is_numeric($in['max_width'])) {
            $out['max_width'] = max(320, min(1400, (int) $in['max_width']));
        }
        return $out;
    }

    private static function cleanLoopSettings(array $in): array
    {
        $col = trim((string) (is_scalar($in['collection'] ?? null) ? $in['collection'] : ''));
        if ($col === '' || !preg_match(self::LOOP_COLLECTION_RE, $col)) {
            return [];
        }
        $limit = isset($in['limit']) && is_numeric($in['limit']) ? (int) $in['limit'] : 10;
        $offset = isset($in['offset']) && is_numeric($in['offset']) ? (int) $in['offset'] : 0;
        $order = (string) (is_scalar($in['order'] ?? null) ? $in['order'] : 'recent');
        if (!in_array($order, ['recent', 'oldest'], true)) {
            $order = 'recent';
        }
        return [
            'collection' => $col,
            'limit' => max(1, min(self::MAX_LOOP_LIMIT, $limit)),
            'offset' => max(0, min(self::MAX_LOOP_OFFSET, $offset)),
            'order' => $order,
        ];
    }
}
