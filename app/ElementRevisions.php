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

    /**
     * 记录修订快照并清理超出保留上限的旧记录。
     */
    public static function record(
        string $siteId,
        string $targetType,
        string $targetId,
        int $rev,
        array $doc,
        array $settings = [],
        string $label = ''
    ): void {
        if ($siteId === '' || $targetId === '' || !in_array($targetType, self::TARGETS, true)) {
            return;
        }
        $id = 'erev_' . bin2hex(random_bytes(6));
        $label = trim($label);
        if ($label !== '') {
            $label = mb_substr($label, 0, 80);
        }
        Db::insert('element_revisions', [
            'id' => $id,
            'site_id' => $siteId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'rev' => $rev,
            'label' => $label,
            'doc_json' => json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'settings_json' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'created_at' => Str::now(),
        ]);
        $rows = Db::all(
            'SELECT id FROM element_revisions WHERE site_id = ? AND target_type = ? AND target_id = ? ORDER BY rev DESC, created_at DESC, id DESC',
            [$siteId, $targetType, $targetId]
        );
        if (count($rows) > self::KEEP) {
            foreach (array_slice($rows, self::KEEP) as $old) {
                Db::q('DELETE FROM element_revisions WHERE id = ? AND site_id = ?', [(string) $old['id'], $siteId]);
            }
        }
    }

    /**
     * 列出某目标的修订（最新在前）。
     * @return array<int,array>
     */
    public static function listFor(string $siteId, string $targetType, string $targetId): array
    {
        if ($siteId === '' || $targetId === '' || !in_array($targetType, self::TARGETS, true)) {
            return [];
        }
        $rows = Db::all(
            'SELECT * FROM element_revisions WHERE site_id = ? AND target_type = ? AND target_id = ? ORDER BY rev DESC, created_at DESC, id DESC',
            [$siteId, $targetType, $targetId]
        );
        return array_map([self::class, 'decorate'], $rows);
    }

    /**
     * 查找某目标的单条修订（含站点隔离）。
     */
    public static function find(string $siteId, string $targetType, string $targetId, string $revisionId): ?array
    {
        if ($siteId === '' || $targetId === '' || $revisionId === '' || !in_array($targetType, self::TARGETS, true)) {
            return null;
        }
        $row = Db::one(
            'SELECT * FROM element_revisions WHERE id = ? AND site_id = ? AND target_type = ? AND target_id = ?',
            [$revisionId, $siteId, $targetType, $targetId]
        );
        return $row !== null ? self::decorate($row) : null;
    }

    public static function decorate(array $row): array
    {
        $doc = json_decode((string) ($row['doc_json'] ?? '{}'), true);
        $row['doc'] = is_array($doc) ? $doc : [];
        $settings = json_decode((string) ($row['settings_json'] ?? '{}'), true);
        $row['settings'] = is_array($settings) ? $settings : [];
        return $row;
    }
}
