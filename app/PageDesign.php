<?php
declare(strict_types=1);

/* ============================================================
 * 整页可视化设计器：section > columns > blocks 三层嵌套
 *
 * 数据落在 page_designs.blocks_json，结构：
 *   {"sections": [{"id":"sec_xxx","settings":{...},"columns":[
 *       {"id":"col_xxx","width":1,"blocks":[
 *           {"id":"blk_xxx","type":"hero","data":{...},"style":{...},"layout":{...}}
 *       ]}
 *   ]}]}
 *
 * 渲染复用 Blocks::renderBlock（16 组件 + 自由画布 + 变体），
 * section/columns 只是 CSS 包装层。
 * ============================================================ */

final class PageDesign
{
    public const MAX_SECTIONS = 100;
    public const MAX_COLS     = 4;
    public const MAX_BLOCKS   = 300; // per section

    /** 生成 pd_ 前缀 ID */
    public static function newId(): string
    {
        return 'pd_' . bin2hex(random_bytes(6));
    }

    /** 生成 sec_ 前缀 ID */
    public static function newSectionId(): string
    {
        return 'sec_' . bin2hex(random_bytes(4));
    }

    /** 生成 col_ 前缀 ID */
    public static function newColumnId(): string
    {
        return 'col_' . bin2hex(random_bytes(4));
    }

    /* ---------------- CRUD ---------------- */

    public static function listOf(string $siteId): array
    {
        return Db::all(
            'SELECT * FROM page_designs WHERE site_id = ? AND deleted_at IS NULL ORDER BY updated_at DESC',
            [$siteId]
        );
    }

    public static function get(string $id): ?array
    {
        return Db::one('SELECT * FROM page_designs WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    public static function getBySlug(string $siteId, string $slug, bool $publishedOnly = true): ?array
    {
        $sql = 'SELECT * FROM page_designs WHERE site_id = ? AND slug = ? AND deleted_at IS NULL';
        $params = [$siteId, $slug];
        if ($publishedOnly) {
            $sql .= " AND status = 'published'";
        }
        return Db::one($sql, $params);
    }

    public static function create(string $siteId, string $slug, string $name = ''): array
    {
        $slug = Str::slugOf($slug !== '' ? $slug : $name);
        if ($slug === '') {
            throw new HttpError('slug 或 name 至少填一个', 422);
        }
        $existing = Db::one('SELECT id FROM page_designs WHERE site_id = ? AND slug = ? AND deleted_at IS NULL', [$siteId, $slug]);
        if ($existing) {
            throw new HttpError('slug「' . $slug . '」已存在', 409);
        }
        $id = self::newId();
        $now = Str::now();
        Db::insert('page_designs', [
            'id' => $id, 'site_id' => $siteId, 'slug' => $slug,
            'name' => Str::h($name), 'blocks_json' => '{}', 'settings_json' => '{}',
            'status' => 'draft', '_rev' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        return self::get($id);
    }

    public static function update(string $id, array $data, int $rev): array
    {
        $row = self::get($id);
        if (!$row) {
            throw new HttpError('设计不存在', 404);
        }
        if ((int) $row['_rev'] !== $rev) {
            throw new HttpError('版本冲突，请刷新后重试', 409);
        }
        $sets = [];
        if (isset($data['name'])) {
            $sets['name'] = Str::h((string) $data['name']);
        }
        if (isset($data['blocks_json'])) {
            $doc = self::normalizeDoc(is_array($data['blocks_json']) ? $data['blocks_json'] : json_decode((string) $data['blocks_json'], true));
            $sets['blocks_json'] = json_encode($doc, JSON_UNESCAPED_UNICODE);
        }
        if (isset($data['settings_json'])) {
            $sets['settings_json'] = json_encode(self::normalizeSettings(is_array($data['settings_json']) ? $data['settings_json'] : json_decode((string) $data['settings_json'], true)), JSON_UNESCAPED_UNICODE);
        }
        if (isset($data['status']) && in_array($data['status'], ['draft', 'published', 'trashed'], true)) {
            $sets['status'] = $data['status'];
        }
        if ($sets === []) {
            return $row;
        }
        $sets['_rev'] = $rev + 1;
        $sets['updated_at'] = Str::now();
        Db::update('page_designs', $sets, 'id = :id AND _rev = :rev', ['id' => $id, 'rev' => $rev]);
        return self::get($id);
    }

    public static function delete(string $id): void
    {
        Db::q('UPDATE page_designs SET deleted_at = ?, updated_at = ? WHERE id = ?', [Str::now(), Str::now(), $id]);
    }

    /* ---------------- 文档规范化 ---------------- */

    /**
     * 校验 + 清洗三层结构：sections → columns → blocks。
     * sections 为 null/空 → 包一层单 section + 单 column（兼容旧数据）。
     * 超上限直接抛 422。
     */
    public static function normalizeDoc(mixed $raw): array
    {
        $sections = [];
        if (is_array($raw) && isset($raw['sections']) && is_array($raw['sections'])) {
            $sections = $raw['sections'];
        } elseif (is_array($raw) && isset($raw['_blocks']) && is_array($raw['_blocks'])) {
            // 兼容旧 entries._blocks 格式：自动包一层单 section + 单 column
            $sections = [[
                'id' => self::newSectionId(),
                'settings' => [],
                'columns' => [[
                    'id' => self::newColumnId(),
                    'width' => 1,
                    'blocks' => $raw['_blocks'],
                ]],
            ]];
        }

        if ($sections === []) {
            return ['sections' => []];
        }
        if (count($sections) > self::MAX_SECTIONS) {
            throw new HttpError('section 数超过上限 ' . self::MAX_SECTIONS, 422);
        }

        $out = [];
        foreach ($sections as $i => $sec) {
            if (!is_array($sec)) {
                continue;
            }
            $secId = self::cleanSectionId($sec['id'] ?? '');
            $secSettings = self::cleanSectionSettings(is_array($sec['settings'] ?? null) ? $sec['settings'] : []);
            $cols = [];
            $secBlocks = is_array($sec['blocks'] ?? null) ? $sec['blocks'] : [];
            $secCols = is_array($sec['columns'] ?? null) ? $sec['columns'] : [];

            if ($secCols !== []) {
                // 新格式：columns 数组
                if (count($secCols) > self::MAX_COLS) {
                    throw new HttpError('section ' . ($i + 1) . ' 列数超过上限 ' . self::MAX_COLS, 422);
                }
                foreach ($secCols as $col) {
                    if (!is_array($col)) {
                        continue;
                    }
                    $colId = self::cleanSectionId($col['id'] ?? '');
                    $colWidth = max(1, min(self::MAX_COLS, (int) ($col['width'] ?? 1)));
                    $colBlocks = self::cleanBlocks(is_array($col['blocks'] ?? null) ? $col['blocks'] : []);
                    $cols[] = ['id' => $colId, 'width' => $colWidth, 'blocks' => $colBlocks];
                }
            } else {
                // 旧格式：blocks 直接在 section 下 → 自动包一层单 column
                $colBlocks = self::cleanBlocks($secBlocks);
                $cols[] = ['id' => self::newColumnId(), 'width' => 1, 'blocks' => $colBlocks];
            }

            $out[] = ['id' => $secId, 'settings' => $secSettings, 'columns' => $cols];
        }
        return ['sections' => $out];
    }

    /** 清洗 blocks 数组（复用 Blocks::normalize） */
    private static function cleanBlocks(array $raw): array
    {
        $out = [];
        foreach ($raw as $block) {
            $normalized = \Blocks::normalize($block);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
            if (count($out) > self::MAX_BLOCKS) {
                throw new HttpError('单 section 块数超过上限 ' . self::MAX_BLOCKS, 422);
            }
        }
        return $out;
    }

    private static function cleanSectionId(string $id): string
    {
        $id = trim($id);
        if ($id !== '' && preg_match('/^[A-Za-z0-9_\-]{4,40}$/', $id)) {
            return $id;
        }
        return self::newSectionId();
    }

    /** 清洗 section 设置（bg/padding/max_width/gap） */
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

    /** 清洗 settings（noindex + tokens + 通用设置） */
    public static function normalizeSettings(mixed $raw): array
    {
        $out = ['noindex' => false, 'tokens' => []];
        if (is_array($raw)) {
            $out['noindex'] = !empty($raw['noindex']);
            if (is_array($raw['tokens'] ?? null)) {
                $out['tokens'] = $raw['tokens'];
            }
        }
        return $out;
    }

    /* ---------------- 渲染 ---------------- */

    /**
     * 渲染整页设计：遍历 sections → columns → blocks。
     * 复用 Blocks::renderBlock（16 组件 + 自由画布 + 变体）。
     * section 设 bg/padding/max-width，column 按 12 栅格 % 宽度。
     */
    public static function render(array $doc, ?string $siteId = null): string
    {
        $sections = $doc['sections'] ?? [];
        if ($sections === []) {
            return '';
        }

        $parts = [];
        foreach ($sections as $sec) {
            $secSettings = is_array($sec['settings'] ?? null) ? $sec['settings'] : [];
            $cols = is_array($sec['columns'] ?? null) ? $sec['columns'] : [];

            // section 容器样式
            $secStyle = '';
            if (isset($secSettings['bg'])) {
                $secStyle .= 'background:' . $secSettings['bg'] . ';';
            }
            if (isset($secSettings['padding'])) {
                $secStyle .= 'padding:' . $secSettings['padding'] . ';';
            }
            $secAttr = $secStyle !== '' ? ' style="' . $secStyle . '"' : '';

            // columns 容器
            $colParts = [];
            $totalWidth = 0;
            foreach ($cols as $col) {
                $w = max(1, min(self::MAX_COLS, (int) ($col['width'] ?? 1)));
                $totalWidth += $w;
            }
            if ($totalWidth === 0) {
                $totalWidth = 1;
            }

            foreach ($cols as $col) {
                $w = max(1, min(self::MAX_COLS, (int) ($col['width'] ?? 1)));
                $pct = (int) round(($w / $totalWidth) * 100);
                $colStyle = 'width:' . $pct . '%;';
                if (isset($secSettings['gap'])) {
                    $colStyle .= 'padding:0 ' . ((int) $secSettings['gap']) . 'px;';
                }
                $colAttr = ' style="' . $colStyle . '"' . ' class="pd-col pd-col--' . $w . '"' . ($colStyle !== '' ? '' : '');

                // blocks 渲染（复用 Blocks::renderDocument 的单 column 内逻辑）
                $blocks = is_array($col['blocks'] ?? null) ? $col['blocks'] : [];
                $colHtml = self::renderBlocks($blocks, $siteId, $col['id'] ?? '');

                $colParts[] = '<div class="pd-col pd-col--' . $w . '"' . ($colStyle !== '' ? ' style="' . htmlspecialchars($colStyle, ENT_QUOTES) . '"' : '') . '>' . $colHtml . '</div>';
            }

            $maxW = isset($secSettings['max_width']) ? 'max-width:' . (int) $secSettings['max_width'] . 'px;margin:0 auto;' : 'max-width:1200px;margin:0 auto;';
            $innerStyle = $totalWidth > 1 ? 'display:flex;flex-wrap:wrap;' . $maxW : $maxW;

            $secHtml = '<section class="pd-section"' . $secAttr . '><div class="pd-section-inner" style="' . htmlspecialchars($innerStyle, ENT_QUOTES) . '">'
                . implode("\n", $colParts) . '</div></section>';
            $parts[] = $secHtml;
        }

        return '<div class="pd-doc">' . implode("\n", $parts) . '</div>';
    }

    /**
     * 渲染单 column 内的 blocks（复用 Blocks::renderDocument 逻辑）
     */
    private static function renderBlocks(array $blocks, ?string $siteId, string $colId): string
    {
        if ($blocks === []) {
            return '';
        }
        $ctx = [];
        $hasFree = false;
        $parsed = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null)) {
                continue;
            }
            $html = \Blocks::renderBlock($block, $ctx);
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
            $out = [];
            foreach ($parsed as $p) {
                $ref = (string) ($p['block']['id'] ?? '');
                $css = \Blocks::styleToCss(is_array($p['block']['style'] ?? null) ? $p['block']['style'] : []);
                $attr = $css !== '' ? ' style="' . htmlspecialchars($css, ENT_QUOTES) . '"' : '';
                $out[] = '<div class="blk-wrap" data-blkref="' . htmlspecialchars($ref, ENT_QUOTES) . '"' . $attr . '>' . $p['html'] . '</div>';
            }
            return '<div class="blk-doc">' . implode("\n", $out) . '</div>';
        }

        // 自由画布
        $height = \Blocks::freeDocHeight(array_map(static fn($p) => $p['block'], $parsed));
        $lines = [];
        foreach ($parsed as $p) {
            $ref = (string) ($p['block']['id'] ?? '');
            $style = \Blocks::styleToCss(is_array($p['block']['style'] ?? null) ? $p['block']['style'] : []);
            if ($p['mode'] === 'free') {
                $style = $style !== '' ? $style . ';' . \Blocks::freeCss($p['layout']) : \Blocks::freeCss($p['layout']);
            }
            $attr = $style !== '' ? ' style="' . htmlspecialchars($style, ENT_QUOTES) . '"' : '';
            $lines[] = '<div class="blk-wrap" data-blkref="' . htmlspecialchars($ref, ENT_QUOTES) . '"' . $attr . '>' . $p['html'] . '</div>';
        }
        return '<div class="blk-doc blk-doc--free" style="position:relative;min-height:' . (int) $height . 'px;">'
            . implode("\n", $lines) . '</div>';
    }

    /* ---------------- 全局样式 ---------------- */

    /**
     * 从 settings.tokens 生成 :root{--t-*} CSS（复用 Templates::SLOTS 定义）
     */
    public static function css(array $settings): string
    {
        $tokens = is_array($settings['tokens'] ?? null) ? $settings['tokens'] : [];
        if ($tokens === []) {
            return '';
        }
        $parts = [];
        foreach (\Templates::SLOTS as $key => $slot) {
            if (!isset($tokens[$key])) {
                continue;
            }
            $val = $tokens[$key];
            switch ($slot['type']) {
                case 'color':
                    if (is_string($val) && preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $val)) {
                        $parts[] = '--t-' . $key . ':' . strtolower($val);
                    }
                    break;
                case 'range':
                    if (is_numeric($val)) {
                        $unit = $slot['unit'] ?? '';
                        $parts[] = '--t-' . $key . ':' . (int) $val . $unit;
                    }
                    break;
                case 'choice':
                    if (is_string($val)) {
                        $parts[] = '--t-' . $key . ':' . $val;
                    }
                    break;
                case 'text':
                    if (is_string($val)) {
                        $parts[] = '--t-' . $key . ":'" . Str::h($val) . "'";
                    }
                    break;
            }
        }
        if ($parts === []) {
            return '';
        }
        return ':root{' . implode(';', $parts) . '}';
    }
}
