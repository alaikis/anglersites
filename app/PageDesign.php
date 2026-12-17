<?php
declare(strict_types=1);

require_once __DIR__ . '/ElementDocument.php';
require_once __DIR__ . '/DesignTokens.php';
require_once __DIR__ . '/ElementRenderer.php';
require_once __DIR__ . '/ElementRevisions.php';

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
    public const HOME_SLUG    = 'home'; // 保留 slug：站点首页设计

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

    /* ---------------- 首页设计（slug = home） ---------------- */

    /** 已发布的首页设计（前台 `/` 渲染用） */
    public static function home(string $siteId): ?array
    {
        return self::getBySlug($siteId, self::HOME_SLUG, true);
    }

    /** 后台「首页设计」入口：有就返回现有（任意状态），没有就建一条草稿 */
    public static function getOrCreateHome(string $siteId): array
    {
        $row = Db::one(
            'SELECT * FROM page_designs WHERE site_id = ? AND slug = ? AND deleted_at IS NULL',
            [$siteId, self::HOME_SLUG]
        );
        if ($row !== null) {
            return $row;
        }
        return self::create($siteId, self::HOME_SLUG, '首页');
    }

    /** 发布 / 下线（站点归属校验 + CAS 乐观锁） */
    public static function setStatus(string $siteId, string $id, string $status): array
    {
        if (!in_array($status, ['draft', 'published', 'trashed'], true)) {
            throw new HttpError('非法状态', 422);
        }
        $row = self::get($id);
        if (!$row || (string) $row['site_id'] !== $siteId) {
            throw new HttpError('设计不存在', 404);
        }
        return self::update($id, ['status' => $status], (int) $row['_rev']);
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
        $row = self::get($id);
        if ($row !== null) {
            $doc = json_decode((string) ($row['blocks_json'] ?? '{}'), true);
            $settings = json_decode((string) ($row['settings_json'] ?? '{}'), true);
            ElementRevisions::record(
                $siteId,
                'page_design',
                $id,
                (int) $row['_rev'],
                is_array($doc) ? $doc : [],
                is_array($settings) ? $settings : [],
                'create'
            );
        }
        return $row ?? [];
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
        $updated = self::get($id);
        if ($updated !== null) {
            $siteId = (string) ($updated['site_id'] ?? '');
            if ($siteId !== '') {
                $doc = json_decode((string) ($updated['blocks_json'] ?? '{}'), true);
                $settings = json_decode((string) ($updated['settings_json'] ?? '{}'), true);
                ElementRevisions::record(
                    $siteId,
                    'page_design',
                    $id,
                    (int) $updated['_rev'],
                    is_array($doc) ? $doc : [],
                    is_array($settings) ? $settings : [],
                    'update'
                );
            }
        }
        return $updated ?? [];
    }

    /** 恢复整页设计的某条修订（站点隔离 + CAS；恢复产生新版本与新快照） */
    public static function restoreRevision(string $siteId, string $designId, string $revisionId): array
    {
        $cur = self::get($designId);
        if ($cur === null || (string) $cur['site_id'] !== $siteId) {
            throw new HttpError('设计不存在', 404);
        }
        $revision = ElementRevisions::find($siteId, 'page_design', $designId, $revisionId);
        if ($revision === null) {
            throw new HttpError('修订不存在', 404);
        }
        $updated = self::update($designId, [
            'blocks_json' => $revision['doc'],
            'settings_json' => $revision['settings'],
        ], (int) $cur['_rev']);
        Audit::log('page_design.restore_revision', $siteId, 'page_design', $designId, ['revision_id' => $revisionId]);
        return $updated;
    }

    public static function delete(string $id): void
    {
        Db::q('UPDATE page_designs SET deleted_at = ?, updated_at = ? WHERE id = ?', [Str::now(), Str::now(), $id]);
    }

    /* ---------------- 文档规范化 ---------------- */

    /**
     * 校验 + 清洗三层结构：sections → columns → blocks（委托统一文档模型 v2）。
     * 兼容旧数据与 entries._blocks；超上限抛 422。
     */
    public static function normalizeDoc(mixed $raw): array
    {
        return ElementDocument::normalizeDoc($raw);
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
     * 渲染整页设计：委托统一渲染器（ElementRenderer）。
     * 保留旧签名与 .pd-doc 包装；when/soul、自由画布、变体与 16 组件行为兼容。
     */
    public static function render(array $doc, ?string $siteId = null, array $ctx = []): string
    {
        $site = null;
        $sid = (string) ($siteId ?? '');
        if ($sid !== '') {
            try {
                $site = Db::one('SELECT * FROM sites WHERE id = ?', [$sid]) ?: null;
            } catch (Throwable) {
                $site = null;
            }
        }
        return ElementRenderer::render($doc, [
            'siteId' => $sid,
            'site' => $site,
            'ctx' => $ctx,
            'entry' => null,
            'loopItem' => null,
            'term' => null,
            'locale' => '',
            'tokens' => null,
        ], ['mode' => 'page']);
    }

    /**
     * when 条件门控：null/空 = 通过；
     * 字符串 "soul:xxx" = 取灵魂条件；
     * 数组 = 内联条件表达式（Conditions::matches）。
     */
    private static function whenPasses(mixed $when, array $ctx, ?string $siteId): bool
    {
        if ($when === null || $when === '' || $when === []) {
            return true;
        }
        $conds = null;
        if (is_string($when)) {
            // 灵魂引用：soul:fb-ad-target
            if (str_starts_with($when, 'soul:')) {
                $soulName = substr($when, 5);
                if ($siteId === null) {
                    return false; // 无站点上下文，无法解析灵魂
                }
                $soul = Db::one(
                    'SELECT conditions_json FROM variant_souls WHERE site_id = ? AND (id = ? OR name = ?) AND deleted_at IS NULL AND status = "active" LIMIT 1',
                    [$siteId, $soulName, $soulName]
                );
                if ($soul === null) {
                    return false; // 灵魂不存在或未激活
                }
                $decoded = json_decode((string) $soul['conditions_json'], true);
                $conds = is_array($decoded) ? $decoded : null;
            } else {
                // 当纯字符串 = 内联 JSON
                $decoded = json_decode($when, true);
                $conds = is_array($decoded) ? $decoded : null;
            }
        } elseif (is_array($when)) {
            $conds = $when;
        }
        if ($conds === null) {
            return true; // 无法解析 = 不门控
        }
        return \Conditions::matches($conds, $ctx);
    }

    /**
     * 渲染单 column 内的 blocks（复用 Blocks::renderDocument 逻辑）
     */
    private static function renderBlocks(array $blocks, ?string $siteId, string $colId, array $ctx = []): string
    {
        if ($blocks === []) {
            return '';
        }
        $renderCtx = [];
        $hasFree = false;
        $parsed = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null)) {
                continue;
            }
            // block 级 when 门控
            if (!self::whenPasses($block['when'] ?? null, $ctx, $siteId)) {
                continue;
            }
            $html = \Blocks::renderBlock($block, $renderCtx);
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
     * 从 settings.tokens 生成 :root{--t-*} CSS（委托 DesignTokens，兼容旧调用）。
     */
    public static function css(array $settings): string
    {
        $tokens = is_array($settings['tokens'] ?? null) ? $settings['tokens'] : [];
        if ($tokens === []) {
            return '';
        }
        return DesignTokens::css($tokens);
    }
}
