<?php
declare(strict_types=1);

/**
 * slug 路由：把一条短链（/go/{slug} 或站点根上的 /{slug}）绑定到任意资源。
 *
 * target_type：
 *   slot      —— 绑定响应槽，交给 ResponsePool 走"条件池 + 兜底池"的完整决策链
 *   asset     —— 绑定媒体资产，302 到带签名的下载地址
 *   entry     —— 绑定条目（collectionSlug/entrySlug），302 到该条目的规范地址
 *   redirect  —— 直接跳转到 target_ref 里的 URL
 *   html       —— 直接把 target_ref 当 HTML 输出（建议 < 8KB，大的走 slot）
 */
final class Routes
{
    public const TARGETS = ['slot', 'asset', 'entry', 'redirect', 'html'];
    private const STATUSES = ['active', 'paused'];

    /** 站点根兜底匹配时需要让路的保留前缀 */
    public const RESERVED = [
        'go', 'r', 'dl', 'rp', 'media', 'admin', 'api', 'mcp', 'healthz', 'assets',
        '_e', 'c', 'tag', 'post', 'p', 'upload', 'uploads', 'login', 'logout',
        'sitemap', 'sitemap.xml', 'robots.txt', 'favicon.ico', 'preview',
    ];

    public static function create(string $siteId, array $in): array
    {
        $slug = self::slugOf((string) ($in['slug'] ?? ''));
        $type = self::targetType((string) ($in['target_type'] ?? 'slot'));
        $ref = trim((string) ($in['target_ref'] ?? ''));
        if ($ref === '') {
            throw new HttpError('目标不能为空', 422);
        }
        self::assertFree($siteId, $slug);
        self::assertTarget($siteId, $type, $ref);
        $status = (string) ($in['status'] ?? 'active');
        $now = Str::now();
        $row = [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'slug' => $slug,
            'target_type' => $type,
            'target_ref' => $ref,
            'status' => in_array($status, self::STATUSES, true) ? $status : 'active',
            'priority' => max(-100000, min(100000, (int) ($in['priority'] ?? 100))),
            'conditions_json' => self::condsJson($in['conditions'] ?? null),
            'hit_count' => 0,
            'note' => ($in['note'] ?? null) ? mb_substr((string) $in['note'], 0, 500) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        Db::insert('routes', $row);
        return self::get($siteId, (string) $row['id']) ?? $row;
    }

    public static function update(string $siteId, string $id, array $in): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('路由不存在', 404);
        }
        $row = [];
        if (isset($in['slug'])) {
            $slug = self::slugOf((string) $in['slug']);
            if ($slug !== (string) $cur['slug']) {
                self::assertFree($siteId, $slug, $id);
            }
            $row['slug'] = $slug;
        }
        if (isset($in['target_type'])) {
            $row['target_type'] = self::targetType((string) $in['target_type']);
        }
        if (isset($in['target_ref'])) {
            $row['target_ref'] = trim((string) $in['target_ref']);
        }
        if (isset($row['target_type']) || isset($row['target_ref'])) {
            self::assertTarget(
                $siteId,
                (string) ($row['target_type'] ?? $cur['target_type']),
                (string) ($row['target_ref'] ?? $cur['target_ref'])
            );
        }
        if (isset($in['status'])) {
            $status = (string) $in['status'];
            $row['status'] = in_array($status, self::STATUSES, true) ? $status : 'active';
        }
        if (isset($in['priority'])) {
            $row['priority'] = max(-100000, min(100000, (int) $in['priority']));
        }
        if (array_key_exists('conditions', $in)) {
            $row['conditions_json'] = self::condsJson($in['conditions']);
        }
        if (array_key_exists('note', $in)) {
            $row['note'] = ($in['note'] ?? null) ? mb_substr((string) $in['note'], 0, 500) : null;
        }
        if ($row === []) {
            return $cur;
        }
        $row['updated_at'] = Str::now();
        Db::update('routes', $row, 'id = :wid AND site_id = :wsite', ['wid' => $id, 'wsite' => $siteId]);
        return self::get($siteId, $id) ?? $cur;
    }

    public static function get(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM routes WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
    }

    public static function bySlug(string $siteId, string $slug): ?array
    {
        return Db::one(
            'SELECT * FROM routes WHERE site_id = ? AND slug = ? AND deleted_at IS NULL',
            [$siteId, strtolower(trim($slug))]
        );
    }

    /** @return array<int,array> */
    public static function listOf(string $siteId): array
    {
        return Db::all(
            'SELECT * FROM routes WHERE site_id = ? AND deleted_at IS NULL ORDER BY priority DESC, created_at ASC',
            [$siteId]
        );
    }

    public static function remove(string $siteId, string $id): void
    {
        Db::q('UPDATE routes SET deleted_at = ?, updated_at = ? WHERE id = ? AND site_id = ?', [
            Str::now(),
            Str::now(),
            $id,
            $siteId,
        ]);
    }

    /** 条件是否命中这条路由（没配条件就是永远命中） */
    public static function matched(array $route, array $ctx): bool
    {
        if ((string) $route['status'] !== 'active') {
            return false;
        }
        $conds = json_decode((string) ($route['conditions_json'] ?? ''), true);
        if (!is_array($conds) || $conds === []) {
            return true;
        }
        return Conditions::matches($conds, $ctx);
    }

    /** /go/{slug} 或站点根 /{slug}：匹配后按 target_type 动态渲染 */
    public static function dispatch(array $site, string $slug): never
    {
        $siteId = (string) $site['id'];
        $route = self::bySlug($siteId, $slug);
        if ($route === null) {
            self::notFound();
        }
        $ctx = Context::collect($site);
        if (!self::matched($route, $ctx)) {
            self::notFound();
        }
        Db::q('UPDATE routes SET hit_count = hit_count + 1, updated_at = ? WHERE id = ?', [Str::now(), (string) $route['id']]);
        $ref = (string) $route['target_ref'];
        switch ((string) $route['target_type']) {
            case 'slot':
                ResponsePool::dispatch($site, $ref);
                // no break —— dispatch 是 never
            case 'asset':
                $asset = Asset::byRef($siteId, $ref);
                if ($asset === null) {
                    self::notFound();
                }
                Res::redirect(Asset::publicUrl($asset, '', 900), 302);
            case 'entry':
                Res::redirect(self::entryUrl($siteId, $ref), 302);
            case 'redirect':
                $url = trim($ref);
                if (!preg_match('#^https?://#i', $url)) {
                    self::notFound();
                }
                Res::redirect($url, 302);
            case 'html':
                Res::header('X-Robots-Tag', 'noindex, nofollow, noarchive');
                Res::header('Cache-Control', 'private, no-store, max-age=0');
                Res::html($ref, 200);
            default:
                self::notFound();
        }
    }

    private static function entryUrl(string $siteId, string $ref): string
    {
        $parts = explode('/', trim($ref, '/'), 2);
        $colSlug = (string) ($parts[0] ?? '');
        $entrySlug = (string) ($parts[1] ?? '');
        $col = Db::one('SELECT * FROM collections WHERE site_id = ? AND slug = ? AND deleted_at IS NULL', [$siteId, $colSlug]);
        $entry = $col === null ? null : Db::one(
            "SELECT * FROM entries WHERE site_id = ? AND collection_id = ? AND slug = ? AND status = 'published' AND deleted_at IS NULL",
            [$siteId, (string) $col['id'], $entrySlug]
        );
        if ($col === null || $entry === null) {
            self::notFound();
        }
        $pattern = (string) ($col['url_pattern'] ?? '');
        if ($pattern !== '' && str_contains($pattern, '{slug}')) {
            return str_replace('{slug}', rawurlencode($entrySlug), $pattern);
        }
        return $colSlug === 'pages' ? '/p/' . rawurlencode($entrySlug) : '/post/' . rawurlencode($entrySlug);
    }

    private static function notFound(): never
    {
        Res::header('X-Robots-Tag', 'noindex, nofollow, noarchive');
        Res::html(
            '<!doctype html><meta charset="utf-8"><title>404</title>'
            . '<h1>404</h1><p>这个链接不存在或已失效。</p>',
            404
        );
    }

    private static function slugOf(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = ltrim($slug, '/');
        if ($slug === '') {
            throw new HttpError('slug 不能为空', 422);
        }
        if (!preg_match('#^[a-z0-9][a-z0-9_-]{0,63}$#', $slug)) {
            throw new HttpError('slug 只允许小写字母、数字、- 与 _（1-64 位）', 422);
        }
        $head = explode('/', $slug)[0];
        if (in_array($head, self::RESERVED, true)) {
            throw new HttpError('slug 与系统保留路径冲突：' . $head, 422);
        }
        return $slug;
    }

    private static function targetType(string $t): string
    {
        $t = strtolower(trim($t));
        if (!in_array($t, self::TARGETS, true)) {
            throw new HttpError('不支持的目标类型，只能是：' . implode(' / ', self::TARGETS), 422);
        }
        return $t;
    }

    private static function condsJson(mixed $conds): string
    {
        if ($conds === null || $conds === '') {
            return '{"all":[]}';
        }
        if (is_string($conds)) {
            $decoded = json_decode($conds, true);
            if (!is_array($decoded)) {
                throw new HttpError('条件必须是合法的 JSON', 422);
            }
            $conds = $decoded;
        }
        if (!is_array($conds)) {
            throw new HttpError('条件格式不对', 422);
        }
        if ($conds === []) {
            return '{"all":[]}';
        }
        try {
            Conditions::assert($conds);
        } catch (ConditionsException $e) {
            throw new HttpError($e->getMessage(), 422);
        }
        return json_encode($conds, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"all":[]}';
    }

    private static function assertFree(string $siteId, string $slug, string $exceptId = ''): void
    {
        $row = self::bySlug($siteId, $slug);
        if ($row !== null && (string) $row['id'] !== $exceptId) {
            throw new HttpError('该 slug 已经被别的路由占用', 409);
        }
        // 与页面/条目 slug 撞了会让根路径匹配产生歧义，直接拦掉
        $page = Db::one(
            "SELECT e.id FROM entries e JOIN collections c ON c.id = e.collection_id
             WHERE e.site_id = ? AND e.slug = ? AND e.deleted_at IS NULL AND c.slug IN ('pages','posts')",
            [$siteId, $slug]
        );
        if ($page !== null) {
            throw new HttpError('该 slug 与已有页面/文章重复：' . $slug, 409);
        }
    }

    private static function assertTarget(string $siteId, string $type, string $ref): void
    {
        if ($type === 'slot') {
            if (ResponsePool::slot($siteId, $ref) === null) {
                throw new HttpError('绑定的响应槽不存在：' . $ref, 422);
            }
            return;
        }
        if ($type === 'asset') {
            if (Asset::byRef($siteId, $ref) === null) {
                throw new HttpError('绑定的媒体资产不存在：' . $ref, 422);
            }
            return;
        }
        if ($type === 'entry') {
            if (!str_contains(trim($ref, '/'), '/')) {
                throw new HttpError('条目目标请写成 collectionSlug/entrySlug', 422);
            }
            return;
        }
        if ($type === 'redirect') {
            if (!preg_match('#^https?://#i', $ref)) {
                throw new HttpError('跳转目标必须是 http(s) 地址', 422);
            }
            return;
        }
        if ($type === 'html') {
            if (mb_strlen($ref) < 5) {
                throw new HttpError('HTML 内容太短，确认一下是不是贴错了', 422);
            }
        }
    }
}
