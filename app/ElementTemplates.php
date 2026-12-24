<?php
declare(strict_types=1);

/* ============================================================
 * 模板库 / 主题模板服务（ElementTemplates）
 *
 * 统一承载：
 *   - kind=library：可复用模板（page/section/container/widget）
 *   - kind=theme：主题模板（header/footer/single/archive/page/404）
 * 站点隔离 + CAS _rev + 软删 + 复制 + 修订快照/恢复 + 条件清洗。
 * ============================================================ */

require_once __DIR__ . '/ElementDocument.php';
require_once __DIR__ . '/DesignTokens.php';
require_once __DIR__ . '/ElementRevisions.php';

final class ElementTemplates
{
    public const KINDS = ['library', 'theme'];
    public const TYPES = [
        'library' => ['page', 'section', 'container', 'widget'],
        'theme' => ['header', 'footer', 'single', 'archive', 'page', '404'],
    ];
    public const STATUSES = ['draft', 'published'];
    public const PRIORITY_MIN = 0;
    public const PRIORITY_MAX = 999;

    public const CONDITION_TARGETS = ['front', 'page', 'post', 'archive', '404'];

    /* ---------------- 查询 ---------------- */

    public static function listOf(string $siteId, array $filters = []): array
    {
        if ($siteId === '') {
            return [];
        }
        $sql = 'SELECT * FROM element_templates WHERE site_id = ? AND deleted_at IS NULL';
        $params = [$siteId];

        $kind = isset($filters['kind']) && is_string($filters['kind']) ? trim($filters['kind']) : '';
        if ($kind !== '' && in_array($kind, self::KINDS, true)) {
            $sql .= ' AND kind = ?';
            $params[] = $kind;
        }
        $type = isset($filters['type']) && is_string($filters['type']) ? trim($filters['type']) : '';
        if ($type !== '') {
            $sql .= ' AND type = ?';
            $params[] = $type;
        }
        $status = isset($filters['status']) && is_string($filters['status']) ? trim($filters['status']) : '';
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $q = isset($filters['q']) && is_string($filters['q']) ? trim($filters['q']) : '';
        if ($q !== '') {
            $sql .= ' AND INSTR(LOWER(name), LOWER(?)) > 0';
            $params[] = mb_substr($q, 0, 100);
        }
        $sql .= ' ORDER BY updated_at DESC, id ASC';
        $rows = Db::all($sql, $params);
        return array_map([self::class, 'decorate'], $rows);
    }

    public static function get(string $siteId, string $id): ?array
    {
        if ($siteId === '' || $id === '') {
            return null;
        }
        $row = Db::one(
            'SELECT * FROM element_templates WHERE id = ? AND site_id = ? AND deleted_at IS NULL',
            [$id, $siteId]
        );
        return $row !== null ? self::decorate($row) : null;
    }

    /* ---------------- 写入 ---------------- */

    public static function create(
        string $siteId,
        string $kind,
        string $type,
        string $name,
        mixed $doc,
        array $settings = [],
        array $conditions = [],
        string $status = 'draft',
        int $priority = 100,
        ?string $id = null
    ): array {
        if ($siteId === '') {
            throw new HttpError('站点不能为空', 422);
        }
        self::assertKindType($kind, $type);
        if (!in_array($status, self::STATUSES, true)) {
            throw new HttpError('非法模板状态：' . $status, 422);
        }
        $normalizedDoc = ElementDocument::normalizeTemplateDoc($doc);
        $cleanSettings = self::cleanSettings($settings);
        $cleanConditions = self::cleanConditions($conditions);
        $cleanName = self::cleanName($name);
        $priority = max(self::PRIORITY_MIN, min(self::PRIORITY_MAX, $priority));

        if ($id !== null) {
            $id = trim($id);
            if (!preg_match('/^etpl_[A-Za-z0-9]{4,30}$/', $id)) {
                throw new HttpError('非法模板 ID', 422);
            }
            if (Db::one('SELECT id FROM element_templates WHERE id = ?', [$id]) !== null) {
                throw new HttpError('模板 ID 已存在', 409, 'TEMPLATE_EXISTS');
            }
        } else {
            $id = 'etpl_' . bin2hex(random_bytes(6));
        }
        $now = Str::now();
        Db::insert('element_templates', [
            'id' => $id,
            'site_id' => $siteId,
            'kind' => $kind,
            'type' => $type,
            'name' => $cleanName,
            'doc_json' => json_encode($normalizedDoc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'settings_json' => json_encode($cleanSettings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'conditions_json' => json_encode($cleanConditions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => $status,
            'priority' => $priority,
            '_rev' => 1,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        $row = self::get($siteId, $id);
        if ($row === null) {
            throw new HttpError('模板创建失败', 500);
        }
        ElementRevisions::record($siteId, 'template', $id, 1, $row['doc'], $row['settings'], 'create');
        Audit::log('element_template.create', $siteId, 'element_template', $id, ['kind' => $kind, 'type' => $type]);
        return $row;
    }

    public static function update(string $siteId, string $id, array $patch, int $rev): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('模板不存在', 404);
        }
        if ((int) $cur['_rev'] !== $rev) {
            throw new HttpError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT');
        }
        $sets = [];
        if (array_key_exists('name', $patch)) {
            $sets['name'] = self::cleanName($patch['name']);
        }
        $docInput = null;
        if (array_key_exists('doc', $patch)) {
            $docInput = $patch['doc'];
        } elseif (array_key_exists('doc_json', $patch)) {
            $raw = $patch['doc_json'];
            $docInput = is_string($raw) ? json_decode($raw, true) : $raw;
        }
        if ($docInput !== null) {
            $doc = ElementDocument::normalizeTemplateDoc($docInput);
            $sets['doc_json'] = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('settings', $patch) || array_key_exists('settings_json', $patch)) {
            $raw = array_key_exists('settings', $patch) ? $patch['settings'] : $patch['settings_json'];
            if (is_string($raw)) {
                $raw = json_decode($raw, true);
            }
            $sets['settings_json'] = json_encode(self::cleanSettings($raw), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('conditions', $patch) || array_key_exists('conditions_json', $patch)) {
            $raw = array_key_exists('conditions', $patch) ? $patch['conditions'] : $patch['conditions_json'];
            if (is_string($raw)) {
                $raw = json_decode($raw, true);
            }
            $sets['conditions_json'] = json_encode(self::cleanConditions($raw), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('status', $patch)) {
            $status = (string) $patch['status'];
            if (!in_array($status, self::STATUSES, true)) {
                throw new HttpError('非法模板状态：' . $status, 422);
            }
            $sets['status'] = $status;
        }
        if (array_key_exists('priority', $patch)) {
            $sets['priority'] = max(self::PRIORITY_MIN, min(self::PRIORITY_MAX, (int) $patch['priority']));
        }
        if ($sets === []) {
            return $cur;
        }
        $sets['_rev'] = $rev + 1;
        $sets['updated_at'] = Str::now();
        Db::update('element_templates', $sets, 'id = :id AND site_id = :site_id AND _rev = :rev', [
            'id' => $id,
            'site_id' => $siteId,
            'rev' => $rev,
        ]);
        $updated = self::get($siteId, $id);
        if ($updated === null || (int) $updated['_rev'] !== $rev + 1) {
            throw new HttpError('版本冲突，请刷新后重试', 409, 'REV_CONFLICT');
        }
        ElementRevisions::record($siteId, 'template', $id, (int) $updated['_rev'], $updated['doc'], $updated['settings'], 'update');
        Audit::log('element_template.update', $siteId, 'element_template', $id, ['keys' => array_keys($sets)]);
        return $updated;
    }

    public static function remove(string $siteId, string $id): void
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('模板不存在', 404);
        }
        $now = Str::now();
        Db::q('UPDATE element_templates SET deleted_at = ?, updated_at = ? WHERE id = ? AND site_id = ?', [$now, $now, $id, $siteId]);
        Audit::log('element_template.delete', $siteId, 'element_template', $id, ['kind' => $cur['kind'], 'type' => $cur['type']]);
    }

    public static function duplicate(string $siteId, string $id): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('模板不存在', 404);
        }
        $copy = self::create(
            $siteId,
            (string) $cur['kind'],
            (string) $cur['type'],
            self::cleanName((string) $cur['name'] . ' 副本'),
            $cur['doc'],
            $cur['settings'],
            $cur['conditions'],
            'draft',
            (int) $cur['priority']
        );
        Audit::log('element_template.duplicate', $siteId, 'element_template', (string) $copy['id'], ['from' => $id]);
        return $copy;
    }

    public static function saveAsTemplate(
        string $siteId,
        string $kind,
        string $type,
        string $name,
        mixed $doc,
        array $settings = []
    ): array {
        return self::create($siteId, $kind, $type, $name, $doc, $settings, [], 'draft', 100);
    }

    public static function restoreRevision(string $siteId, string $templateId, string $revisionId): array
    {
        $cur = self::get($siteId, $templateId);
        if ($cur === null) {
            throw new HttpError('模板不存在', 404);
        }
        $revision = ElementRevisions::find($siteId, 'template', $templateId, $revisionId);
        if ($revision === null) {
            throw new HttpError('修订不存在', 404);
        }
        $updated = self::update(
            $siteId,
            $templateId,
            ['doc' => $revision['doc'], 'settings' => $revision['settings']],
            (int) $cur['_rev']
        );
        Audit::log('element_template.restore_revision', $siteId, 'element_template', $templateId, ['revision_id' => $revisionId]);
        return $updated;
    }

    /**
     * 模块级快照：按 nodeId（sec_/col_/blk_/el_）取当前 doc 节点，写一条 target_ref=nodeId 的修订。
     * doc 存 {node, node_id} 包装；不改动模板本身 _rev。
     */
    public static function snapshotModule(string $siteId, string $templateId, string $nodeId, string $label = ''): array
    {
        $cur = self::get($siteId, $templateId);
        if ($cur === null) {
            throw new HttpError('模板不存在', 404);
        }
        $payload = ElementDocument::nodePayloadById($cur['doc'], $nodeId);
        if ($payload === null) {
            throw new HttpError('节点不存在：' . $nodeId, 404, 'NODE_NOT_FOUND');
        }
        ElementRevisions::record(
            $siteId,
            'template',
            $templateId,
            (int) $cur['_rev'],
            $payload,
            [],
            $label !== '' ? $label : 'module_snapshot',
            $nodeId
        );
        $row = ElementRevisions::listFor($siteId, 'template', $templateId, $nodeId);
        $latest = $row !== [] ? $row[0] : null;
        Audit::log('element_template.snapshot_module', $siteId, 'element_template', $templateId, ['node_id' => $nodeId]);
        return ['ok' => true, 'revision' => $latest !== null ? [
            'id' => (string) $latest['id'],
            'node_id' => (string) ($latest['target_ref'] ?? ''),
            'rev' => (int) $latest['rev'],
            'label' => (string) ($latest['label'] ?? ''),
            'created_at' => (string) ($latest['created_at'] ?? ''),
        ] : null];
    }

    /**
     * 模块级恢复：按 revisionId（须 target_ref=nodeId）取快照，把节点替换回当前 doc，
     * 经 CAS update 写回模板并产生一条新全量修订。
     */
    public static function restoreModule(string $siteId, string $templateId, string $revisionId, string $nodeId): array
    {
        $cur = self::get($siteId, $templateId);
        if ($cur === null) {
            throw new HttpError('模板不存在', 404);
        }
        $revision = ElementRevisions::find($siteId, 'template', $templateId, $revisionId, $nodeId);
        if ($revision === null) {
            throw new HttpError('修订不存在', 404);
        }
        $payload = is_array($revision['doc'] ?? null) ? $revision['doc'] : [];
        $node = is_array($payload['node'] ?? null) ? $payload['node'] : null;
        if ($node === null) {
            throw new HttpError('修订无节点载荷', 422, 'NO_PAYLOAD');
        }
        $doc = $cur['doc'];
        if (!ElementDocument::replaceNodeById($doc, $nodeId, $node)) {
            throw new HttpError('节点已不在文档中，无法恢复：' . $nodeId, 409, 'NODE_MISSING');
        }
        $updated = self::update($siteId, $templateId, ['doc' => $doc], (int) $cur['_rev']);
        Audit::log('element_template.restore_module', $siteId, 'element_template', $templateId, ['revision_id' => $revisionId, 'node_id' => $nodeId]);
        return $updated;
    }

    /** 列出模板某节点（nodeId='' 表示全量快照 + 全部节点）的修订（最新在前）。 */
    public static function listModuleRevisions(string $siteId, string $templateId, string $nodeId = ''): array
    {
        $self = self::get($siteId, $templateId);
        if ($self === null) {
            return [];
        }
        $rows = ElementRevisions::listFor($siteId, 'template', $templateId, $nodeId);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => (string) $r['id'],
                'target_ref' => (string) ($r['target_ref'] ?? ''),
                'rev' => (int) $r['rev'],
                'label' => (string) ($r['label'] ?? ''),
                'created_at' => (string) ($r['created_at'] ?? ''),
            ];
        }
        return $out;
    }

    /* ---------------- 清洗/校验 ---------------- */

    public static function decorate(array $row): array
    {
        $doc = json_decode((string) ($row['doc_json'] ?? '{}'), true);
        $row['doc'] = is_array($doc) ? $doc : [];
        $settings = json_decode((string) ($row['settings_json'] ?? '{}'), true);
        $row['settings'] = is_array($settings) ? $settings : [];
        $conditions = json_decode((string) ($row['conditions_json'] ?? '{}'), true);
        $row['conditions'] = is_array($conditions) ? $conditions : [];
        return $row;
    }

    public static function cleanName(mixed $raw): string
    {
        $name = is_scalar($raw) ? (string) $raw : '';
        $name = trim(strip_tags($name));
        if ($name === '') {
            $name = '未命名模板';
        }
        return mb_substr($name, 0, 80);
    }

    /** 模板 settings 白名单：noindex + tokens（仅保留传入的已注册令牌 key） */
    public static function cleanSettings(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        if (array_key_exists('noindex', $raw)) {
            $out['noindex'] = !empty($raw['noindex']);
        }
        if (is_array($raw['tokens'] ?? null)) {
            $clean = DesignTokens::sanitize($raw['tokens']);
            $picked = [];
            foreach (array_keys($raw['tokens']) as $k) {
                $k = (string) $k;
                if (array_key_exists($k, $clean)) {
                    $picked[$k] = $clean[$k];
                }
            }
            $out['tokens'] = $picked;
        }
        return $out;
    }

    /**
     * 主题模板显示条件清洗：
     * targets / collections / entries / languages / when
     */
    public static function cleanConditions(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];

        if (is_array($raw['targets'] ?? null)) {
            $targets = [];
            foreach ($raw['targets'] as $t) {
                if (!is_scalar($t)) {
                    continue;
                }
                $t = trim((string) $t);
                if (in_array($t, self::CONDITION_TARGETS, true) && !in_array($t, $targets, true)) {
                    $targets[] = $t;
                }
            }
            if ($targets !== []) {
                $out['targets'] = $targets;
            }
        }

        if (is_array($raw['collections'] ?? null)) {
            $cols = [];
            foreach ($raw['collections'] as $c) {
                if (!is_scalar($c)) {
                    continue;
                }
                $c = trim((string) $c);
                if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_\-]{0,39}$/', $c) && !in_array($c, $cols, true) && count($cols) < 20) {
                    $cols[] = $c;
                }
            }
            if ($cols !== []) {
                $out['collections'] = $cols;
            }
        }

        if (is_array($raw['entries'] ?? null)) {
            $entries = [];
            foreach ($raw['entries'] as $e) {
                if (!is_scalar($e)) {
                    continue;
                }
                $e = trim((string) $e);
                if ($e !== '' && mb_strlen($e) <= 120 && !preg_match('/[<>\r\n]/', $e) && !in_array($e, $entries, true) && count($entries) < 50) {
                    $entries[] = $e;
                }
            }
            if ($entries !== []) {
                $out['entries'] = $entries;
            }
        }

        if (is_array($raw['languages'] ?? null)) {
            $langs = [];
            foreach ($raw['languages'] as $l) {
                if (!is_scalar($l)) {
                    continue;
                }
                $l = strtolower(trim((string) $l));
                if (preg_match('/^[a-z0-9]{2,3}(?:-[a-z0-9]{2,8})*$/', $l) && !in_array($l, $langs, true) && count($langs) < 20) {
                    $langs[] = $l;
                }
            }
            if ($langs !== []) {
                $out['languages'] = $langs;
            }
        }

        $when = ElementDocument::cleanWhen($raw['when'] ?? null);
        if ($when !== null) {
            $out['when'] = $when;
        }
        return $out;
    }

    /* ---------------- 主题模板解析 ---------------- */

    /**
     * 解析匹配的主题模板部件（header/footer/single/archive/page/404）。
     * 仅取 published 且未软删；条件匹配后按
     * priority ASC → 条件精确度 DESC → updated_at DESC → id ASC 确定性选一。
     */
    public static function resolveTheme(string $siteId, string $part, array $context): ?array
    {
        $part = trim($part);
        if ($siteId === '' || !in_array($part, self::TYPES['theme'], true)) {
            return null;
        }
        $rows = Db::all(
            "SELECT * FROM element_templates WHERE site_id = ? AND kind = 'theme' AND type = ? AND status = 'published' AND deleted_at IS NULL",
            [$siteId, $part]
        );
        if ($rows === []) {
            return null;
        }
        $candidates = [];
        foreach ($rows as $row) {
            $row = self::decorate($row);
            $row['conditions'] = self::cleanConditions($row['conditions']);
            if (!self::themeConditionsMatch($row['conditions'], $context, $siteId)) {
                continue;
            }
            $row['_specificity'] = self::conditionSpecificity($row['conditions']);
            $candidates[] = $row;
        }
        if ($candidates === []) {
            return null;
        }
        usort($candidates, static function (array $a, array $b): int {
            $pa = (int) ($a['priority'] ?? 100);
            $pb = (int) ($b['priority'] ?? 100);
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            $sa = (int) ($a['_specificity'] ?? 0);
            $sb = (int) ($b['_specificity'] ?? 0);
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }
            $ta = (string) ($a['updated_at'] ?? '');
            $tb = (string) ($b['updated_at'] ?? '');
            if ($ta !== $tb) {
                return strcmp($tb, $ta);
            }
            return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
        });
        $best = $candidates[0];
        unset($best['_specificity']);
        return $best;
    }

    private static function themeConditionsMatch(array $conds, array $context, string $siteId): bool
    {
        if ($conds === []) {
            return true;
        }
        $pageType = strtolower(trim((string) ($context['page_type'] ?? '')));
        if (!empty($conds['targets']) && is_array($conds['targets'])) {
            if ($pageType === '' || !in_array($pageType, $conds['targets'], true)) {
                return false;
            }
        }
        if (!empty($conds['collections']) && is_array($conds['collections'])) {
            $collection = (string) ($context['collection_slug'] ?? '');
            if ($collection === '' || !in_array($collection, $conds['collections'], true)) {
                return false;
            }
        }
        if (!empty($conds['entries']) && is_array($conds['entries'])) {
            $entry = (string) ($context['entry_slug'] ?? '');
            if ($entry === '' || !in_array($entry, $conds['entries'], true)) {
                return false;
            }
        }
        if (!empty($conds['languages']) && is_array($conds['languages'])) {
            if (!self::languageMatches((string) ($context['language'] ?? ''), $conds['languages'])) {
                return false;
            }
        }
        $when = $conds['when'] ?? null;
        if ($when !== null && $when !== '' && $when !== []) {
            $whenConds = null;
            if (is_string($when) && str_starts_with($when, 'soul:')) {
                $soulName = substr($when, 5);
                try {
                    $soul = Db::one(
                        'SELECT conditions_json FROM audience_groups WHERE site_id = ? AND (id = ? OR name = ?) AND deleted_at IS NULL AND status = "active" LIMIT 1',
                        [$siteId, $soulName, $soulName]
                    );
                } catch (Throwable) {
                    $soul = null;
                }
                if ($soul === null) {
                    return false;
                }
                $decoded = json_decode((string) $soul['conditions_json'], true);
                $whenConds = is_array($decoded) ? $decoded : null;
            } elseif (is_string($when)) {
                $decoded = json_decode($when, true);
                $whenConds = is_array($decoded) ? $decoded : null;
            } elseif (is_array($when)) {
                $whenConds = $when;
            }
            if ($whenConds === null) {
                return false;
            }
            if ($whenConds !== []) {
                $ctx = is_array($context['ctx'] ?? null) ? $context['ctx'] : [];
                try {
                    if (!Conditions::matches($whenConds, $ctx)) {
                        return false;
                    }
                } catch (Throwable) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function conditionSpecificity(array $conds): int
    {
        $score = 0;
        foreach (['targets', 'collections', 'entries', 'languages'] as $key) {
            if (!empty($conds[$key]) && is_array($conds[$key])) {
                $score++;
            }
        }
        if (array_key_exists('when', $conds) && $conds['when'] !== null && $conds['when'] !== [] && $conds['when'] !== '') {
            $score++;
        }
        return $score;
    }

    private static function languageMatches(string $language, array $wanted): bool
    {
        $language = strtolower(trim($language));
        if ($language === '') {
            return false;
        }
        foreach ($wanted as $w) {
            $w = strtolower(trim((string) $w));
            if ($w === '') {
                continue;
            }
            if ($language === $w || str_starts_with($language, $w . '-') || str_starts_with($w, $language . '-')) {
                return true;
            }
        }
        return false;
    }

    public static function assertKindType(string $kind, string $type): void
    {
        if (!isset(self::TYPES[$kind]) || !in_array($type, self::TYPES[$kind], true)) {
            throw new HttpError('非法模板类型：' . $kind . '/' . $type, 422);
        }
    }
}
