<?php
declare(strict_types=1);

/* ============================================================
 * 模板/页设计 JSON 导出导入（ElementPortability）
 *
 * 格式：anglersites.elementor/v1
 *   { format, version, exported_at, templates[], page_designs[] }
 * 导入先整体校验（格式/大小/数量/逐项规范化），任一错误整批不写；
 * 写入在单事务内完成；copy 生成新 ID/节点 ID 并重映射本批 template_ref 为
 * 新模板 ID，页设计 slug 冲突自动追加后缀；overwrite 按同 id 更新并校验 rev。
 * ============================================================ */

require_once __DIR__ . '/ElementDocument.php';
require_once __DIR__ . '/ElementTemplates.php';
require_once __DIR__ . '/PageDesign.php';

final class ElementPortability
{
    public const FORMAT = 'anglersites.elementor/v1';
    public const VERSION = 1;
    public const MAX_IMPORT_BYTES = 2097152; // 2MB
    public const MAX_TEMPLATES = 200;
    public const MAX_PAGE_DESIGNS = 100;

    /* ---------------- 导出 ---------------- */

    public static function export(string $siteId, array $options = []): array
    {
        $templateIds = is_array($options['template_ids'] ?? null) ? $options['template_ids'] : null;
        $pageIds = is_array($options['page_design_ids'] ?? null) ? $options['page_design_ids'] : null;
        $includeTemplates = array_key_exists('include_templates', $options)
            ? (bool) $options['include_templates']
            : ($templateIds !== null || $pageIds === null);
        $includePages = array_key_exists('include_page_designs', $options)
            ? (bool) $options['include_page_designs']
            : ($pageIds !== null);

        $templatesOut = [];
        $pagesOut = [];

        if ($siteId !== '') {
            if ($includeTemplates) {
                $rows = [];
                if ($templateIds !== null) {
                    foreach ($templateIds as $tid) {
                        $row = ElementTemplates::get($siteId, (string) $tid);
                        if ($row !== null) {
                            $rows[] = $row;
                        }
                    }
                } else {
                    $filters = [];
                    if (isset($options['kind']) && is_string($options['kind'])) {
                        $filters['kind'] = $options['kind'];
                    }
                    if (isset($options['type']) && is_string($options['type'])) {
                        $filters['type'] = $options['type'];
                    }
                    $rows = ElementTemplates::listOf($siteId, $filters);
                }
                foreach ($rows as $row) {
                    try {
                        $doc = ElementDocument::normalizeTemplateDoc(is_array($row['doc'] ?? null) ? $row['doc'] : []);
                    } catch (Throwable $e) {
                        continue;
                    }
                    $templatesOut[] = [
                        'id' => (string) $row['id'],
                        'rev' => (int) ($row['_rev'] ?? 1),
                        'kind' => (string) $row['kind'],
                        'type' => (string) $row['type'],
                        'name' => (string) $row['name'],
                        'doc' => $doc,
                        'settings' => is_array($row['settings'] ?? null) ? $row['settings'] : [],
                        'conditions' => is_array($row['conditions'] ?? null) ? $row['conditions'] : [],
                        'status' => (string) $row['status'],
                        'priority' => (int) ($row['priority'] ?? 100),
                    ];
                }
            }

            if ($includePages) {
                $rows = [];
                if ($pageIds !== null) {
                    $wanted = array_map('strval', $pageIds);
                    foreach (PageDesign::listOf($siteId) as $pd) {
                        if (in_array((string) $pd['id'], $wanted, true)) {
                            $rows[] = $pd;
                        }
                    }
                } else {
                    $rows = PageDesign::listOf($siteId);
                }
                foreach ($rows as $row) {
                    $docRaw = json_decode((string) ($row['blocks_json'] ?? '{}'), true);
                    try {
                        $doc = ElementDocument::normalizeDoc(is_array($docRaw) ? $docRaw : []);
                    } catch (Throwable $e) {
                        $doc = is_array($docRaw) ? $docRaw : ['version' => ElementDocument::VERSION, 'sections' => []];
                    }
                    $settings = json_decode((string) ($row['settings_json'] ?? '{}'), true);
                    $pagesOut[] = [
                        'id' => (string) $row['id'],
                        'rev' => (int) ($row['_rev'] ?? 1),
                        'name' => (string) ($row['name'] ?? ''),
                        'slug' => (string) ($row['slug'] ?? ''),
                        'doc' => $doc,
                        'settings' => is_array($settings) ? $settings : [],
                    ];
                }
            }
        }

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => gmdate('c'),
            'templates' => $templatesOut,
            'page_designs' => $pagesOut,
        ];
    }

    /* ---------------- 导入 ---------------- */

    public static function importJson(string $siteId, string $json, string $mode = 'copy'): array
    {
        $out = self::emptyResult();
        if ($siteId === '') {
            $out['errors'][] = ['target' => 'payload', 'index' => 0, 'path' => 'site', 'message' => '站点上下文缺失'];
            return $out;
        }
        if (strlen($json) > self::MAX_IMPORT_BYTES) {
            $out['errors'][] = ['target' => 'payload', 'index' => 0, 'path' => 'payload', 'message' => '导入内容超过 2MB 上限'];
            return $out;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            $out['errors'][] = ['target' => 'payload', 'index' => 0, 'path' => 'payload', 'message' => '导入内容不是合法 JSON 对象'];
            return $out;
        }
        return self::import($siteId, $payload, $mode);
    }

    public static function import(string $siteId, mixed $payload, string $mode = 'copy'): array
    {
        $out = self::emptyResult();
        $err = static function (string $target, int $index, string $path, string $message) use (&$out): void {
            $out['errors'][] = ['target' => $target, 'index' => $index, 'path' => $path, 'message' => $message];
        };

        if ($siteId === '') {
            $err('payload', 0, 'site', '站点上下文缺失');
            return $out;
        }
        if (!in_array($mode, ['copy', 'overwrite'], true)) {
            $err('payload', 0, 'mode', '不支持的导入模式：' . $mode);
            return $out;
        }
        if (!is_array($payload)) {
            $err('payload', 0, 'payload', '导入内容必须是 JSON 对象');
            return $out;
        }
        if ((string) ($payload['format'] ?? '') !== self::FORMAT) {
            $err('payload', 0, 'format', '非法导出格式（需要 ' . self::FORMAT . '）');
            return $out;
        }
        if (array_key_exists('version', $payload) && (int) $payload['version'] !== self::VERSION) {
            $err('payload', 0, 'version', '不支持的导出格式版本');
            return $out;
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded) && strlen($encoded) > self::MAX_IMPORT_BYTES) {
            $err('payload', 0, 'payload', '导入内容超过 2MB 上限');
            return $out;
        }

        $rawTemplates = $payload['templates'] ?? [];
        $rawPages = $payload['page_designs'] ?? [];
        if (!is_array($rawTemplates) || ($rawTemplates !== [] && !array_is_list($rawTemplates))) {
            $err('payload', 0, 'templates', 'templates 必须是数组');
            return $out;
        }
        if (!is_array($rawPages) || ($rawPages !== [] && !array_is_list($rawPages))) {
            $err('payload', 0, 'page_designs', 'page_designs 必须是数组');
            return $out;
        }
        if (count($rawTemplates) > self::MAX_TEMPLATES) {
            $err('payload', 0, 'templates', '模板数量超过上限 ' . self::MAX_TEMPLATES);
        }
        if (count($rawPages) > self::MAX_PAGE_DESIGNS) {
            $err('payload', 0, 'page_designs', '页设计数量超过上限 ' . self::MAX_PAGE_DESIGNS);
        }
        if ($out['errors'] !== []) {
            return $out;
        }

        /* ---------- 逐项预校验（不写库） ---------- */

        $validTemplates = [];
        $seenTemplateIds = [];
        foreach ($rawTemplates as $index => $item) {
            if (!is_array($item)) {
                $err('templates', (int) $index, 'item', '模板项必须是对象');
                continue;
            }
            $kind = is_string($item['kind'] ?? null) ? trim($item['kind']) : '';
            $type = is_string($item['type'] ?? null) ? trim($item['type']) : '';
            try {
                ElementTemplates::assertKindType($kind, $type);
            } catch (HttpError $e) {
                $err('templates', (int) $index, 'kind/type', $e->getMessage());
                continue;
            }
            $name = is_scalar($item['name'] ?? null) ? trim((string) $item['name']) : '';
            if ($name === '') {
                $err('templates', (int) $index, 'name', '模板名称不能为空');
                continue;
            }
            if (!is_array($item['doc'] ?? null)) {
                $err('templates', (int) $index, 'doc', '模板文档必须是对象');
                continue;
            }
            try {
                $doc = ElementDocument::normalizeTemplateDoc($item['doc']);
            } catch (Throwable $e) {
                $err('templates', (int) $index, 'doc', $e->getMessage());
                continue;
            }
            if (array_key_exists('settings', $item) && !is_array($item['settings'])) {
                $err('templates', (int) $index, 'settings', 'settings 必须是对象');
                continue;
            }
            if (array_key_exists('conditions', $item) && !is_array($item['conditions'])) {
                $err('templates', (int) $index, 'conditions', 'conditions 必须是对象');
                continue;
            }
            $settings = ElementTemplates::cleanSettings($item['settings'] ?? []);
            $conditions = ElementTemplates::cleanConditions($item['conditions'] ?? []);
            $priority = isset($item['priority']) && is_numeric($item['priority'])
                ? max(ElementTemplates::PRIORITY_MIN, min(ElementTemplates::PRIORITY_MAX, (int) $item['priority']))
                : 100;
            $sourceId = is_string($item['id'] ?? null) ? trim($item['id']) : '';
            $rev = isset($item['rev']) && is_numeric($item['rev']) ? (int) $item['rev'] : null;
            if ($sourceId !== '') {
                if (isset($seenTemplateIds[$sourceId])) {
                    $err('templates', (int) $index, 'id', '导入内容存在重复模板 ID：' . $sourceId);
                    continue;
                }
                $seenTemplateIds[$sourceId] = true;
            }
            $targetRev = null;
            if ($mode === 'overwrite') {
                if ($sourceId === '' || !preg_match('/^etpl_[A-Za-z0-9]{4,30}$/', $sourceId)) {
                    $err('templates', (int) $index, 'id', 'overwrite 需要合法的目标模板 ID');
                    continue;
                }
                $cur = ElementTemplates::get($siteId, $sourceId);
                if ($cur === null) {
                    $err('templates', (int) $index, 'id', '目标模板不存在：' . $sourceId);
                    continue;
                }
                if ((string) $cur['kind'] !== $kind || (string) $cur['type'] !== $type) {
                    $err('templates', (int) $index, 'kind/type', '目标模板 kind/type 不一致');
                    continue;
                }
                if ($rev !== null && (int) $cur['_rev'] !== $rev) {
                    $err('templates', (int) $index, 'rev', '版本冲突，请刷新后重试');
                    continue;
                }
                $targetRev = (int) $cur['_rev'];
            }
            $validTemplates[] = [
                'index' => (int) $index,
                'source_id' => $sourceId,
                'kind' => $kind,
                'type' => $type,
                'name' => $name,
                'doc' => $doc,
                'settings' => $settings,
                'conditions' => $conditions,
                'priority' => $priority,
                'rev' => $rev,
                'target_rev' => $targetRev,
            ];
        }

        $validPages = [];
        foreach ($rawPages as $index => $item) {
            if (!is_array($item)) {
                $err('page_designs', (int) $index, 'item', '页设计项必须是对象');
                continue;
            }
            $name = is_scalar($item['name'] ?? null) ? trim((string) $item['name']) : '';
            $slug = is_scalar($item['slug'] ?? null) ? trim((string) $item['slug']) : '';
            if ($name === '' && $slug === '') {
                $err('page_designs', (int) $index, 'name', '页设计 name/slug 至少填一个');
                continue;
            }
            if ($name === '') {
                $name = $slug;
            }
            if (!is_array($item['doc'] ?? null)) {
                $err('page_designs', (int) $index, 'doc', '页设计文档必须是对象');
                continue;
            }
            try {
                $doc = ElementDocument::normalizeDoc($item['doc']);
            } catch (Throwable $e) {
                $err('page_designs', (int) $index, 'doc', $e->getMessage());
                continue;
            }
            if (array_key_exists('settings', $item) && !is_array($item['settings'])) {
                $err('page_designs', (int) $index, 'settings', '页设计 settings 必须是对象');
                continue;
            }
            $settings = ElementTemplates::cleanSettings($item['settings'] ?? []);
            $sourceId = is_string($item['id'] ?? null) ? trim($item['id']) : '';
            $rev = isset($item['rev']) && is_numeric($item['rev']) ? (int) $item['rev'] : null;
            $targetRev = null;
            if ($mode === 'overwrite') {
                if ($sourceId === '') {
                    $err('page_designs', (int) $index, 'id', 'overwrite 需要目标页设计 ID');
                    continue;
                }
                $curPd = Db::one('SELECT * FROM page_designs WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$sourceId, $siteId]);
                if ($curPd === null) {
                    $err('page_designs', (int) $index, 'id', '目标页设计不存在：' . $sourceId);
                    continue;
                }
                if ($rev !== null && (int) $curPd['_rev'] !== $rev) {
                    $err('page_designs', (int) $index, 'rev', '版本冲突，请刷新后重试');
                    continue;
                }
                $targetRev = (int) $curPd['_rev'];
            }
            $validPages[] = [
                'index' => (int) $index,
                'source_id' => $sourceId,
                'name' => $name,
                'slug' => $slug,
                'doc' => $doc,
                'settings' => $settings,
                'target_rev' => $targetRev,
            ];
        }

        if ($out['errors'] !== []) {
            return $out;
        }

        /* ---------- ID 映射 + 文档重映射（节点 ID 重新生成） ---------- */

        $templateMap = [];
        if ($mode === 'copy') {
            foreach ($validTemplates as &$vt) {
                $vt['assigned_id'] = self::generateTemplateId();
                if ($vt['source_id'] !== '') {
                    $templateMap[$vt['source_id']] = $vt['assigned_id'];
                }
            }
            unset($vt);
        } else {
            foreach ($validTemplates as &$vt) {
                $vt['assigned_id'] = $vt['source_id'];
                $templateMap[$vt['source_id']] = $vt['source_id'];
            }
            unset($vt);
        }

        foreach ($validTemplates as &$vt) {
            $vt['mapped_doc'] = self::remapDocument($vt['doc'], $templateMap, $out['warnings'], 'templates[' . $vt['index'] . ']');
        }
        unset($vt);
        foreach ($validPages as &$vp) {
            $vp['mapped_doc'] = self::remapDocument($vp['doc'], $templateMap, $out['warnings'], 'page_designs[' . $vp['index'] . ']');
        }
        unset($vp);

        /* ---------- 事务写入 ---------- */

        $pdo = Db::pdo();
        $started = false;
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $started = true;
            }
            foreach ($validTemplates as $vt) {
                if ($mode === 'copy') {
                    ElementTemplates::create(
                        $siteId,
                        $vt['kind'],
                        $vt['type'],
                        $vt['name'],
                        $vt['mapped_doc'],
                        $vt['settings'],
                        $vt['conditions'],
                        'draft',
                        $vt['priority'],
                        $vt['assigned_id']
                    );
                } else {
                    ElementTemplates::update(
                        $siteId,
                        $vt['source_id'],
                        [
                            'name' => $vt['name'],
                            'doc' => $vt['mapped_doc'],
                            'settings' => $vt['settings'],
                            'conditions' => $vt['conditions'],
                            'priority' => $vt['priority'],
                        ],
                        (int) $vt['target_rev']
                    );
                }
                $out['created']['templates']++;
            }

            foreach ($validPages as $vp) {
                if ($mode === 'copy') {
                    $baseSlug = Str::slugOf($vp['slug'] !== '' ? $vp['slug'] : $vp['name']);
                    if ($baseSlug === '') {
                        $baseSlug = 'imported-page';
                    }
                    $slug = $baseSlug;
                    $n = 2;
                    while (Db::one('SELECT id FROM page_designs WHERE site_id = ? AND slug = ? AND deleted_at IS NULL', [$siteId, $slug]) !== null) {
                        $slug = $baseSlug . '-import-' . $n++;
                    }
                    $createdPd = PageDesign::create($siteId, $slug, $vp['name']);
                    PageDesign::update((string) $createdPd['id'], [
                        'blocks_json' => $vp['mapped_doc'],
                        'settings_json' => $vp['settings'],
                    ], (int) $createdPd['_rev']);
                } else {
                    PageDesign::update($vp['source_id'], [
                        'blocks_json' => $vp['mapped_doc'],
                        'settings_json' => $vp['settings'],
                    ], (int) $vp['target_rev']);
                }
                $out['created']['page_designs']++;
            }

            Audit::log('element.import', $siteId, 'site', $siteId, [
                'mode' => $mode,
                'templates' => $out['created']['templates'],
                'page_designs' => $out['created']['page_designs'],
            ]);
            if ($started) {
                $pdo->commit();
            }
            $out['ok'] = true;
            return $out;
        } catch (Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $out['errors'][] = ['target' => 'transaction', 'index' => 0, 'path' => '', 'message' => $e->getMessage()];
            $out['ok'] = false;
            $out['created'] = ['templates' => 0, 'page_designs' => 0];
            return $out;
        }
    }

    /* ---------------- 内部工具 ---------------- */

    private static function emptyResult(): array
    {
        return [
            'ok' => false,
            'created' => ['templates' => 0, 'page_designs' => 0],
            'warnings' => [],
            'errors' => [],
        ];
    }

    private static function generateTemplateId(): string
    {
        do {
            $id = 'etpl_' . bin2hex(random_bytes(6));
        } while (Db::one('SELECT id FROM element_templates WHERE id = ?', [$id]) !== null);
        return $id;
    }

    /**
     * 重新生成文档所有节点 ID，并按本批模板映射重写 template_ref；
     * 未在本批映射中的 template_ref 保留原 ID 并记录告警。
     */
    private static function remapDocument(array $doc, array $templateMap, array &$warnings, string $label): array
    {
        $norm = ElementDocument::normalizeDoc($doc);
        $walk = static function (array $blocks) use (&$walk, $templateMap, &$warnings, $label): array {
            $out = [];
            foreach ($blocks as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $type = (string) ($node['type'] ?? '');
                if ($type === 'container') {
                    $node['id'] = ElementDocument::newId('el');
                    $node['blocks'] = $walk(is_array($node['blocks'] ?? null) ? $node['blocks'] : []);
                } elseif ($type === 'loop') {
                    $node['id'] = ElementDocument::newId('el');
                    $node['blocks'] = $walk(is_array($node['blocks'] ?? null) ? $node['blocks'] : []);
                    $node['empty_blocks'] = $walk(is_array($node['empty_blocks'] ?? null) ? $node['empty_blocks'] : []);
                } elseif ($type === 'template_ref') {
                    $node['id'] = ElementDocument::newId('el');
                    $old = (string) ($node['template_id'] ?? '');
                    if ($old !== '') {
                        if (isset($templateMap[$old])) {
                            $node['template_id'] = $templateMap[$old];
                        } else {
                            $warnings[] = $label . ': template_ref 未随本批导入，保留原 ID ' . $old;
                        }
                    }
                } else {
                    $node['id'] = ElementDocument::newId('blk');
                }
                $out[] = $node;
            }
            return $out;
        };

        foreach ($norm['sections'] as &$sec) {
            $sec['id'] = ElementDocument::newId('sec');
            if (is_array($sec['columns'] ?? null)) {
                foreach ($sec['columns'] as &$col) {
                    $col['id'] = ElementDocument::newId('col');
                    $col['blocks'] = $walk(is_array($col['blocks'] ?? null) ? $col['blocks'] : []);
                }
                unset($col);
            }
        }
        unset($sec);
        return $norm;
    }
}
