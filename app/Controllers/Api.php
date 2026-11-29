<?php
declare(strict_types=1);

/**
 * /api/v1 · REST。给 MCP Gateway（TS）和外部智能体用。
 * 约定：
 *   - 鉴权：Authorization: Bearer <PAT>，PAT 绑定单站点，tenant_id 由 token 决定，不接受请求体指定；
 *   - scope 判定：每个端点声明所需 scope，缺权 403 INSUFFICIENT_SCOPE；
 *   - 写操作统一过 Audit::log，带 before/after diff；
 *   - 错误一律 {code,message,request_id}，不泄漏堆栈。
 */
final class Api
{
    /** 取鉴权上下文，顺带校验 scope（传空表示只校验令牌有效性） */
    private static function auth(?string $scope = null): array
    {
        $tok = Auth::bearer();
        if (!$tok) {
            throw new HttpError('缺少或无效的访问令牌', 401, 'UNAUTHENTICATED');
        }
        if ($scope !== null && $scope !== '') {
            Scope::assert($tok['scopes'], $scope);
        }
        $site = Db::one('SELECT * FROM sites WHERE id = ? AND deleted_at IS NULL', [$tok['site_id']]);
        if (!$site) {
            throw new HttpError('令牌所属站点不存在', 404, 'SITE_NOT_FOUND');
        }
        return ['token' => $tok, 'site' => $site, 'site_id' => (string) $site['id']];
    }

    private static function json(array $data, int $status = 200): void
    {
        Res::json($data, $status);
    }

    /* ---------------- 站点/身份 ---------------- */

    public static function whoami(array $args): void
    {
        // 身份自助接口：只要持有效 PAT 即可自查，不额外要求 scope
        $c = self::auth('');
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$c['token']['user_id']]);
        self::json([
            'user' => Auth::publicUser($user),
            'site' => ['id' => $c['site']['id'], 'slug' => $c['site']['slug'], 'name' => $c['site']['name']],
            'scopes' => $c['token']['scopes'],
        ]);
    }

    public static function siteDescribe(array $args): void
    {
        $c = self::auth('site:read');
        self::json([
            'site' => [
                'id' => $c['site']['id'],
                'slug' => $c['site']['slug'],
                'name' => $c['site']['name'],
                'locale' => $c['site']['locale'],
                'status' => $c['site']['status'],
                'url' => Sites::url($c['site_id']),
                'primary_host' => Sites::primaryHost($c['site_id']),
            ],
            'domains' => Domains::listOf($c['site_id']),
            'collections' => array_map(fn(array $x): array => [
                'id' => $x['id'],
                'slug' => $x['slug'],
                'name' => $x['name'],
                'kind' => $x['kind'],
                'entry_count' => $x['entry_count'] ?? 0,
            ], Collections::listOf($c['site_id'])),
        ]);
    }

    /* ---------------- 内容 ---------------- */

    public static function collections(array $args): void
    {
        $c = self::auth('content:read');
        self::json(['items' => Collections::listOf($c['site_id'])]);
    }

    public static function collectionGet(array $args): void
    {
        $c = self::auth('content:read');
        self::json(['collection' => Collections::get($c['site_id'], (string) $args['slug'])]);
    }

    public static function entries(array $args): void
    {
        $c = self::auth('content:read');
        $collection = Collections::get($c['site_id'], (string) Req::query('collection', 'posts'));
        $page = max(1, (int) Req::query('page', 1));
        $per = min(100, max(1, (int) Req::query('per', 20)));
        $q = (string) Req::query('q', '');
        $res = Entries::adminList($c['site_id'], $collection, $page, $per, $q);
        self::json([
            'items' => array_map([self::class, 'shape'], $res['items']),
            'total' => $res['total'],
            'page' => $page,
            'per' => $per,
        ]);
    }

    public static function entryGet(array $args): void
    {
        $c = self::auth('content:read');
        self::json(['entry' => self::shape(Entries::get($c['site_id'], (string) $args['id']))]);
    }

    public static function entryCreate(array $args): void
    {
        $c = self::auth('content:write');
        $body = Req::body();
        $collection = Collections::get($c['site_id'], (string) ($body['collection'] ?? 'posts'));
        $entry = Entries::create($c['site_id'], $collection, (array) ($body['data'] ?? []), (string) ($body['status'] ?? 'draft'));
        Audit::log('entry.create', $c['site_id'], 'entry', (string) $entry['id'], ['after' => $entry['data'] ?? null]);
        self::json(['entry' => self::shape($entry)], 201);
    }

    public static function entryUpdate(array $args): void
    {
        $c = self::auth('content:write');
        $body = Req::body();
        $before = Entries::get($c['site_id'], (string) $args['id']);
        $collection = Collections::get($c['site_id'], (string) $before['collection_id']);
        $expectedRev = isset($body['rev']) ? (int) $body['rev'] : null;
        $entry = Entries::update(
            $c['site_id'],
            $collection,
            (string) $args['id'],
            (array) ($body['data'] ?? []),
            $expectedRev,
            (bool) ($body['override'] ?? false)
        );
        Audit::log('entry.update', $c['site_id'], 'entry', (string) $entry['id'], [
            'before' => $before['data'] ?? null,
            'after' => $entry['data'] ?? null,
        ]);
        self::json(['entry' => self::shape($entry)]);
    }

    public static function entryPublish(array $args): void
    {
        $c = self::auth('content:write');
        $body = Req::body();
        $entry = Entries::publish($c['site_id'], (string) $args['id'], isset($body['rev']) ? (int) $body['rev'] : null);
        Audit::log('entry.publish', $c['site_id'], 'entry', (string) $entry['id'], ['status' => $entry['status'] ?? null]);
        self::json(['entry' => self::shape($entry)]);
    }

    public static function entryDelete(array $args): void
    {
        $c = self::auth('content:write');
        Entries::trash($c['site_id'], (string) $args['id']);
        Audit::log('entry.delete', $c['site_id'], 'entry', (string) $args['id']);
        self::json(['deleted' => true]);
    }

    /* ---------------- 媒体 ---------------- */

    public static function mediaList(array $args): void
    {
        $c = self::auth('media:read');
        self::json(Media::listOf(
            $c['site_id'],
            max(1, (int) (Req::query('page') ?? 1)),
            min(100, max(1, (int) (Req::query('per') ?? 24)))
        ));
    }

    public static function mediaBegin(array $args): void
    {
        $c = self::auth('media:write');
        $b = Req::body();
        $res = Media::begin(
            $c['site_id'],
            (string) ($b['filename'] ?? 'upload.bin'),
            (string) ($b['mime'] ?? 'application/octet-stream'),
            (int) ($b['size'] ?? 0),
            $b['sha256'] ?? null
        );
        Audit::log('media.begin', $c['site_id'], 'media', (string) ($res['media']['id'] ?? ''));
        self::json($res, 201);
    }

    /** POST /api/media/{id}/chunk · 代理分片（S3 direct 模式不可达时自动回落） */
    public static function mediaChunk(array $args): void
    {
        $c = self::auth('media:write');
        $received = Media::appendChunk($c['site_id'], (string) $args['id']);
        self::json(['received' => $received]);
    }

    public static function mediaComplete(array $args): void
    {
        $c = self::auth('media:write');
        $b = Req::body();
        $res = Media::complete($c['site_id'], (string) $args['id'], $b['sha256'] ?? null);
        Audit::log('media.complete', $c['site_id'], 'media', (string) $args['id']);
        self::json($res);
    }

    public static function mediaTrash(array $args): void
    {
        $c = self::auth('media:write');
        Media::trash($c['site_id'], (string) $args['id']);
        Audit::log('media.delete', $c['site_id'], 'media', (string) $args['id']);
        self::json(['trashed' => true]);
    }

    /* ---------------- 域名 ---------------- */

    public static function domains(array $args): void
    {
        $c = self::auth('site:read');
        self::json(['items' => Domains::listOf($c['site_id'])]);
    }

    public static function domainAdd(array $args): void
    {
        $c = self::auth('domain:write');
        $b = Req::body();
        $d = Domains::add($c['site_id'], (string) ($b['hostname'] ?? ''), (string) ($b['role'] ?? 'alias'));
        Audit::log('domain.add', $c['site_id'], 'domain', (string) $d['id'], ['hostname' => $d['hostname'] ?? null]);
        self::json(['domain' => $d], 201);
    }

    public static function domainVerify(array $args): void
    {
        $c = self::auth('domain:write');
        $d = Domains::verify($c['site_id'], (string) $args['id']);
        self::json(['domain' => $d]);
    }

    /* ---------------- 统计 / 审计 ---------------- */

    public static function analyticsSummary(array $args): void
    {
        $c = self::auth('analytics:read');
        $days = (int) Req::query('days', 30);
        if ($days < 1 || $days > 400) {
            throw new HttpError('days 需在 1-400 之间', 400, 'INVALID_WINDOW');
        }
        self::json([
            'summary' => Analytics::summary($c['site_id'], $days),
            'daily' => Analytics::daily($c['site_id'], $days),
            'top_paths' => Analytics::topPaths($c['site_id'], $days),
            'referrers' => Analytics::referrers($c['site_id'], $days),
            'devices' => Analytics::devices($c['site_id'], $days),
        ]);
    }

    public static function auditLogs(array $args): void
    {
        $c = self::auth('admin');
        $rows = Db::all(
            'SELECT * FROM audit_logs WHERE site_id = ? ORDER BY ts DESC LIMIT ?',
            [$c['site_id'], min(200, max(1, (int) Req::query('limit', 50)))]
        );
        self::json(['items' => $rows]);
    }

    /** 对外输出统一裁掉内部字段 */
    private static function shape(array $e): array
    {
        return [
            'id' => $e['id'],
            'collection_id' => $e['collection_id'] ?? null,
            'slug' => $e['slug'],
            'status' => $e['status'],
            'rev' => (int) ($e['rev'] ?? 0),
            'data' => $e['data'] ?? (json_decode($e['data_json'] ?? '{}', true) ?: []),
            'draft' => $e['draft'] ?? (json_decode($e['draft_json'] ?? '{}', true) ?: []),
            'has_pending_changes' => (bool) ($e['has_pending_changes'] ?? false),
            'published_at' => $e['published_at'] ?? null,
            'created_at' => $e['created_at'] ?? null,
            'updated_at' => $e['updated_at'] ?? null,
        ];
    }
}
