<?php
declare(strict_types=1);

/* ============================================================
 * 通用文档修订（ElementRevisions）
 *
 * 目标类型：template（element_templates）/ page_design（page_designs）/
 * entry_blocks（entries.data._blocks 保存快照）。
 * 每次保存写一条快照，每目标只保留最近 KEEP 条，支持列表与恢复。
 * ============================================================ */

final class ElementRevisions
{
    public const KEEP = 20;
    public const TARGETS = ['template', 'page_design', 'entry_blocks'];
    /** target_ref 上限：节点 ID 清洗后长度（与 ElementDocument::ID_RE 4..40 对齐，留 64 余量） */
    public const TARGET_REF_MAX = 64;

    /** 清洗 target_ref：仅允许字母/数字/下划线/连字符，超长丢弃（返回 ''）。 */
    public static function cleanTargetRef(mixed $raw): string
    {
        $ref = trim((string) (is_scalar($raw) ? $raw : ''));
        if ($ref === '' || !preg_match('/^[A-Za-z0-9_\-]+$/', $ref)) {
            return '';
        }
        return mb_substr($ref, 0, self::TARGET_REF_MAX);
    }

    /**
     * 记录修订快照并清理超出保留上限的旧记录。
     * $targetRef 为空 = 全量快照；非空 = 模块（节点）级快照，doc 存节点 payload。
     */
    public static function record(
        string $siteId,
        string $targetType,
        string $targetId,
        int $rev,
        array $doc,
        array $settings = [],
        string $label = '',
        string $targetRef = ''
    ): void {
        if ($siteId === '' || $targetId === '' || !in_array($targetType, self::TARGETS, true)) {
            return;
        }
        $id = 'erev_' . bin2hex(random_bytes(6));
        $label = trim($label);
        if ($label !== '') {
            $label = mb_substr($label, 0, 80);
        }
        $ref = self::cleanTargetRef($targetRef);
        Db::insert('element_revisions', [
            'id' => $id,
            'site_id' => $siteId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'target_ref' => $ref,
            'rev' => $rev,
            'label' => $label,
            'doc_json' => json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'settings_json' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'created_at' => Str::now(),
        ]);
        // 保留上限按「目标 + 节点」维度计算：同一 target_ref 各自保留最近 KEEP 条
        $rows = Db::all(
            'SELECT id FROM element_revisions WHERE site_id = ? AND target_type = ? AND target_id = ? AND target_ref = ? ORDER BY rev DESC, created_at DESC, id DESC',
            [$siteId, $targetType, $targetId, $ref]
        );
        if (count($rows) > self::KEEP) {
            foreach (array_slice($rows, self::KEEP) as $old) {
                Db::q('DELETE FROM element_revisions WHERE id = ? AND site_id = ?', [(string) $old['id'], $siteId]);
            }
        }
    }

    /**
     * 列出某目标（可选某节点）的修订（最新在前）。
     * $targetRef = '' 时返回全量快照 + 全部节点快照；非空时仅返回该节点快照。
     * @return array<int,array>
     */
    public static function listFor(string $siteId, string $targetType, string $targetId, string $targetRef = ''): array
    {
        if ($siteId === '' || $targetId === '' || !in_array($targetType, self::TARGETS, true)) {
            return [];
        }
        $ref = self::cleanTargetRef($targetRef);
        $rows = Db::all(
            'SELECT * FROM element_revisions WHERE site_id = ? AND target_type = ? AND target_id = ? AND target_ref = ? ORDER BY rev DESC, created_at DESC, id DESC',
            [$siteId, $targetType, $targetId, $ref]
        );
        return array_map([self::class, 'decorate'], $rows);
    }

    /**
     * 查找某目标的单条修订（含站点隔离 + 可选节点隔离）。
     * $targetRef 传 '' 时匹配全量快照；非空时匹配对应节点快照。
     */
    public static function find(string $siteId, string $targetType, string $targetId, string $revisionId, string $targetRef = ''): ?array
    {
        if ($siteId === '' || $targetId === '' || $revisionId === '' || !in_array($targetType, self::TARGETS, true)) {
            return null;
        }
        $ref = self::cleanTargetRef($targetRef);
        $row = Db::one(
            'SELECT * FROM element_revisions WHERE id = ? AND site_id = ? AND target_type = ? AND target_id = ? AND target_ref = ?',
            [$revisionId, $siteId, $targetType, $targetId, $ref]
        );
        return $row !== null ? self::decorate($row) : null;
    }

    public static function decorate(array $row): array
    {
        $doc = json_decode((string) ($row['doc_json'] ?? '{}'), true);
        $row['doc'] = is_array($doc) ? $doc : [];
        $settings = json_decode((string) ($row['settings_json'] ?? '{}'), true);
        $row['settings'] = is_array($settings) ? $settings : [];
        $row['target_ref'] = (string) ($row['target_ref'] ?? '');
        return $row;
    }
}
