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

    /* ---------------- 报告 / 文档（reports） ---------------- */

    public static function reportCreate(array $args): void
    {
        $c = self::auth('reports:write');
        $sid = (string) $c['site_id'];
        $b = Req::body();
        $title = trim((string) ($b['title'] ?? ''));
        $content = (string) ($b['content'] ?? ($b['content_md'] ?? ''));
        if (trim($content) === '' && isset($_FILES['file']['tmp_name']) && is_uploaded_file((string) $_FILES['file']['tmp_name'])) {
            $content = (string) file_get_contents((string) $_FILES['file']['tmp_name']);
        }
        if (trim($content) === '') {
            throw new HttpError('缺少内容（content 或 file）', 422, 'VALIDATION');
        }
        if (strlen($content) > 2 * 1024 * 1024) {
            throw new HttpError('内容超大（>2MB）', 422, 'TOO_LARGE');
        }
        $slug = Str::slug(trim((string) ($b['slug'] ?? '')) !== '' ? (string) $b['slug'] : ($title !== '' ? $title : ('report-' . date('Ymd-His'))));
        if ($slug === '') {
            $slug = 'report-' . date('Ymd-His');
        }
        $now = Str::now();
        $sha = hash('sha256', $content);
        $size = strlen($content);
        $row = Db::one('SELECT id FROM reports WHERE site_id = ? AND slug = ?', [$sid, $slug]);
        if ($row) {
            $id = (string) $row['id'];
            Db::update('reports', [
                'title' => $title !== '' ? $title : $slug,
                'content_md' => $content, 'size' => $size, 'sha256' => $sha, 'updated_at' => $now,
            ], 'id = :id', ['id' => $id]);
            $status = 200;
        } else {
            $id = Str::shortuuid();
            Db::insert('reports', [
                'id' => $id, 'site_id' => $sid, 'title' => $title !== '' ? $title : $slug,
                'slug' => $slug, 'content_md' => $content, 'size' => $size, 'sha256' => $sha,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $status = 201;
        }
        Audit::log('report.save', $sid, 'report', $id, ['slug' => $slug, 'size' => $size]);
        self::json(['ok' => true, 'report' => [
            'id' => $id, 'slug' => $slug, 'title' => $title !== '' ? $title : $slug,
            'size' => $size, 'sha256' => $sha,
        ]], $status);
    }

    public static function reportsList(array $args): void
    {
        $c = self::auth('reports:read');
        $sid = (string) $c['site_id'];
        $limit = (int) (Req::query('limit') ?? 20);
        $offset = (int) (Req::query('offset') ?? 0);
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $total = (int) Db::val('SELECT COUNT(*) FROM reports WHERE site_id = ?', [$sid]);
        $rows = Db::all(
            'SELECT id,slug,title,size,created_at,updated_at FROM reports WHERE site_id = ? ORDER BY created_at DESC LIMIT ? OFFSET ?',
            [$sid, $limit, $offset]
        );
        self::json(['total' => $total, 'items' => $rows]);
    }

    public static function reportGet(array $args): void
    {
        $c = self::auth('reports:read');
        $slug = (string) ($args['slug'] ?? '');
        $r = Db::one('SELECT * FROM reports WHERE site_id = ? AND slug = ?', [$c['site_id'], $slug]);
        if (!$r) {
            throw new HttpError('报告不存在', 404, 'NOT_FOUND');
        }
        if ((string) (Req::query('format') ?? '') === 'json') {
            self::json(['report' => [
                'id' => $r['id'], 'slug' => $r['slug'], 'title' => $r['title'],
                'content' => $r['content_md'], 'size' => (int) $r['size'],
                'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            ]]);
        }
        Res::securityHeaders();
        Res::header('Content-Type', 'text/markdown; charset=utf-8');
        if ((string) (Req::query('download') ?? '') === '1') {
            Res::header('Content-Disposition', 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $r['slug']) . '.md"');
        }
        echo (string) $r['content_md'];
        exit;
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

    /* ---------------- 系统（SaaS 纳管探测） ---------------- */

    /**
     * GET /api/v1/system/info
     * 机器/实例级只读探测，给外部 Agent 判断「这台机器上的站点服务是否健康、数据量多大、有没有备份」。
     * 只读：不写库、不落文件。scope 要求 admin。
     */
    public static function systemInfo(array $args): void
    {
        self::auth('admin');

        $dbPath = self::dbPath();
        $dataDir = Update::dataDir();

        $dbOk = false;
        try {
            $dbOk = (int) Db::val('SELECT 1') === 1;
        } catch (Throwable $e) {
            $dbOk = false;
        }

        // 数据库实际占用：主库 + WAL + SHM（WAL 模式下未 checkpoint 的数据也在里面）
        $dbBytes = 0;
        foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $file) {
            if (is_file($file)) {
                $dbBytes += (int) @filesize($file);
            }
        }

        $free = @disk_free_space($dataDir);
        if ($free === false) {
            $free = @disk_free_space(Update::root());
        }

        self::json([
            'version' => Update::current(),
            'php_version' => PHP_VERSION,
            'site_count' => (int) Db::val('SELECT COUNT(*) FROM sites WHERE deleted_at IS NULL'),
            'user_count' => (int) Db::val("SELECT COUNT(*) FROM users WHERE status = 'active'"),
            'media_count' => (int) Db::val("SELECT COUNT(*) FROM media WHERE status = 'ready'"),
            'media_bytes' => (int) Db::val("SELECT COALESCE(SUM(size), 0) FROM media WHERE status = 'ready'"),
            'db_size_bytes' => $dbBytes,
            'disk_free_bytes' => $free === false ? 0 : (int) $free,
            'last_backup_at' => self::lastBackupAt(),
            'health' => [
                'db_ok' => $dbOk,
                'data_writable' => is_dir($dataDir) && is_writable($dataDir),
            ],
            'server_time' => Str::now(),
        ]);
    }

    /** 数据库文件绝对路径，解析规则与 public/index.php 一致 */
    private static function dbPath(): string
    {
        $dbPath = (string) (Env::get('DB_PATH') ?: 'data/app.sqlite');
        if (!str_starts_with($dbPath, '/') && preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath) !== 1) {
            $dbPath = Update::root() . '/' . ltrim($dbPath, './');
        }
        return $dbPath;
    }

    /**
     * 最近一次数据库备份时间（ISO 8601），从未备份返回 null。
     * 优先读 bin/backup.php 落库的 settings 记录；读不到则回退扫描备份目录里最新的 db-*.sqlite。
     */
    private static function lastBackupAt(): ?string
    {
        try {
            $raw = Db::val("SELECT value_json FROM settings WHERE site_id = '0' AND key = 'system.last_backup_at'");
            if (is_string($raw) && $raw !== '' && $raw !== 'null') {
                $value = json_decode($raw, true);
                $at = null;
                if (is_string($value) && $value !== '') {
                    $at = @filemtime($value);
                }
                if (is_int($at) && $at > 0) {
                    return date('c', $at);
                }
            }
        } catch (Throwable $e) {
            // settings 表缺失等异常：走下面的目录扫描兜底
        }

        $latest = 0;
        foreach (glob(Update::backupDir() . '/db-*.sqlite') ?: [] as $file) {
            $ts = (int) @filemtime($file);
            if ($ts > $latest) {
                $latest = $ts;
            }
        }
        return $latest > 0 ? date('c', $latest) : null;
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
        $locale = trim((string) (Req::query('locale') ?? ''));
        self::json(Media::listOf(
            $c['site_id'],
            max(1, (int) (Req::query('page') ?? 1)),
            min(100, max(1, (int) (Req::query('per') ?? 24))),
            $locale !== '' ? $locale : null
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
            $b['sha256'] ?? null,
            trim((string) ($b['locale'] ?? '')) !== '' ? trim((string) $b['locale']) : null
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

    /* ---------------- 商城（shop） ---------------- */

    /** GET /api/v1/shop/products — 商品列表（site:read） */
    public static function shopProducts(array $args): void
    {
        $c = self::auth('site:read');
        $sid = (string) $c['site_id'];
        $only = !empty(Req::query('enabled_only')) || (string) Req::query('enabled') === '1';
        $q = trim((string) Req::query('q'));
        $tag = trim((string) Req::query('tag'));
        $vendor = trim((string) Req::query('vendor'));
        $type = trim((string) Req::query('type'));
        $sort = trim((string) Req::query('sort'));
        $rows = Shop::list($sid, false, $only, '', [
            'tag' => $tag, 'vendor' => $vendor, 'type' => $type, 'q' => $q,
            'sort' => $sort !== '' ? $sort : 'default',
        ]);
        self::json([
            'site_id' => $sid,
            'count' => count($rows),
            'products' => array_map([self::class, 'shapeShopProduct'], $rows),
        ]);
    }

    /** GET /api/v1/shop/products/{id} — 商品详情（id 或 slug） */
    public static function shopProduct(array $args): void
    {
        $c = self::auth('site:read');
        $sid = (string) $c['site_id'];
        $key = trim((string) $args['id']);
        $p = Shop::get($sid, $key) ?: Shop::bySlug($sid, $key, false);
        if (!$p) {
            throw new HttpError('商品不存在', 404, 'SHOP_NOT_FOUND');
        }
        self::json(['product' => self::shapeShopProduct($p)]);
    }

    /** GET /api/v1/shop/orders — 订单列表（site:read） */
    public static function shopOrders(array $args): void
    {
        $c = self::auth('site:read');
        $sid = (string) $c['site_id'];
        $status = trim((string) Req::query('status'));
        $allowed = ['pending', 'paid', 'shipped', 'cancelled', 'refunded'];
        if ($status !== '' && !in_array($status, $allowed, true)) {
            throw new HttpError('status 需为 pending/paid/shipped/cancelled/refunded', 422, 'VALIDATION');
        }
        $limit = Req::query('limit') !== null ? max(1, min(200, (int) Req::query('limit'))) : 50;
        $orders = Shop::orders($sid, $status, $limit);
        self::json([
            'site_id' => $sid,
            'count' => count($orders),
            'orders' => array_map([self::class, 'shapeShopOrder'], $orders),
        ]);
    }

    /** GET /api/v1/shop/orders/{id} — 订单详情（id 或订单号） */
    public static function shopOrder(array $args): void
    {
        $c = self::auth('site:read');
        $sid = (string) $c['site_id'];
        $o = Shop::order($sid, trim((string) $args['id']));
        if (!$o) {
            throw new HttpError('订单不存在', 404, 'SHOP_ORDER_NOT_FOUND');
        }
        self::json(['order' => self::shapeShopOrder($o)]);
    }

    /** GET /api/v1/shop/orders/lookup?order_no=&email= — 游客订单查询（订单号+邮箱校验） */
    public static function shopOrderLookup(array $args): void
    {
        $c = self::auth('site:read');
        $sid = (string) $c['site_id'];
        $no = trim((string) Req::query('order_no'));
        $email = strtolower(trim((string) Req::query('email')));
        if ($no === '' || $email === '') {
            throw new HttpError('需 order_no 与 email', 422, 'VALIDATION');
        }
        $o = Shop::orderLookup($sid, $no, $email);
        if (!$o) {
            throw new HttpError('订单不存在或邮箱不匹配', 404, 'SHOP_ORDER_NOT_FOUND');
        }
        self::json(['order' => self::shapeShopOrder($o)]);
    }

    /** POST /api/v1/shop/cart — 新建/加购（无状态车）（site:write） */
    public static function shopCartAdd(array $args): void
    {
        $c = self::auth('site:write');
        $sid = (string) $c['site_id'];
        $b = Req::body();
        $cartId = trim((string) ($b['cart_id'] ?? ''));
        $productId = trim((string) ($b['product_id'] ?? ''));
        $variantId = trim((string) ($b['variant_id'] ?? ''));
        $qty = array_key_exists('qty', $b) ? (int) $b['qty'] : 1;
        if ($productId === '') {
            throw new HttpError('缺少 product_id', 422, 'VALIDATION');
        }
        $cart = Shop::apiCartAdd($sid, $cartId, $productId, $qty, $variantId);
        Audit::log('shop.cart_add', $sid, 'shop_cart', $cart['id'], ['product_id' => $productId, 'qty' => $qty]);
        self::json(['cart' => self::shapeShopCart($cart)], 200);
    }

    /** POST /api/v1/shop/checkout — 下单（site:write） */
    public static function shopCheckout(array $args): void
    {
        $c = self::auth('site:write');
        $sid = (string) $c['site_id'];
        $b = Req::body();
        $cartId = trim((string) ($b['cart_id'] ?? ''));
        $order = Shop::apiCheckout($sid, $cartId, $b);
        Audit::log('shop.checkout', $sid, 'shop_order', (string) $order['id'], ['order_no' => $order['order_no'] ?? null, 'total_cents' => $order['total_cents'] ?? 0]);
        self::json(['order' => self::shapeShopOrder($order)], 201);
    }

    private static function shapeShopProduct(array $p): array
    {
        return [
            'id' => (string) ($p['id'] ?? ''),
            'slug' => (string) ($p['slug'] ?? ''),
            'name' => (string) ($p['name'] ?? ''),
            'summary' => (string) ($p['summary'] ?? ''),
            'price_cents' => (int) ($p['price_cents'] ?? 0),
            'currency' => (string) ($p['currency'] ?? 'CNY'),
            'sku' => (string) ($p['sku'] ?? ''),
            'stock' => (int) ($p['stock'] ?? -1),
            'enabled' => (bool) ($p['enabled'] ?? true),
            'tags' => Shop::tags($p),
            'category_id' => (string) ($p['category_id'] ?? ''),
            'product_type' => (string) ($p['product_type'] ?? ''),
            'vendor' => (string) ($p['vendor'] ?? ''),
            'attrs' => json_decode((string) ($p['attrs_json'] ?? '{}'), true) ?: [],
        ];
    }

    private static function shapeShopCart(array $cart): array
    {
        return [
            'id' => (string) ($cart['id'] ?? ''),
            'count' => (int) ($cart['count'] ?? 0),
            'total_cents' => (int) ($cart['total_cents'] ?? 0),
            'currency' => (string) ($cart['currency'] ?? 'CNY'),
            'lines' => $cart['lines'] ?? [],
        ];
    }

    private static function shapeShopOrder(array $o): array
    {
        $items = [];
        foreach ((array) ($o['items'] ?? []) as $it) {
            $items[] = [
                'product_id' => (string) ($it['product_id'] ?? ''),
                'product_name' => (string) ($it['product_name'] ?? ''),
                'sku' => (string) ($it['sku'] ?? ''),
                'unit_price_cents' => (int) ($it['unit_price_cents'] ?? 0),
                'qty' => (int) ($it['qty'] ?? 1),
                'line_total_cents' => (int) ($it['line_total_cents'] ?? 0),
            ];
        }
        return [
            'id' => (string) ($o['id'] ?? ''),
            'order_no' => (string) ($o['order_no'] ?? ''),
            'status' => (string) ($o['status'] ?? 'pending'),
            'buyer_name' => (string) ($o['buyer_name'] ?? ''),
            'buyer_email' => (string) ($o['buyer_email'] ?? ''),
            'ship_province' => (string) ($o['ship_province'] ?? ''),
            'ship_country' => (string) ($o['ship_country'] ?? ''),
            'ship_city' => (string) ($o['ship_city'] ?? ''),
            'ship_address' => (string) ($o['ship_address'] ?? ''),
            'items_total_cents' => (int) ($o['items_total_cents'] ?? 0),
            'discount_cents' => (int) ($o['discount_cents'] ?? 0),
            'shipping_cents' => (int) ($o['shipping_cents'] ?? 0),
            'tax_cents' => (int) ($o['tax_cents'] ?? 0),
            'total_cents' => (int) ($o['total_cents'] ?? 0),
            'coupon_code' => (string) ($o['coupon_code'] ?? ''),
            'gift_card_code' => (string) ($o['gift_card_code'] ?? ''),
            'items' => $items,
            'created_at' => (string) ($o['created_at'] ?? ''),
        ];
    }
}
