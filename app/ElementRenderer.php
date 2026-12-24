<?php
declare(strict_types=1);

/* ============================================================
 * 统一渲染器（ElementRenderer）
 *
 * 渲染 ElementDocument 文档（section / column / container / template_ref /
 * loop / 16 组件），复用 Blocks::renderBlock、Conditions、Variants。
 * 输出受控 CSS（仅令牌/样式白名单值）；模板引用带请求内缓存与环/深度保护。
 * ============================================================ */

require_once __DIR__ . '/ElementDocument.php';
require_once __DIR__ . '/DesignTokens.php';
require_once __DIR__ . '/ElementTemplates.php';
require_once __DIR__ . '/ElementBindings.php';

final class ElementRenderer
{
    private string $siteId;
    private ?array $site;
    private array $conditionCtx;
    private array $diagnostics = [];
    private array $responsiveCss = ['tablet' => [], 'mobile' => []];
    private array $templateStack = [];
    private array $templateCache = [];
    private int $loopDepth = 0;
    private array $tokens = [];
    private array $opts;
    private string $mode;
    private bool $editor;
    private ?array $entry;
    private ?array $loopItem;
    private ?array $term;
    private string $locale;
    private ?string $entryId;

    public static function render(array $doc, array $ctx = [], array $opts = []): string
    {
        return self::renderResult($doc, $ctx, $opts)['html'];
    }

    /**
     * @return array{html:string,diagnostics:array<int,array{code:string,node_id?:string,message:string}>}
     */
    public static function renderResult(array $doc, array $ctx = [], array $opts = []): array
    {
        $renderer = new self($ctx, $opts);
        $html = $renderer->renderDocument($doc);
        return ['html' => $html, 'diagnostics' => $renderer->diagnostics];
    }

    private function __construct(array $ctx, array $opts)
    {
        $this->site = is_array($ctx['site'] ?? null) ? $ctx['site'] : null;
        $this->siteId = (string) ($ctx['siteId'] ?? ($this->site['id'] ?? ''));
        $this->conditionCtx = is_array($ctx['ctx'] ?? null)
            ? $ctx['ctx']
            : (is_array($ctx['condition_ctx'] ?? null) ? $ctx['condition_ctx'] : []);
        $this->entry = is_array($ctx['entry'] ?? null) ? $ctx['entry'] : null;
        $this->loopItem = is_array($ctx['loopItem'] ?? null) ? $ctx['loopItem'] : null;
        $this->term = is_array($ctx['term'] ?? null) ? $ctx['term'] : null;
        $this->locale = (string) ($ctx['locale'] ?? '');
        $this->entryId = isset($this->entry['id']) ? (string) $this->entry['id'] : null;
        $this->opts = $opts;
        $this->editor = !empty($opts['editor']);
        $mode = (string) ($opts['mode'] ?? 'page');
        $this->mode = in_array($mode, ['page', 'entry', 'template', 'theme'], true) ? $mode : 'page';
        $this->tokens = $this->resolveTokens($ctx);
    }

    private function resolveTokens(array $ctx): array
    {
        try {
            if ($this->siteId === '') {
                return DesignTokens::sanitize(is_array($ctx['tokens'] ?? null) ? $ctx['tokens'] : []);
            }
            $themeTokens = is_array($ctx['tokens'] ?? null) ? $ctx['tokens'] : null;
            $docSettings = is_array($ctx['docSettings'] ?? null)
                ? $ctx['docSettings']
                : (is_array($ctx['settings'] ?? null) ? $ctx['settings'] : []);
            return DesignTokens::resolve($this->siteId, $docSettings, $themeTokens);
        } catch (Throwable) {
            return DesignTokens::defaults();
        }
    }

    private function renderDocument(array $doc): string
    {
        try {
            $normalized = ElementDocument::normalizeDoc($doc, $this->mode === 'entry');
        } catch (Throwable $e) {
            $this->addDiagnostic('document_invalid', null, '文档规范化失败：' . $e->getMessage());
            return '';
        }
        $sections = $normalized['sections'] ?? [];

        if ($this->mode === 'entry') {
            $blocks = [];
            if ($sections !== []) {
                $cols = is_array($sections[0]['columns'] ?? null) ? $sections[0]['columns'] : [];
                if ($cols !== []) {
                    $blocks = is_array($cols[0]['blocks'] ?? null) ? $cols[0]['blocks'] : [];
                }
            }
            $body = $this->renderBlockList($blocks);
        } else {
            if ($sections === []) {
                return '';
            }
            $parts = [];
            foreach ($sections as $sec) {
                if (!is_array($sec)) {
                    continue;
                }
                $html = $this->renderSection($sec);
                if ($html !== '') {
                    $parts[] = $html;
                }
            }
            if ($parts === []) {
                return '';
            }
            $body = implode("\n", $parts);
            if ($this->mode === 'page') {
                $body = '<div class="pd-doc">' . $body . '</div>';
            }
        }

        $css = $this->buildCss();
        return $css !== '' ? '<style>' . $css . '</style>' . $body : $body;
    }

    private function renderSection(array $sec): string
    {
        if (!$this->whenPasses($sec['when'] ?? null)) {
            return '';
        }
        $cols = is_array($sec['columns'] ?? null) ? $sec['columns'] : [];
        $secId = (string) ($sec['id'] ?? '');
        $settings = is_array($sec['settings'] ?? null) ? $sec['settings'] : [];

        $totalWidth = 0;
        $validCols = [];
        foreach ($cols as $col) {
            if (!is_array($col)) {
                continue;
            }
            if (!$this->whenPasses($col['when'] ?? null)) {
                continue;
            }
            $w = max(1, min(ElementDocument::MAX_COLS, (int) ($col['width'] ?? 1)));
            $totalWidth += $w;
            $validCols[] = $col;
        }
        if ($totalWidth === 0) {
            return '';
        }

        $secStyle = '';
        if (isset($settings['bg'])) {
            $secStyle .= 'background:' . $settings['bg'] . ';';
        }
        if (isset($settings['padding'])) {
            $secStyle .= 'padding:' . $settings['padding'] . ';';
        }
        $customSec = Blocks::styleToCss(is_array($sec['style'] ?? null) ? $sec['style'] : []);
        if ($customSec !== '') {
            $secStyle .= $customSec . ';';
        }
        $secStyleAttr = $secStyle !== '' ? ' style="' . htmlspecialchars($secStyle, ENT_QUOTES) . '"' : '';
        $this->collectResponsive($sec, '[data-el-id="' . $this->selectorId($secId) . '"]');

        $colParts = [];
        foreach ($validCols as $col) {
            $w = max(1, min(ElementDocument::MAX_COLS, (int) ($col['width'] ?? 1)));
            $pct = (int) round(($w / $totalWidth) * 100);
            $colStyle = 'width:' . $pct . '%;';
            if (isset($settings['gap'])) {
                $colStyle .= 'padding:0 ' . ((int) $settings['gap']) . 'px;';
            }
            $colCustom = Blocks::styleToCss(is_array($col['style'] ?? null) ? $col['style'] : []);
            if ($colCustom !== '') {
                $colStyle .= $colCustom . ';';
            }

            $colId = (string) ($col['id'] ?? '');
            $colBlocks = is_array($col['blocks'] ?? null) ? $col['blocks'] : [];
            $colHtml = $this->renderBlockList($colBlocks);
            if (!$this->editor && trim($colHtml) === '') {
                continue;
            }
            $this->collectResponsive($col, '[data-el-id="' . $this->selectorId($colId) . '"]');
            $colParts[] = '<div class="pd-col pd-col--' . $w . '" data-el-id="' . htmlspecialchars($colId, ENT_QUOTES) . '" data-node-type="column" style="' . htmlspecialchars($colStyle, ENT_QUOTES) . '">' . $colHtml . '</div>';
        }
        if ($colParts === []) {
            return '';
        }

        $maxW = isset($settings['max_width'])
            ? 'max-width:' . (int) $settings['max_width'] . 'px;margin:0 auto;'
            : 'max-width:1200px;margin:0 auto;';
        $innerStyle = $totalWidth > 1 ? 'display:flex;flex-wrap:wrap;' . $maxW : $maxW;

        return '<section class="pd-section" data-el-id="' . htmlspecialchars($secId, ENT_QUOTES) . '" data-node-type="section"' . $secStyleAttr
            . '><div class="pd-section-inner" style="' . htmlspecialchars($innerStyle, ENT_QUOTES) . '">'
            . implode("\n", $colParts) . '</div></section>';
    }

    /**
     * 渲染一个块列表并包一层 .blk-doc（列/条目根容器复用旧输出格式）。
     */
    private function renderBlockList(array $blocks): string
    {
        $result = $this->renderBlockItems($blocks);
        $items = $result['items'];
        if ($items === []) {
            return '';
        }
        if (!$result['hasFree']) {
            return '<div class="blk-doc">' . implode("\n", $items) . '</div>';
        }
        $height = Blocks::freeDocHeight($result['heightItems']);
        $docStyle = 'position:relative;min-height:' . (int) $height . 'px';
        return '<div class="blk-doc blk-doc--free" style="' . htmlspecialchars($docStyle, ENT_QUOTES) . '">'
            . implode("\n", $items) . '</div>';
    }

    /**
     * 渲染块序列（不包 .blk-doc），供列、容器与条目根共享。
     * @return array{items:array<int,string>,hasFree:bool,heightItems:array<int,array>}
     */
    private function renderBlockItems(array $blocks): array
    {
        $items = [];
        $hasFree = false;
        $heightItems = [];

        foreach ($blocks as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (!$this->whenPasses($node['when'] ?? null)) {
                continue;
            }
            $type = (string) ($node['type'] ?? '');
            if ($type === '') {
                continue;
            }

            if (Blocks::def($type) !== null) {
                $block = Blocks::applyVariant(
                    $node,
                    $this->siteId !== '' ? $this->siteId : null,
                    $this->entryId,
                    $this->conditionCtx
                );
                $block = $this->applyBindings($block);
                $html = Blocks::renderBlock($block, $this->conditionCtx);
                if (trim($html) === '') {
                    continue;
                }
                $layout = is_array($block['layout'] ?? null) ? $block['layout'] : [];
                $layoutMode = (string) ($layout['mode'] ?? 'flow');
                $style = Blocks::styleToCss(is_array($block['style'] ?? null) ? $block['style'] : []);
                if ($layoutMode === 'free') {
                    $hasFree = true;
                    $style = $style !== '' ? $style . ';' . Blocks::freeCss($layout) : Blocks::freeCss($layout);
                }
                $ref = (string) ($block['id'] ?? '');
                $editorAttrs = $this->editor
                    ? ' data-el-id="' . htmlspecialchars($ref, ENT_QUOTES) . '" data-node-type="widget"'
                    : '';
                $attr = $style !== '' ? ' style="' . htmlspecialchars($style, ENT_QUOTES) . '"' : '';
                $this->collectResponsive($block, '[data-blkref="' . $this->selectorId($ref) . '"]');
                $items[] = '<div class="blk-wrap" data-blkref="' . htmlspecialchars($ref, ENT_QUOTES) . '"'
                    . $editorAttrs . $attr . '>' . $html . '</div>';
                if ($layout !== []) {
                    $heightItems[] = ['layout' => $layout];
                }
                continue;
            }

            switch ($type) {
                case 'container':
                    $html = $this->renderContainer($node);
                    if ($html !== '') {
                        $items[] = $html;
                    }
                    break;
                case 'template_ref':
                    $html = $this->renderTemplateRef($node);
                    if ($html !== '') {
                        $items[] = $html;
                        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : [];
                        if (($layout['mode'] ?? '') === 'free') {
                            $hasFree = true;
                            $heightItems[] = ['layout' => $layout];
                        }
                    }
                    break;
                case 'loop':
                    $html = $this->renderLoop($node);
                    if ($html !== '') {
                        $items[] = $html;
                    }
                    break;
                default:
                    break;
            }
        }

        return ['items' => $items, 'hasFree' => $hasFree, 'heightItems' => $heightItems];
    }

    private function renderContainer(array $node): string
    {
        $id = (string) ($node['id'] ?? '');
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $children = is_array($node['blocks'] ?? null) ? $node['blocks'] : [];
        $childResult = $this->renderBlockItems($children);
        $childHtml = implode("\n", $childResult['items']);
        if (!$this->editor && trim($childHtml) === '') {
            return '';
        }

        $direction = in_array($settings['direction'] ?? 'column', ['column', 'row'], true) ? (string) $settings['direction'] : 'column';
        $align = in_array($settings['align'] ?? 'stretch', ['stretch', 'flex-start', 'center', 'flex-end'], true) ? (string) $settings['align'] : 'stretch';
        $justify = in_array($settings['justify'] ?? 'flex-start', ['flex-start', 'center', 'flex-end', 'space-between'], true) ? (string) $settings['justify'] : 'flex-start';
        $gap = max(0, min(100, (int) ($settings['gap'] ?? 0)));
        $wrap = !empty($settings['wrap']) ? 'wrap' : 'nowrap';
        $css = 'display:flex;flex-direction:' . $direction . ';gap:' . $gap . 'px;align-items:' . $align . ';justify-content:' . $justify . ';flex-wrap:' . $wrap;
        if (isset($settings['max_width']) && is_numeric($settings['max_width'])) {
            $css .= ';max-width:' . max(320, min(1400, (int) $settings['max_width'])) . 'px';
        }
        $custom = Blocks::styleToCss(is_array($node['style'] ?? null) ? $node['style'] : []);
        if ($custom !== '') {
            $css .= ';' . $custom;
        }
        if ($childResult['hasFree']) {
            $css .= ';position:relative';
            $height = Blocks::freeDocHeight($childResult['heightItems']);
            if ($height > 0) {
                $css .= ';min-height:' . (int) $height . 'px';
            }
        }
        $this->collectResponsive($node, '[data-el-id="' . $this->selectorId($id) . '"]');
        return '<div class="el-container" data-el-id="' . htmlspecialchars($id, ENT_QUOTES) . '" data-node-type="container" style="' . htmlspecialchars($css, ENT_QUOTES) . '">' . $childHtml . '</div>';
    }

    private function renderTemplateRef(array $node): string
    {
        $id = (string) ($node['id'] ?? '');
        $templateId = (string) ($node['template_id'] ?? '');
        if ($templateId === '') {
            $this->addDiagnostic('template_missing', $id, '模板引用缺少 template_id');
            return $this->editor ? $this->templatePlaceholder($id, '模板不可用') : '';
        }
        $tpl = $this->loadTemplate($templateId);
        if ($tpl === null) {
            $this->addDiagnostic('template_missing', $id, '模板不存在或不在当前站点：' . $templateId);
            return $this->editor ? $this->templatePlaceholder($id, '模板不存在') : '';
        }
        $isPublished = (string) ($tpl['status'] ?? 'draft') === 'published';
        if (!$isPublished) {
            $this->addDiagnostic('template_unpublished', $id, '模板尚未发布：' . $templateId);
            if (!$this->editor) {
                return '';
            }
        }
        if (in_array($templateId, $this->templateStack, true)) {
            $this->addDiagnostic('template_cycle', $id, '模板循环引用：' . $templateId);
            return $this->editor ? $this->templatePlaceholder($id, '模板循环引用') : '';
        }
        if (count($this->templateStack) >= ElementDocument::MAX_TEMPLATE_DEPTH) {
            $this->addDiagnostic('template_depth', $id, '模板引用嵌套超过 ' . ElementDocument::MAX_TEMPLATE_DEPTH . ' 层');
            return $this->editor ? $this->templatePlaceholder($id, '模板嵌套过深') : '';
        }

        $this->templateStack[] = $templateId;
        $inner = '';
        try {
            $docRaw = is_array($tpl['doc'] ?? null) ? $tpl['doc'] : [];
            try {
                $doc = ElementDocument::normalizeTemplateDoc($docRaw);
            } catch (Throwable $e) {
                $this->addDiagnostic('template_invalid', $id, '模板文档不合法：' . $e->getMessage());
                $doc = null;
            }
            if ($doc !== null) {
                $parts = [];
                foreach ($doc['sections'] as $sec) {
                    if (!is_array($sec)) {
                        continue;
                    }
                    $html = $this->renderSection($sec);
                    if ($html !== '') {
                        $parts[] = $html;
                    }
                }
                $inner = implode("\n", $parts);
            }
        } finally {
            array_pop($this->templateStack);
        }

        if (!$this->editor && trim($inner) === '' && !$isPublished) {
            return '';
        }
        if (!$this->editor && trim($inner) === '') {
            return '';
        }

        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : [];
        $style = Blocks::styleToCss(is_array($node['style'] ?? null) ? $node['style'] : []);
        if (($layout['mode'] ?? '') === 'free') {
            $style = $style !== '' ? $style . ';' . Blocks::freeCss($layout) : Blocks::freeCss($layout);
        }
        $attr = $style !== '' ? ' style="' . htmlspecialchars($style, ENT_QUOTES) . '"' : '';
        $this->collectResponsive($node, '[data-el-id="' . $this->selectorId($id) . '"]');
        $classes = 'el-template-ref' . (!$isPublished ? ' el-template-draft' : '');
        return '<div class="' . $classes . '" data-el-id="' . htmlspecialchars($id, ENT_QUOTES) . '" data-node-type="template_ref"' . $attr . '>' . $inner . '</div>';
    }

    private function templatePlaceholder(string $id, string $text): string
    {
        return '<div class="el-template-ref el-template-missing" data-el-id="' . htmlspecialchars($id, ENT_QUOTES) . '" data-node-type="template_ref">'
            . htmlspecialchars($text, ENT_QUOTES) . '</div>';
    }

    /**
     * loop 循环容器：按集合查询当前站点已发布条目（locale 匹配当前语言或 NULL 默认），
     * 逐项设置 loopItem 上下文渲染子节点；无结果渲染 empty_blocks；禁止嵌套 loop。
     */
    private function renderLoop(array $node): string
    {
        if ($this->loopDepth > 0) {
            return '';
        }
        $id = (string) ($node['id'] ?? '');
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $collectionSlug = trim((string) (is_scalar($settings['collection'] ?? null) ? $settings['collection'] : ''));
        $limit = max(1, min(ElementDocument::MAX_LOOP_LIMIT, (int) ($settings['limit'] ?? 10)));
        $offset = max(0, min(ElementDocument::MAX_LOOP_OFFSET, (int) ($settings['offset'] ?? 0)));
        $order = (string) ($settings['order'] ?? 'recent');

        $entries = [];
        if ($collectionSlug !== '' && $this->siteId !== '') {
            try {
                $collection = Db::one(
                    'SELECT * FROM collections WHERE site_id = ? AND slug = ?',
                    [$this->siteId, $collectionSlug]
                );
                if ($collection !== null) {
                    $sql = 'SELECT * FROM entries WHERE site_id = ? AND collection_id = ? AND status = \'published\' AND deleted_at IS NULL';
                    $params = [$this->siteId, (string) $collection['id']];
                    $locale = trim($this->locale);
                    if ($locale !== '') {
                        $sql .= ' AND (locale IS NULL OR locale = ?)';
                        $params[] = $locale;
                    } else {
                        $sql .= ' AND locale IS NULL';
                    }
                    $sql .= $order === 'oldest'
                        ? ' ORDER BY COALESCE(published_at, created_at) ASC, id ASC'
                        : ' ORDER BY COALESCE(published_at, created_at) DESC, id ASC';
                    $sql .= ' LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;
                    foreach (Db::all($sql, $params) as $row) {
                        $entries[] = self::decorateEntry($row);
                    }
                }
            } catch (Throwable $e) {
                $entries = [];
            }
        }

        $inner = '';
        $childBlocks = is_array($node['blocks'] ?? null) ? $node['blocks'] : [];
        $emptyBlocks = is_array($node['empty_blocks'] ?? null) ? $node['empty_blocks'] : [];
        $this->loopDepth++;
        try {
            if ($entries !== []) {
                $itemHtml = [];
                foreach ($entries as $entry) {
                    $savedLoopItem = $this->loopItem;
                    $this->loopItem = $entry;
                    try {
                        $result = $this->renderBlockItems($childBlocks);
                    } finally {
                        $this->loopItem = $savedLoopItem;
                    }
                    if ($result['items'] !== []) {
                        $itemHtml[] = '<div class="el-loop-item" data-node-type="loop_item">' . implode("\n", $result['items']) . '</div>';
                    }
                }
                $inner = implode("\n", $itemHtml);
            } else {
                $result = $this->renderBlockItems($emptyBlocks);
                $inner = implode("\n", $result['items']);
            }
        } finally {
            $this->loopDepth--;
        }

        if (!$this->editor && trim($inner) === '') {
            return '';
        }
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : [];
        $style = Blocks::styleToCss(is_array($node['style'] ?? null) ? $node['style'] : []);
        if (($layout['mode'] ?? '') === 'free') {
            $style = $style !== '' ? $style . ';' . Blocks::freeCss($layout) : Blocks::freeCss($layout);
        }
        $attr = $style !== '' ? ' style="' . htmlspecialchars($style, ENT_QUOTES) . '"' : '';
        $this->collectResponsive($node, '[data-el-id="' . $this->selectorId($id) . '"]');
        $classes = 'el-loop' . ($entries === [] ? ' el-loop--empty' : '');
        return '<div class="' . $classes . '" data-el-id="' . htmlspecialchars($id, ENT_QUOTES) . '" data-node-type="loop"' . $attr . '>' . $inner . '</div>';
    }

    private static function decorateEntry(array $row): array
    {
        if (class_exists('Entries')) {
            try {
                return Entries::decorate($row);
            } catch (Throwable) {
            }
        }
        $data = json_decode((string) ($row['data_json'] ?? '{}'), true);
        $row['data'] = is_array($data) ? $data : [];
        return $row;
    }

    /** 动态绑定解析入口：when → applyVariant → applyBindings → renderBlock */
    private function applyBindings(array $block): array
    {
        return ElementBindings::apply($block, $this->bindingContext());
    }

    /** 绑定解析上下文（与文档渲染同一站点/条目/循环项/令牌） */
    private function bindingContext(): array
    {
        return [
            'site' => $this->site,
            'siteId' => $this->siteId,
            'ctx' => $this->conditionCtx,
            'entry' => $this->entry,
            'loopItem' => $this->loopItem,
            'term' => $this->term,
            'tokens' => $this->tokens,
            'locale' => $this->locale,
        ];
    }

    private function loadTemplate(string $templateId): ?array
    {
        if (array_key_exists($templateId, $this->templateCache)) {
            return $this->templateCache[$templateId];
        }
        if ($this->siteId === '') {
            return $this->templateCache[$templateId] = null;
        }
        try {
            $row = ElementTemplates::get($this->siteId, $templateId);
        } catch (Throwable) {
            $row = null;
        }
        return $this->templateCache[$templateId] = $row;
    }

    private function whenPasses(mixed $when): bool
    {
        if ($when === null || $when === '' || $when === []) {
            return true;
        }
        $conds = null;
        if (is_string($when)) {
            if (str_starts_with($when, 'soul:')) {
                $soulName = substr($when, 5);
                if ($this->siteId === '') {
                    return false;
                }
                try {
                    $soul = Db::one(
                        'SELECT conditions_json FROM audience_groups WHERE site_id = ? AND (id = ? OR name = ?) AND deleted_at IS NULL AND status = "active" LIMIT 1',
                        [$this->siteId, $soulName, $soulName]
                    );
                } catch (Throwable) {
                    $soul = null;
                }
                if ($soul === null) {
                    return false;
                }
                $decoded = json_decode((string) $soul['conditions_json'], true);
                $conds = is_array($decoded) ? $decoded : null;
            } else {
                $decoded = json_decode($when, true);
                $conds = is_array($decoded) ? $decoded : null;
            }
        } elseif (is_array($when)) {
            $conds = $when;
        }
        if ($conds === null) {
            return true;
        }
        try {
            return Conditions::matches($conds, $this->conditionCtx);
        } catch (Throwable) {
            return false;
        }
    }

    private function collectResponsive(array $node, string $selector): void
    {
        $responsive = is_array($node['responsive'] ?? null) ? $node['responsive'] : [];
        if ($responsive === []) {
            return;
        }
        foreach (['tablet', 'mobile'] as $device) {
            $style = is_array($responsive[$device] ?? null) ? $responsive[$device] : [];
            if ($style === []) {
                continue;
            }
            $decls = Blocks::styleToCss($style);
            if ($decls === '') {
                continue;
            }
            $important = [];
            foreach (explode(';', $decls) as $decl) {
                $decl = trim($decl);
                if ($decl !== '') {
                    $important[] = $decl . ' !important';
                }
            }
            if ($important !== []) {
                $this->responsiveCss[$device][] = $selector . '{' . implode(';', $important) . '}';
            }
        }
    }

    private function buildCss(): string
    {
        $parts = [];
        if ($this->editor || !empty($this->opts['include_tokens_css'])) {
            $tokensCss = DesignTokens::css($this->tokens);
            if ($tokensCss !== '') {
                // 编辑器画布：token CSS 限定到画布表面，避免未限定的 :root 与
                // 视图层注入的 scoped 主题 CSS（el-canvas-theme-css）互相覆盖、导致版面错乱。
                $parts[] = $this->editor && class_exists('CssScope')
                    ? CssScope::scope($tokensCss, '.el-canvas-surface')
                    : $tokensCss;
            }
        }
        foreach (['tablet' => 1024, 'mobile' => 640] as $device => $maxWidth) {
            $rules = $this->responsiveCss[$device] ?? [];
            if ($rules === []) {
                continue;
            }
            $selPrefix = $this->editor && class_exists('CssScope') ? '.el-canvas-surface ' : '';
            $scoped = array_map(static fn(string $rule): string => $selPrefix . $rule, $rules);
            $parts[] = '@media (max-width:' . $maxWidth . 'px){' . implode('', $scoped) . '}';
        }
        return implode("\n", $parts);
    }

    private function selectorId(string $id): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_\-]/', '', $id);
    }

    private function addDiagnostic(string $code, ?string $nodeId, string $message): void
    {
        $item = ['code' => $code, 'message' => $message];
        if ($nodeId !== null && $nodeId !== '') {
            $item['node_id'] = $nodeId;
        }
        $this->diagnostics[] = $item;
    }
}
