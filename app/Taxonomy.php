<?php
declare(strict_types=1);

/**
 * 分类法（taxonomy）：category 走两级树，tag 走扁平标签，与条目多对多绑定。
 * 只做归类与聚合，不改变条目本身的 URL 语义（URL 由集合的 url_pattern 或 routes 决定）。
 */
final class Taxonomy
{
    public const TYPES = ['category', 'tag'];
    public const MAX_DEPTH = 2;
    private const STATUSES = ['active', 'hidden'];

    public static function taxonomy(string $t): string
    {
        $t = strtolower(trim($t));
        return in_array($t, self::TYPES, true) ? $t : 'category';
    }

    public static function create(string $siteId, array $in): array
    {
        $tax = self::taxonomy((string) ($in['taxonomy'] ?? 'category'));
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('分类名称不能为空', 422);
        }
        $slug = self::slugOf((string) ($in['slug'] ?? ''), $name);
        self::assertFree($siteId, $tax, $slug);
        $parentId = self::parentOf($siteId, $tax, (string) ($in['parent_id'] ?? ''));
        $status = (string) ($in['status'] ?? 'active');
        $now = Str::now();
        $row = [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'taxonomy' => $tax,
            'parent_id' => $parentId,
            'name' => mb_substr($name, 0, 120),
            'slug' => $slug,
            'description' => ($in['description'] ?? null) ? mb_substr((string) $in['description'], 0, 500) : null,
            'sort' => max(-100000, min(100000, (int) ($in['sort'] ?? 0))),
            'status' => in_array($status, self::STATUSES, true) ? $status : 'active',
            'entry_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        Db::insert('terms', $row);
        return self::get($siteId, (string) $row['id']) ?? $row;
    }

    public static function update(string $siteId, string $id, array $in): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('分类不存在', 404);
        }
        $tax = (string) $cur['taxonomy'];
        $row = [];
        if (isset($in['name'])) {
            $name = trim((string) $in['name']);
            if ($name === '') {
                throw new HttpError('分类名称不能为空', 422);
            }
            $row['name'] = mb_substr($name, 0, 120);
        }
        if (isset($in['slug'])) {
            $slug = self::slugOf((string) $in['slug'], (string) ($row['name'] ?? $cur['name']));
            if ($slug !== (string) $cur['slug']) {
                self::assertFree($siteId, $tax, $slug, $id);
            }
            $row['slug'] = $slug;
        }
        if (array_key_exists('parent_id', $in)) {
            $parentId = self::parentOf($siteId, $tax, (string) ($in['parent_id'] ?? ''), $id);
            $row['parent_id'] = $parentId;
        }
        if (array_key_exists('description', $in)) {
            $row['description'] = ($in['description'] ?? null) ? mb_substr((string) $in['description'], 0, 500) : null;
        }
        if (isset($in['sort'])) {
            $row['sort'] = max(-100000, min(100000, (int) $in['sort']));
        }
        if (isset($in['status'])) {
            $status = (string) $in['status'];
            $row['status'] = in_array($status, self::STATUSES, true) ? $status : 'active';
        }
        if ($row === []) {
            return $cur;
        }
        $row['updated_at'] = Str::now();
        Db::update('terms', $row, 'id = :wid AND site_id = :wsite', ['wid' => $id, 'wsite' => $siteId]);
        return self::get($siteId, $id) ?? $cur;
    }

    public static function get(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM terms WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
    }

    public static function bySlug(string $siteId, string $tax, string $slug): ?array
    {
        return Db::one(
            'SELECT * FROM terms WHERE site_id = ? AND taxonomy = ? AND slug = ? AND deleted_at IS NULL',
            [$siteId, self::taxonomy($tax), $slug]
        );
    }

    /** @return array<int,array> 平铺列表 */
    public static function listOf(string $siteId, string $tax = 'category', bool $withHidden = true): array
    {
        $sql = 'SELECT * FROM terms WHERE site_id = ? AND taxonomy = ? AND deleted_at IS NULL';
        if (!$withHidden) {
            $sql .= " AND status = 'active'";
        }
        $sql .= ' ORDER BY sort ASC, name ASC';
        return Db::all($sql, [$siteId, self::taxonomy($tax)]);
    }

    /** @return array<int,array> 两级树 */
    public static function tree(string $siteId, string $tax = 'category', bool $withHidden = true): array
    {
        $rows = self::listOf($siteId, $tax, $withHidden);
        $byId = [];
        foreach ($rows as $r) {
            $r['children'] = [];
            $byId[(string) $r['id']] = $r;
        }
        $out = [];
        foreach ($byId as $id => $r) {
            $p = (string) ($r['parent_id'] ?? '');
            if ($p !== '' && isset($byId[$p])) {
                continue;
            }
            $out[] = $r;
        }
        foreach ($out as &$root) {
            foreach ($byId as $id => $r) {
                if ((string) ($r['parent_id'] ?? '') === (string) $root['id']) {
                    $root['children'][] = $r;
                }
            }
        }
        unset($root);
        return $out;
    }

    public static function remove(string $siteId, string $id): void
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            return;
        }
        $kids = Db::one('SELECT COUNT(*) AS n FROM terms WHERE site_id = ? AND parent_id = ? AND deleted_at IS NULL', [$siteId, $id]);
        if ((int) ($kids['n'] ?? 0) > 0) {
            throw new HttpError('该分类下还有子分类，请先处理子分类', 409);
        }
        Db::q('UPDATE terms SET deleted_at = ? WHERE id = ? AND site_id = ?', [Str::now(), $id, $siteId]);
        Db::q('DELETE FROM entry_terms WHERE term_id = ? AND site_id = ?', [$id, $siteId]);
    }

    /**
     * 替换式绑定：传进来的 term 列表就是这条条目最终的全部分类。
     *
     * @param array<int,string> $termIds
     */
    public static function attach(string $siteId, string $entryId, array $termIds): array
    {
        $entry = Db::one('SELECT * FROM entries WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$entryId, $siteId]);
        if ($entry === null) {
            throw new HttpError('条目不存在', 404);
        }
        $clean = [];
        foreach ($termIds as $t) {
            $t = trim((string) $t);
            if ($t === '' || isset($clean[$t])) {
                continue;
            }
            $term = self::get($siteId, $t);
            if ($term === null && !self::looksLikeId($t)) {
                $term = self::bySlug($siteId, 'category', $t) ?? self::bySlug($siteId, 'tag', $t);
            }
            if ($term === null) {
                throw new HttpError('分类不存在：' . $t, 422);
            }
            $clean[(string) $term['id']] = true;
        }
        $before = array_map(
            static fn(array $r): string => (string) $r['term_id'],
            Db::all('SELECT term_id FROM entry_terms WHERE site_id = ? AND entry_id = ?', [$siteId, $entryId])
        );
        Db::q('DELETE FROM entry_terms WHERE site_id = ? AND entry_id = ?', [$siteId, $entryId]);
        $now = Str::now();
        foreach (array_keys($clean) as $tid) {
            Db::insert('entry_terms', [
                'site_id' => $siteId,
                'entry_id' => $entryId,
                'term_id' => $tid,
                'created_at' => $now,
            ]);
        }
        foreach (array_unique(array_merge($before, array_keys($clean))) as $tid) {
            self::recount($siteId, $tid);
        }
        return self::ofEntry($siteId, $entryId);
    }

    public static function detach(string $siteId, string $entryId, string $termId): void
    {
        Db::q('DELETE FROM entry_terms WHERE site_id = ? AND entry_id = ? AND term_id = ?', [$siteId, $entryId, $termId]);
        self::recount($siteId, $termId);
    }

    /** @return array<int,array> */
    public static function ofEntry(string $siteId, string $entryId): array
    {
        return Db::all(
            'SELECT t.* FROM entry_terms et JOIN terms t ON t.id = et.term_id
             WHERE et.site_id = ? AND et.entry_id = ? AND t.deleted_at IS NULL
             ORDER BY t.taxonomy ASC, t.sort ASC',
            [$siteId, $entryId]
        );
    }

    /**
     * 批量取多个条目的分类/标签（列表页一次查询）。
     * @param array<int,string> $entryIds
     * @return array<string,array<int,array>> entry_id => [{id,name,taxonomy}, ...]
     */
    public static function termsForEntries(string $siteId, array $entryIds): array
    {
        $ids = array_values(array_filter(array_map('strval', $entryIds), static fn($v) => $v !== ''));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all(
            "SELECT et.entry_id AS eid, t.id AS tid, t.name AS name, t.taxonomy AS taxonomy
               FROM entry_terms et JOIN terms t ON t.id = et.term_id
              WHERE et.site_id = ? AND t.deleted_at IS NULL AND et.entry_id IN ($ph)
              ORDER BY t.taxonomy ASC, t.sort ASC",
            array_merge([$siteId], $ids)
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['eid']][] = $r;
        }
        return $map;
    }

    /** 条目列表：分类归档页用 */
    public static function entriesOf(string $siteId, string $termId, int $limit = 20, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        return Db::all(
            "SELECT e.*, c.slug AS collection_slug, c.url_pattern AS collection_pattern
             FROM entry_terms et
             JOIN entries e ON e.id = et.entry_id
             JOIN collections c ON c.id = e.collection_id
             WHERE et.site_id = ? AND et.term_id = ? AND e.deleted_at IS NULL AND e.status = 'published'
             ORDER BY e.published_at DESC, e.created_at DESC LIMIT ? OFFSET ?",
            [$siteId, $termId, $limit, $offset]
        );
    }

    public static function recount(string $siteId, string $termId): void
    {
        $row = Db::one(
            "SELECT COUNT(*) AS n FROM entry_terms et JOIN entries e ON e.id = et.entry_id
             WHERE et.term_id = ? AND e.status = 'published' AND e.deleted_at IS NULL",
            [$termId]
        );
        Db::q('UPDATE terms SET entry_count = ?, updated_at = ? WHERE id = ? AND site_id = ?', [
            (int) ($row['n'] ?? 0),
            Str::now(),
            $termId,
            $siteId,
        ]);
    }

    private static function slugOf(string $slug, string $fallback): string
    {
        $slug = trim($slug);
        if ($slug === '') {
            $slug = Str::slug($fallback);
        }
        if ($slug === '') {
            throw new HttpError('分类标识不能为空', 422);
        }
        if (!preg_match('#^[a-z0-9][a-z0-9-]{0,63}$#', $slug)) {
            throw new HttpError('分类标识只允许小写字母、数字与 -（1-64 位）', 422);
        }
        return $slug;
    }

    private static function assertFree(string $siteId, string $tax, string $slug, string $exceptId = ''): void
    {
        $row = Db::one(
            'SELECT id FROM terms WHERE site_id = ? AND taxonomy = ? AND slug = ? AND deleted_at IS NULL',
            [$siteId, self::taxonomy($tax), $slug]
        );
        if ($row !== null && (string) $row['id'] !== $exceptId) {
            throw new HttpError('该分类标识已被占用', 409);
        }
    }

    private static function parentOf(string $siteId, string $tax, string $parentId, string $selfId = ''): ?string
    {
        $parentId = trim($parentId);
        if ($parentId === '') {
            return null;
        }
        if ($parentId === $selfId) {
            throw new HttpError('分类不能把自己设成父级', 422);
        }
        $parent = self::get($siteId, $parentId);
        if ($parent === null) {
            throw new HttpError('父级分类不存在', 422);
        }
        if ((string) $parent['taxonomy'] !== $tax) {
            throw new HttpError('父级分类必须是同一分类法', 422);
        }
        if ((string) ($parent['parent_id'] ?? '') !== '') {
            throw new HttpError('最多支持两级分类：父级本身不能再有父级', 422);
        }
        if ($selfId !== '') {
            $kids = Db::one('SELECT COUNT(*) AS n FROM terms WHERE site_id = ? AND parent_id = ? AND deleted_at IS NULL', [$siteId, $selfId]);
            if ((int) ($kids['n'] ?? 0) > 0) {
                throw new HttpError('该分类下已有子分类，不能再挂到别的父级下', 422);
            }
        }
        return $parentId;
    }

    private static function looksLikeId(string $v): bool
    {
        return (bool) preg_match('#^[0-9A-HJKMNP-TV-Z]{26}$#i', $v);
    }
}
