<?php
declare(strict_types=1);

/* ============================================================
 * 渔夫建站 - Support layer
 * 零第三方依赖：配置、DB、请求响应、路由、日志、限流、审计、统计
 * ============================================================ */

final class Env
{
    private static array $vars = [];

    public static function load(string $file): void
    {
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                if (str_contains($line, '=')) {
                    [$k, $v] = explode('=', $line, 2);
                    $v = trim($v);
                    if (strlen($v) > 1 && ($v[0] === '"' || $v[0] === "'")) {
                        $v = substr($v, 1, -1);
                    }
                    self::$vars[trim($k)] = $v;
                }
            }
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        if (isset(self::$vars[$key])) {
            return self::$vars[$key];
        }
        $v = getenv($key);
        return ($v === false || $v === '') ? $default : $v;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        if ($v === null) {
            return $default;
        }
        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    /** 实例标识（APP_ID，trim；空表示未设，老实例兼容） */
    public static function appId(): string
    {
        return trim((string) (self::get('APP_ID') ?? ''));
    }

    /**
     * DB 路径派生：显式 DB_PATH 优先；否则 APP_ID → data/{APP_ID}/app.sqlite；空 → data/app.sqlite。
     * 单机多应用部署靠 APP_ID 隔离数据目录，多实例互不覆盖。
     */
    public static function dbPath(): string
    {
        $explicit = trim((string) (self::get('DB_PATH') ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $id = self::appId();
        return $id !== '' ? "data/{$id}/app.sqlite" : 'data/app.sqlite';
    }
}

final class Db
{
    private static ?PDO $pdo = null;

    public static function init(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // WAL + busy_timeout：SQLite 多读单写的底线配置
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        self::$pdo = $pdo;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            throw new RuntimeException('Db not initialised');
        }
        return self::$pdo;
    }

    public static function q(string $sql, array $args = []): PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function one(string $sql, array $args = []): ?array
    {
        $row = self::q($sql, $args)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $args = []): array
    {
        return self::q($sql, $args)->fetchAll();
    }

    public static function val(string $sql, array $args = []): mixed
    {
        $v = self::q($sql, $args)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** 表列缓存：insert/update 用它决定是否自动补时间戳 */
    private static array $columns = [];

    public static function columns(string $table): array
    {
        if (!isset(self::$columns[$table])) {
            $rows = self::all('PRAGMA table_info(' . $table . ')');
            self::$columns[$table] = array_map(static fn(array $r): string => (string) $r['name'], $rows);
        }
        return self::$columns[$table];
    }

    public static function insert(string $table, array $row): void
    {
        $cols = self::columns($table);
        if (in_array('created_at', $cols, true) && !array_key_exists('created_at', $row)) {
            $row['created_at'] = Str::now();
        }
        if (in_array('updated_at', $cols, true) && !array_key_exists('updated_at', $row)) {
            $row['updated_at'] = Str::now();
        }
        $keys = array_keys($row);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $keys) . ') VALUES ('
            . implode(',', array_map(fn($c) => ':' . $c, $keys)) . ')';
        self::q($sql, $row);
    }

    public static function update(string $table, array $row, string $where, array $args): void
    {
        $cols = self::columns($table);
        if (in_array('updated_at', $cols, true) && !array_key_exists('updated_at', $row)) {
            $row['updated_at'] = Str::now();
        }
        $sets = implode(',', array_map(fn($c) => $c . ' = :' . $c, array_keys($row)));
        self::q("UPDATE {$table} SET {$sets} WHERE {$where}", array_merge($row, $args));
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}

final class Str
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    /** shortuuid 字母表：base57，去掉易混字符 0 O I l */
    private const SHORT_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /** ULID：单调、可按时间排序的主键 */
    /** shortuuid 主键：base57（去易混字符），22 字符，约 128-bit 随机，URL 安全 */
    public static function shortuuid(): string
    {
        $out = '';
        for ($i = 0; $i < 22; $i++) {
            $out .= self::SHORT_ALPHABET[random_int(0, 56)];
        }
        return $out;
    }

    /** ULID 兼容别名：现返回 shortuuid，保证存量调用方行为一致 */
    public static function ulid(): string
    {
        return self::shortuuid();
    }

    /**
     * URL slug：一律 ASCII，避免中文/编码造成路由与唯一性歧义。
     * 有 intl 时先做 Any-Latin 转写（中文→拼音），再收敛到 [a-z0-9-]。
     */
    /** 按站点规则生成 slug：分隔符、是否小写、最大长度；中文经 Transliterator 转写 */
    public static function slugOf(string $s, string $sep = '-', bool $lower = true, int $max = 80, string $fallbackPrefix = 'item'): string
    {
        $sep = $sep === '_' ? '_' : '-';
        $s = trim($s);
        if ($s !== '' && class_exists('Transliterator')) {
            $t = \Transliterator::create('Any-Latin; Latin-ASCII');
            if ($t) {
                $s = (string) $t->transliterate($s);
            }
        }
        if ($lower) {
            $s = mb_strtolower($s);
        }
        $s = preg_replace('/[^A-Za-z0-9]+/u', $sep, $s) ?? '';
        $s = trim($s, $sep);
        $s = preg_replace('/' . preg_quote($sep, '/') . '{2,}/', $sep, $s) ?? '';
        if ($max > 0 && mb_strlen($s) > $max) {
            $s = rtrim(mb_substr($s, 0, $max), $sep);
        }
        if ($s === '') {
            $s = $fallbackPrefix . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }
        return $s;
    }

    public static function slug(string $s, string $fallbackPrefix = 'item'): string
    {
        $s = trim($s);
        if ($s !== '' && class_exists('Transliterator')) {
            $t = \Transliterator::create('Any-Latin; Latin-ASCII');
            if ($t) {
                $s = (string) $t->transliterate($s);
            }
        }
        $s = mb_strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/u', '-', $s) ?? '';
        $s = trim($s, '-');
        $s = preg_replace('/-{2,}/', '-', $s) ?? '';
        if ($s === '') {
            $s = $fallbackPrefix . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
        }
        return mb_substr($s, 0, 80);
    }

    public static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    public static function day(): string
    {
        return gmdate('Y-m-d');
    }

    public static function rand(int $bytes = 16): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function h(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * 静态资源 URL，附带文件修改时间作为版本号。
     * 用于绕过 Cloudflare / 浏览器对 /assets/* 的长缓存，发版后立即生效。
     */
    public static function asset(string $path): string
    {
        $file = dirname(__DIR__) . '/public' . $path;
        $ver = is_file($file) ? (string) filemtime($file) : '1';
        return $path . '?v=' . $ver;
    }
}

final class Req
{
    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function path(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $p = parse_url($uri, PHP_URL_PATH) ?: '/';
        // 支持部署在子路径
        $base = Env::get('BASE_PATH', '');
        if ($base && str_starts_with($p, $base)) {
            $p = substr($p, strlen($base)) ?: '/';
        }
        return '/' . trim($p, '/');
    }

    /** 请求头缓存：php -S / FPM 下 Authorization 不一定进 $_SERVER，用 getallheaders 兜底 */
    private static ?array $inHeaders = null;

    private static function inHeaders(): array
    {
        if (self::$inHeaders === null) {
            $h = [];
            if (function_exists('getallheaders')) {
                foreach ((array) getallheaders() as $k => $v) {
                    $h[strtolower((string) $k)] = (string) $v;
                }
            }
            if (!isset($h['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
                $h['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
            }
            self::$inHeaders = $h;
        }
        return self::$inHeaders;
    }

    public static function header(string $name): ?string
    {
        $lower = strtolower($name);
        $viaAll = self::inHeaders()[$lower] ?? null;
        if ($viaAll !== null && $viaAll !== '') {
            return $viaAll;
        }
        $key = 'HTTP_' . str_replace('-', '_', strtoupper($name));
        if (isset($_SERVER[$key])) {
            return (string) $_SERVER[$key];
        }
        return match ($lower) {
            'content-type' => isset($_SERVER['CONTENT_TYPE']) ? (string) $_SERVER['CONTENT_TYPE'] : null,
            'content-length' => isset($_SERVER['CONTENT_LENGTH']) ? (string) $_SERVER['CONTENT_LENGTH'] : null,
            default => null,
        };
    }

    /** 只信任 proxy 转发的 X-Forwarded-For；直连时用 REMOTE_ADDR */
    public static function ip(): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (self::header('x-internal-token') !== null && self::header('x-forwarded-for')) {
            $parts = explode(',', (string) self::header('x-forwarded-for'));
            return trim($parts[0]);
        }
        return $remote;
    }

    public static function ipHash(): string
    {
        // 日志与统计都不落原始 IP；盐每日轮换，兼顾 UV 计算与不可回溯
        $salt = Env::get('IP_SALT', 'alaikis-default-salt');
        return substr(hash('sha256', self::ip() . '|' . $salt . '|' . gmdate('Y-m-d')), 0, 32);
    }

    public static function sessionHash(): string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $salt = Env::get('IP_SALT', 'alaikis-default-salt');
        return substr(hash('sha256', self::ipHash() . '|' . $ua . '|' . $salt), 0, 32);
    }

    public static function body(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $ctype = strtolower((string) self::header('content-type'));
        if (str_contains($ctype, 'application/json')) {
            $raw = file_get_contents('php://input') ?: '';
            $d = json_decode($raw, true);
            $cache = is_array($d) ? $d : [];
        } else {
            $cache = $_POST;
        }
        return $cache;
    }

    public static function input(string $key, mixed $default = null): mixed
    {
        $b = self::body();
        return $b[$key] ?? $_GET[$key] ?? $default;
    }

    public static function query(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }

    public static function cookie(string $name): ?string
    {
        return $_COOKIE[$name] ?? null;
    }

    public static function requestId(): string
    {
        static $id = null;
        if ($id === null) {
            $id = self::header('x-request-id') ?: Str::rand(8);
        }
        return $id;
    }
}

final class Res
{
    public static function header(string $k, string $v): void
    {
        header($k . ': ' . $v);
    }

    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('X-Request-Id: ' . Req::requestId());
        // 不在任何响应里透出后端实现与内部地址
        header_remove('X-Powered-By');
        header_remove('Server');
    }

    public static function json(mixed $data, int $status = 200): never
    {
        self::securityHeaders();
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function err(string $code, string $message, int $status = 400, array $extra = []): never
    {
        self::json(array_merge([
            'code' => $code,
            'message' => $message,
            'request_id' => Req::requestId(),
        ], $extra), $status);
    }

    public static function html(string $html, int $status = 200): never
    {
        self::securityHeaders();
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        exit;
    }

    public static function redirect(string $to, int $status = 303): never
    {
        self::securityHeaders();
        http_response_code($status);
        header('Location: ' . $to);
        exit;
    }

    public static function noContent(): never
    {
        http_response_code(204);
        exit;
    }

    public static function stream(string $path, string $mime, int $size): never
    {
        self::securityHeaders();
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . $size);
        header('Cache-Control: public, max-age=86400');
        header('Accept-Ranges: bytes');
        readfile($path);
        exit;
    }
}

final class Router
{
    /** @var array<int, array{method:string, pattern:string, handler:callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = ['method' => strtoupper($method), 'pattern' => $pattern, 'handler' => $handler];
    }

    public function get(string $p, callable $h): void { $this->add('GET', $p, $h); }
    public function post(string $p, callable $h): void { $this->add('POST', $p, $h); }
    public function put(string $p, callable $h): void { $this->add('PUT', $p, $h); }
    public function patch(string $p, callable $h): void { $this->add('PATCH', $p, $h); }
    public function delete(string $p, callable $h): void { $this->add('DELETE', $p, $h); }

    public function dispatch(string $method, string $path): void
    {
        $allowed = [];
        foreach ($this->routes as $r) {
            $regex = '#^' . preg_replace('#\{([a-zA-Z_]+)\}#', '(?P<$1>[^/]+)', $r['pattern']) . '$#u';
            if (preg_match($regex, $path, $m)) {
                if ($r['method'] !== $method) {
                    $allowed[] = $r['method'];
                    continue;
                }
                $args = [];
                foreach ($m as $k => $v) {
                    if (!is_int($k)) {
                        $args[$k] = $v;
                    }
                }
                try {
                    ($r['handler'])($args);
                } catch (HttpError $e) {
                    Res::err($e->errorCode, $e->getMessage(), $e->status);
                } catch (Throwable $e) {
                    Log::error('unhandled', [
                        'error' => $e->getMessage(),
                        'file' => $e->getFile() . ':' . $e->getLine(),
                        'path' => $path,
                    ]);
                    // 对外只给 request_id，绝不吐栈
                    Res::err('INTERNAL_ERROR', '服务器内部错误', 500);
                }
                return;
            }
        }
        if ($allowed) {
            Res::err('METHOD_NOT_ALLOWED', '方法不允许', 405, ['allowed' => array_values(array_unique($allowed))]);
        }
        if (str_starts_with($path, '/api/') || $path === '/mcp') {
            Res::err('NOT_FOUND', '接口不存在', 404);
        }
        Res::html(Views::render('error', ['code' => 404, 'message' => '页面不存在']), 404);
    }
}

final class HttpError extends RuntimeException
{
    public function __construct(string $message, public int $status = 400, public string $errorCode = 'BAD_REQUEST')
    {
        parent::__construct($message);
    }
}

final class Log
{
    public static function write(string $channel, string $level, array $ctx): void
    {
        $dir = Env::get('LOG_DIR', APP_ROOT . '/data/logs');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = $dir . '/' . $channel . '-' . gmdate('Y-m-d') . '.jsonl';
        $line = json_encode([
            'ts' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'level' => $level,
            'channel' => $channel,
            'request_id' => Req::requestId(),
            'ctx' => $ctx,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        // 100MB 轮转
        if (is_file($file) && filesize($file) > 100 * 1024 * 1024) {
            rename($file, $file . '.' . time());
        }
        file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    public static function info(string $msg, array $ctx = []): void { self::write('app', 'info', ['msg' => $msg] + $ctx); }
    public static function warn(string $msg, array $ctx = []): void { self::write('app', 'warn', ['msg' => $msg] + $ctx); }
    public static function error(string $msg, array $ctx = []): void { self::write('app', 'error', ['msg' => $msg] + $ctx); }

    public static function access(string $method, string $path, int $status, int $ms): void
    {
        self::write('access', 'info', [
            'method' => $method, 'path' => $path, 'status' => $status,
            'ms' => $ms, 'ip_hash' => Req::ipHash(),
        ]);
    }
}

final class Audit
{
    public static function log(string $action, ?string $siteId, ?string $targetType, ?string $targetId, ?array $diff = null, string $result = 'ok'): void
    {
        Db::insert('audit_logs', [
            'id' => Str::shortuuid(),
            'ts' => Str::now(),
            'request_id' => Req::requestId(),
            'site_id' => $siteId,
            'actor_id' => Auth::id(),
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'diff_json' => $diff === null ? null : json_encode($diff, JSON_UNESCAPED_UNICODE),
            'ip_hash' => Req::ipHash(),
            'result' => $result,
        ]);
    }
}

final class Rate
{
    /** 固定窗口限流：bucket 形如 register:<ip_hash> */
    public static function hit(string $bucket, int $limit, int $windowSeconds): bool
    {
        $window = gmdate('Y-m-d\TH:i:s', (int) (floor(time() / $windowSeconds) * $windowSeconds));
        Db::q(
            'INSERT INTO rate_limits(bucket, window_start, count) VALUES(?,?,1)
             ON CONFLICT(bucket, window_start) DO UPDATE SET count = count + 1',
            [$bucket, $window]
        );
        $n = (int) Db::val('SELECT count FROM rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $window]);
        return $n <= $limit;
    }

    public static function assert(string $bucket, int $limit, int $windowSeconds, string $message = '操作过于频繁，请稍后再试'): void
    {
        if (!self::hit($bucket, $limit, $windowSeconds)) {
            throw new HttpError($message, 429, 'RATE_LIMITED');
        }
    }
}

final class Analytics
{
    /** 明细保留 30 天 / 汇总 400 天，这里的窗口只读汇总表，查询成本恒定 */
    public static function summary(string $siteId, int $days = 30): array
    {
        $from = self::fromDay($days);
        $row = Db::one(
            'SELECT COALESCE(SUM(pv),0) AS pv FROM analytics_daily WHERE site_id = ? AND day >= ?',
            [$siteId, $from]
        );
        // UV 走会话表按天去重：同一访客当天看十个页面仍然只算一个人
        $uv = Db::one(
            'SELECT COUNT(*) AS uv FROM analytics_sessions WHERE site_id = ? AND day >= ?',
            [$siteId, $from]
        );
        return ['pv' => (int) ($row['pv'] ?? 0), 'uv' => (int) ($uv['uv'] ?? 0), 'days' => $days, 'from' => $from];
    }

    public static function daily(string $siteId, int $days = 30): array
    {
        $from = self::fromDay($days);
        return Db::all(
            'SELECT d.day AS day, d.pv AS pv, COALESCE(s.uv, 0) AS uv FROM
                (SELECT day, SUM(pv) AS pv FROM analytics_daily WHERE site_id = ? AND day >= ? GROUP BY day) d
             LEFT JOIN
                (SELECT day, COUNT(*) AS uv FROM analytics_sessions WHERE site_id = ? AND day >= ? GROUP BY day) s
             ON s.day = d.day
             ORDER BY d.day ASC',
            [$siteId, $from, $siteId, $from]
        );
    }

    public static function topPaths(string $siteId, int $days = 30, int $limit = 10): array
    {
        return Db::all(
            'SELECT path, SUM(pv) AS pv, SUM(uv) AS uv FROM analytics_daily
             WHERE site_id = ? AND day >= ? GROUP BY path ORDER BY pv DESC LIMIT ?',
            [$siteId, self::fromDay($days), $limit]
        );
    }

    public static function referrers(string $siteId, int $days = 30, int $limit = 8): array
    {
        return Db::all(
            'SELECT referrer_host, COUNT(*) AS pv FROM analytics_events
             WHERE site_id = ? AND day >= ? AND is_bot = 0 GROUP BY referrer_host ORDER BY pv DESC LIMIT ?',
            [$siteId, self::fromDay($days), $limit]
        );
    }

    public static function devices(string $siteId, int $days = 30): array
    {
        return Db::all(
            'SELECT device, COUNT(*) AS pv FROM analytics_events
             WHERE site_id = ? AND day >= ? AND is_bot = 0 GROUP BY device ORDER BY pv DESC',
            [$siteId, self::fromDay($days)]
        );
    }

    public static function today(string $siteId): array
    {
        $row = Db::one(
            'SELECT COALESCE(SUM(pv),0) AS pv, COALESCE(SUM(uv),0) AS uv FROM analytics_daily WHERE site_id = ? AND day = ?',
            [$siteId, Str::day()]
        );
        return ['pv' => (int) ($row['pv'] ?? 0), 'uv' => (int) ($row['uv'] ?? 0)];
    }

    /**
     * 最近 N 条访问事件明细（含 IP 摘要 / 浏览器 / 国家 / 广告审核平台信息）。
     * IP 不存明文，只存 session_hash（SHA256 摘要前 12 位）。
     */
    public static function recentEvents(string $siteId, int $limit = 50, int $days = 7): array
    {
        $from = self::fromDay(max(1, min(400, $days)));
        $limit = max(1, min(200, $limit));
        return Db::all(
            'SELECT ts, path, status, country, region, device, browser, os,
                    referrer_host, utm_source, is_bot, session_hash,
                    bot_kind, bot_platform, bot_score, crawl_kind, official_crawler
               FROM analytics_events WHERE site_id = ? AND day >= ? ORDER BY ts DESC LIMIT ?',
            [$siteId, $from, $limit]
        );
    }

    /**
     * 访问事件明细：按国家 / 浏览器 / OS / 设备 / 广告平台聚合统计。
     * 与 crawlerStats 互补：crawlerStats 按平台聚合次数，这里逐条看明细。
     */
    public static function eventBreakdown(string $siteId, int $days = 7): array
    {
        $from = self::fromDay(max(1, min(400, $days)));
        $countries = Db::all(
            'SELECT country, COUNT(*) AS n FROM analytics_events
              WHERE site_id = ? AND day >= ? AND is_bot = 0 GROUP BY country ORDER BY n DESC LIMIT 10',
            [$siteId, $from]
        );
        $browsers = Db::all(
            'SELECT browser, os, device, COUNT(*) AS n FROM analytics_events
              WHERE site_id = ? AND day >= ? AND is_bot = 0 GROUP BY browser, os, device ORDER BY n DESC LIMIT 10',
            [$siteId, $from]
        );
        $adPlatforms = Db::all(
            'SELECT bot_platform, crawl_kind, COUNT(*) AS n, MAX(ts) AS last_at
               FROM analytics_events
              WHERE site_id = ? AND day >= ? AND bot_platform != "" AND crawl_kind != "human"
              GROUP BY bot_platform, crawl_kind ORDER BY n DESC LIMIT 15',
            [$siteId, $from]
        );
        $label = self::platformLabelMap();
        $adLabeled = [];
        foreach ($adPlatforms as $r) {
            $pf = (string) ($r['bot_platform'] ?? '');
            $adLabeled[] = [
                'platform' => $pf,
                'label' => $label[$pf] ?? $pf,
                'crawl_kind' => (string) ($r['crawl_kind'] ?? ''),
                'count' => (int) ($r['n'] ?? 0),
                'last_at' => (string) ($r['last_at'] ?? ''),
            ];
        }
        return [
            'countries' => $countries,
            'browsers' => $browsers,
            'ad_platforms' => $adLabeled,
        ];
    }

    /** 广告 / 审核 / 抓取平台 → 中文标签（供逐条事件展示用） */
    public static function platformLabelMap(): array
    {
        return [
            'google' => 'Google（含 Googlebot / AdsBot / 审核抓取）',
            'bing' => 'Bing',
            'yandex' => 'Yandex',
            'baidu' => '百度',
            'duckduckgo' => 'DuckDuckGo',
            'apple' => 'Apple',
            'bytedance' => '字节 / ByteDance',
            'cn_search' => '国内搜索（搜狗 / 360 / 神马）',
            'meta' => 'Meta（外部链接预览 / 审核抓取）',
            'twitter' => 'Twitter / X',
            'linkedin' => 'LinkedIn',
            'slack' => 'Slack',
            'telegram' => 'Telegram',
            'whatsapp' => 'WhatsApp',
            'discord' => 'Discord',
            'pinterest' => 'Pinterest',
            'openai' => 'OpenAI',
            'anthropic' => 'Anthropic',
            'seo_tool' => 'SEO 工具',
            'amazon' => 'Amazon',
            'monitor' => '可用性监控',
        ];
    }

    /** 事件 bot_kind 中文标签 */
    public static function botKindLabel(string $kind): string
    {
        return match ($kind) {
            'human' => '真人',
            'declared_bot' => '声明爬虫',
            'suspect_bot' => '疑似伪装',
            'official_crawler' => '官方爬虫',
            'preview' => '预览抓取',
            'monitor' => '可用性监控',
            default => $kind !== '' ? $kind : '-',
        };
    }

    /** crawl_kind 中文标签 */
    public static function crawlKindLabel(string $kind): string
    {
        return match ($kind) {
            'human' => '真人',
            'search' => '搜索引擎',
            'social' => '社交平台',
            'ad_review' => '广告审核',
            'monitor' => '可用性监控',
            default => $kind !== '' ? $kind : '-',
        };
    }

    private static function fromDay(int $days): string
    {
        $days = max(1, min(400, $days));
        return gmdate('Y-m-d', time() - ($days - 1) * 86400);
    }

    public static function collect(array $in, string $siteId): void
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $bot = self::botOf($ua);
        $botKind = (string) ($bot['kind'] ?? 'human');
        // PV 口径保守：只有「明确的机器（声明/官方/预览）」才从浏览量里剔除；
        // 空 UA 的埋点、以及仅缺请求头的疑似（suspect_bot）仍按人计入，避免漏计。
        // 更细的档位仍完整写进 bot_kind / crawl_kind 供统计观察。
        $isBot = self::isPvBot($botKind, $ua);
        $crawl = self::crawlKindOf($botKind);

        $row = [
            'id' => Str::shortuuid(),
            'ts' => Str::now(),
            'day' => Str::day(),
            'site_id' => $siteId,
            'session_hash' => Req::sessionHash(),
            'path' => substr((string) ($in['path'] ?? '/'), 0, 500),
            'status' => (int) ($in['status'] ?? 200),
            'referrer_host' => self::hostOf((string) ($in['referrer'] ?? '')),
            'utm_source' => isset($in['utm_source']) ? substr((string) $in['utm_source'], 0, 100) : null,
            'country' => substr((string) (Req::header('cf-ipcountry') ?? ''), 0, 8) ?: null,
            'region' => null,
            'device' => self::device($ua),
            'browser' => self::browser($ua),
            'os' => self::os($ua),
            'is_bot' => $isBot ? 1 : 0,
            // 观测列：只统计，不参与内容选择（021 迁移）
            'bot_kind' => $botKind,
            'bot_platform' => (string) ($bot['platform'] ?? ''),
            'bot_score' => (int) ($bot['score'] ?? 0),
            'crawl_kind' => $crawl,
            'official_crawler' => $crawl !== 'human' && (string) ($bot['platform'] ?? '') !== '' ? 1 : 0,
            'duration_ms' => isset($in['duration_ms']) ? (int) $in['duration_ms'] : null,
            'request_id' => Req::requestId(),
        ];
        try {
            Db::insert('analytics_events', $row);
        } catch (Throwable $e) {
            // 老库还没跑 021 迁移时降级：宁可丢观测列，也不能把事件本身丢了
            foreach (['bot_kind', 'bot_platform', 'bot_score', 'crawl_kind', 'official_crawler'] as $k) {
                unset($row[$k]);
            }
            Db::insert('analytics_events', $row);
            if (class_exists('Log')) {
                Log::warn('analytics_bot_columns_missing', ['msg' => $e->getMessage()]);
            }
        }
        if ($isBot) {
            return;
        }
        $day = Str::day();
        $path = substr((string) ($in['path'] ?? '/'), 0, 500);
        Db::q(
            'INSERT INTO analytics_daily(site_id, day, path, pv, uv, sessions, avg_duration)
             VALUES(?,?,?,1,0,0,0)
             ON CONFLICT(site_id, day, path) DO UPDATE SET pv = pv + 1',
            [$siteId, $day, $path]
        );
        $first = Db::q(
            'INSERT OR IGNORE INTO analytics_sessions(site_id, day, session_hash) VALUES(?,?,?)',
            [$siteId, $day, Req::sessionHash()]
        );
        if ($first->rowCount() > 0) {
            Db::q('UPDATE analytics_daily SET uv = uv + 1, sessions = sessions + 1 WHERE site_id = ? AND day = ? AND path = ?', [$siteId, $day, $path]);
        }
    }

    /**
     * 统一用中间件（Context/Bot）的判定，拿不到再退回 UA 正则。
     * 只读观测：结果只用于统计口径。
     */
    private static function botOf(string $ua): array
    {
        if (class_exists('Context', false)) {
            try {
                return Context::bot();
            } catch (Throwable $e) {
                // 退回 Bot 兜底
            }
        }
        if (class_exists('Bot', false)) {
            try {
                return Bot::detect($ua, $_SERVER, null, false);
            } catch (Throwable $e) {
                // 退回正则兜底
            }
        }
        return [
            'kind' => self::isBot($ua) ? 'declared_bot' : 'human',
            'platform' => '',
            'score' => 0,
            'verified' => false,
        ];
    }

    /** 观测粗分类：human / search / preview / other */
    private static function crawlKindOf(string $botKind): string
    {
        if ($botKind === 'human') {
            return 'human';
        }
        if (in_array($botKind, ['search_bot', 'verified_bot'], true)) {
            return 'search';
        }
        if ($botKind === 'preview_bot') {
            return 'preview';
        }
        return 'other';
    }

    /**
     * 浏览量（PV）口径的机器判定：只排除「明确的机器」。
     * - 空 UA：多为服务端埋点/隐私客户端，不能据此判机器（否则漏计）；
     * - suspect_bot：只是缺请求头等弱信号，真人隐私浏览器也会命中，保留计入；
     * - verified_bot / search_bot / preview_bot / declared_bot（有 UA）：剔除。
     */
    private static function isPvBot(string $botKind, string $ua): bool
    {
        if (trim($ua) === '') {
            return false;
        }
        return in_array($botKind, ['verified_bot', 'search_bot', 'preview_bot', 'declared_bot'], true);
    }

    /**
     * 全站机器 / 爬虫观测：按档位与平台聚合访问事件。只读统计，不参与内容选择。
     *
     * @return array{days:int,total:int,human:int,machine:int,human_ratio:float,kinds:array<string,int>,official:array<string,array{label:string,count:int,last:string}>,review_relevant:array<string,array{label:string,count:int,last:string}>,note:string}
     */
    public static function crawlerStats(string $siteId, int $days = 7): array
    {
        $days = max(1, min(400, $days));
        $from = self::fromDay($days);
        try {
            $rows = Db::all(
                'SELECT crawl_kind, bot_kind, bot_platform, is_bot, COUNT(*) AS n, MAX(ts) AS last_at
                   FROM analytics_events WHERE site_id = ? AND day >= ?
                  GROUP BY crawl_kind, bot_kind, bot_platform, is_bot',
                [$siteId, $from]
            );
        } catch (Throwable $e) {
            $agg = Db::one(
                'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN is_bot = 0 THEN 1 ELSE 0 END),0) AS human
                   FROM analytics_events WHERE site_id = ? AND day >= ?',
                [$siteId, $from]
            ) ?? [];
            $total = (int) ($agg['total'] ?? 0);
            $human = (int) ($agg['human'] ?? 0);
            return [
                'days' => $days,
                'total' => $total,
                'human' => $human,
                'machine' => $total - $human,
                'human_ratio' => $total > 0 ? round($human / $total, 4) : 0.0,
                'kinds' => [],
                'official' => [],
                'review_relevant' => [],
                'note' => '库还没跑 021 迁移，先按 is_bot 粗口径统计。',
            ];
        }

        $kinds = [];
        $platforms = [];
        $total = 0;
        $human = 0;
        foreach ($rows as $r) {
            $ck = (string) ($r['crawl_kind'] ?? '');
            $bk = (string) ($r['bot_kind'] ?? '');
            if ($ck === '') {
                $ck = ((int) ($r['is_bot'] ?? 0) === 1) ? 'other' : 'human';
            }
            if ($bk === '') {
                $bk = $ck === 'human' ? 'human' : 'unknown';
            }
            $n = (int) ($r['n'] ?? 0);
            $total += $n;
            // 人/机口径与 PV 一致（is_bot），细节仍按 crawl_kind/bot_kind 展示
            if ((int) ($r['is_bot'] ?? 0) === 0) {
                $human += $n;
            }
            $kinds[$bk] = ($kinds[$bk] ?? 0) + $n;

            $pf = (string) ($r['bot_platform'] ?? '');
            if ($pf !== '' && $ck !== 'human') {
                $cur = $platforms[$pf] ?? ['count' => 0, 'last' => ''];
                $cur['count'] += $n;
                $last = (string) ($r['last_at'] ?? '');
                if ($last > $cur['last']) {
                    $cur['last'] = $last;
                }
                $platforms[$pf] = $cur;
            }
        }
        arsort($kinds);
        arsort($platforms);

        $official = [];
        foreach ($platforms as $pf => $info) {
            $official[$pf] = ['label' => self::platformLabel($pf), 'count' => (int) $info['count'], 'last' => (string) $info['last']];
        }
        $review = [];
        foreach (['google', 'meta'] as $pf) {
            if (isset($official[$pf])) {
                $review[$pf] = $official[$pf];
            }
        }

        return [
            'days' => $days,
            'total' => $total,
            'human' => $human,
            'machine' => $total - $human,
            'human_ratio' => $total > 0 ? round($human / $total, 4) : 0.0,
            'kinds' => $kinds,
            'official' => $official,
            'review_relevant' => $review,
            'note' => '仅统计观测，不参与内容分流；审核方看到的内容与用户一致。',
        ];
    }

    private static function platformLabel(string $pf): string
    {
        return [
            'google' => 'Google（含 Googlebot / AdsBot / 审核抓取）',
            'bing' => 'Bing',
            'yandex' => 'Yandex',
            'baidu' => '百度',
            'duckduckgo' => 'DuckDuckGo',
            'apple' => 'Apple',
            'bytedance' => '字节 / ByteDance',
            'cn_search' => '国内搜索（搜狗 / 360 / 神马）',
            'meta' => 'Meta（外部链接预览 / 审核抓取）',
            'twitter' => 'Twitter / X',
            'linkedin' => 'LinkedIn',
            'slack' => 'Slack',
            'telegram' => 'Telegram',
            'whatsapp' => 'WhatsApp',
            'discord' => 'Discord',
            'pinterest' => 'Pinterest',
            'openai' => 'OpenAI',
            'anthropic' => 'Anthropic',
            'seo_tool' => 'SEO 工具',
            'amazon' => 'Amazon',
            'monitor' => '可用性监控',
        ][$pf] ?? $pf;
    }

    private static function hostOf(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        $h = parse_url($url, PHP_URL_HOST);
        return is_string($h) ? substr(strtolower($h), 0, 100) : null;
    }

    public static function isBot(string $ua): bool
    {
        return (bool) preg_match('/bot|crawler|spider|crawling|facebookexternalhit|curl|wget|headless/i', $ua);
    }

    public static function device(string $ua): string
    {
        if (preg_match('/iPad|Tablet/i', $ua)) return 'tablet';
        if (preg_match('/Mobile|Android|iPhone/i', $ua)) return 'mobile';
        return 'desktop';
    }

    public static function browser(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/Edg\//i', $ua) => 'Edge',
            (bool) preg_match('/Chrome\//i', $ua) => 'Chrome',
            (bool) preg_match('/Safari\//i', $ua) => 'Safari',
            (bool) preg_match('/Firefox\//i', $ua) => 'Firefox',
            default => 'other',
        };
    }

    public static function os(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/Windows/i', $ua) => 'Windows',
            (bool) preg_match('/iPhone|iPad|iOS/i', $ua) => 'iOS',
            (bool) preg_match('/Android/i', $ua) => 'Android',
            (bool) preg_match('/Mac OS X/i', $ua) => 'macOS',
            (bool) preg_match('/Linux/i', $ua) => 'Linux',
            default => 'other',
        };
    }
}

/**
 * 参考字典：语言 / 国家 / 货币。
 *
 * 数据源（服务端拉取，按天缓存到 data/tmp）：
 *   https://api.hottol.com/op/open/language/list
 *   https://api.hottol.com/op/open/country/list
 *   https://api.hottol.com/op/open/currency/list
 *
 * 只用于后台下拉与校验；接口不可用时回退到上次缓存，再不行用内置兜底列表。
 * 这些接口返回的对象里有仅大小写不同的重复键（Code/code、CCODE/ccode、showName/showname），
 * PHP 的 json_decode 不区分大小写地取用即可。
 */
final class Dicts
{
    private const BASE = 'https://api.hottol.com/op/open/';
    private const TTL = 86400;
    /** @var array<string,array<int,array<string,mixed>>> */
    private static array $memo = [];

    /** @return array<int,array<string,mixed>> */
    public static function languages(): array
    {
        return self::get('language');
    }

    /** @return array<int,array<string,mixed>> */
    public static function countries(): array
    {
        return self::get('country');
    }

    /** @return array<int,array<string,mixed>> */
    public static function currencies(): array
    {
        return self::get('currency');
    }

    public static function hasLanguage(string $code): bool
    {
        return self::has('language', $code);
    }

    public static function hasCountry(string $code): bool
    {
        return self::has('country', $code);
    }

    public static function hasCurrency(string $code): bool
    {
        return self::has('currency', $code);
    }

    private static function has(string $name, string $code): bool
    {
        $code = trim($code);
        if ($code === '') {
            return false;
        }
        $needle = $name === 'language' ? strtolower($code) : strtoupper($code);
        foreach (self::get($name) as $it) {
            $c = (string) ($it['code'] ?? '');
            $c = $name === 'language' ? strtolower($c) : strtoupper($c);
            if ($c === $needle) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int,array<string,mixed>> */
    private static function get(string $name): array
    {
        if (isset(self::$memo[$name])) {
            return self::$memo[$name];
        }
        $file = self::cacheDir() . '/dict-' . $name . '.json';
        $now = time();

        $cached = self::readCache($file);
        if ($cached !== null && (int) ($cached['at'] ?? 0) + self::TTL > $now && ($cached['items'] ?? []) !== []) {
            return self::$memo[$name] = $cached['items'];
        }

        $items = [];
        try {
            $items = self::normalize($name, self::fetch(self::BASE . $name . '/list'));
        } catch (Throwable $e) {
            $items = [];
        }
        if ($items !== []) {
            self::writeCache($file, $items);
            return self::$memo[$name] = $items;
        }

        // 过期缓存兜底
        if ($cached !== null && ($cached['items'] ?? []) !== []) {
            return self::$memo[$name] = $cached['items'];
        }
        // 无缓存且拉取失败：写入兜底并只保留 1 小时，避免每次进设置页都卡在超时上
        $fb = self::fallback($name);
        self::writeCache($file, $fb, time() - self::TTL + 3600);
        return self::$memo[$name] = $fb;
    }

    /** @return array<int,array<string,mixed>> */
    private static function fetch(string $url): array
    {
        $body = '';
        $ok = false;

        // 1) curl（生产环境通常有 CA；本机可能缺 CA）
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: anglersites/1.0'],
            ]);
            $b = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (is_string($b) && $code >= 200 && $code < 300) {
                $body = $b;
                $ok = true;
            }
        }

        // 2) 流封装回退（curl 缺 CA / 被禁用时）
        if (!$ok) {
            $ctx = stream_context_create(['http' => [
                'header' => "Accept: application/json\r\nUser-Agent: anglersites/1.0\r\n",
                'timeout' => 8,
                'ignore_errors' => true,
                'follow_location' => 1,
                'max_redirects' => 3,
            ]]);
            $b = @file_get_contents($url, false, $ctx);
            if (is_string($b) && $b !== '') {
                $body = $b;
                $ok = true;
            }
        }

        if (!$ok) {
            throw new RuntimeException('dict_fetch_failed');
        }
        $j = json_decode($body, true);
        if (!is_array($j) || (int) ($j['code'] ?? 0) !== 200 || !is_array($j['data'] ?? null)) {
            throw new RuntimeException('dict_bad_json');
        }
        return $j['data'];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function normalize(string $name, array $rows): array
    {
        return match ($name) {
            'language' => self::normalizeLanguages($rows),
            'country' => self::normalizeCountries($rows),
            'currency' => self::normalizeCurrencies($rows),
            default => [],
        };
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function normalizeLanguages(array $rows): array
    {
        $map = [];
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            self::addLang($map, $r, '');
            foreach ((array) ($r['sub_language'] ?? []) as $sub) {
                if (is_array($sub)) {
                    self::addLang($map, $sub, strtolower((string) ($r['code'] ?? $r['Code'] ?? '')));
                }
            }
        }
        return self::finish($map);
    }

    /** @param array<string,array<string,mixed>> $map @param array<string,mixed> $r */
    private static function addLang(array &$map, array $r, string $parent): void
    {
        $code = trim((string) ($r['code'] ?? $r['Code'] ?? ''));
        $key = strtolower($code);
        if ($key === '' || isset($map[$key])) {
            return;
        }
        $name = (string) ($r['name'] ?? $r['Name'] ?? '');
        $nameEn = (string) ($r['nameEn'] ?? '');
        $map[$key] = [
            'code' => $code !== '' ? $code : $key,
            'label' => $name !== '' ? $name : ($nameEn !== '' ? $nameEn : $code),
            'name' => $name,
            'name_en' => $nameEn,
            'parent' => $parent,
            'sort' => (int) ($r['sort'] ?? 0),
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function normalizeCountries(array $rows): array
    {
        $map = [];
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $code = strtoupper(trim((string) ($r['ccode'] ?? $r['CCODE'] ?? '')));
            if ($code === '' || isset($map[$code])) {
                continue;
            }
            $label = (string) ($r['showname'] ?? $r['ShowName'] ?? $r['country'] ?? '');
            $name = (string) ($r['country'] ?? $r['Name'] ?? '');
            $map[$code] = [
                'code' => $code,
                'label' => $label !== '' ? $label : $code,
                'name' => $name !== '' ? $name : $label,
                'sort' => (int) ($r['sort'] ?? 0),
            ];
        }
        return self::finish($map);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function normalizeCurrencies(array $rows): array
    {
        $map = [];
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $code = strtoupper(trim((string) ($r['currency'] ?? '')));
            if ($code === '' || isset($map[$code])) {
                continue;
            }
            $label = (string) ($r['showname'] ?? $r['showName'] ?? '');
            $name = (string) ($r['name'] ?? '');
            $map[$code] = [
                'code' => $code,
                'label' => $label !== '' ? $label : $code,
                'name' => $name !== '' ? $name : $label,
                'symbol' => (string) ($r['symbol'] ?? ''),
                'sort' => (int) ($r['sort'] ?? 0),
            ];
        }
        return self::finish($map);
    }

    /**
     * @param array<string,array<string,mixed>> $map
     * @return array<int,array<string,mixed>>
     */
    private static function finish(array $map): array
    {
        $items = array_values($map);
        usort($items, static function (array $a, array $b): int {
            $s = (int) ($b['sort'] ?? 0) <=> (int) ($a['sort'] ?? 0);
            if ($s !== 0) {
                return $s;
            }
            return strcmp((string) ($a['label'] ?? ''), (string) ($b['label'] ?? ''));
        });
        return $items;
    }

    private static function cacheDir(): string
    {
        $root = defined('APP_ROOT') ? (string) APP_ROOT : dirname(__DIR__);
        $dir = rtrim($root, '/\\') . '/data/tmp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /** @return ?array{at?:int,items?:array<int,array<string,mixed>>} */
    private static function readCache(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $j = json_decode((string) @file_get_contents($file), true);
        return is_array($j) ? $j : null;
    }

    /** @param array<int,array<string,mixed>> $items */
    private static function writeCache(string $file, array $items, ?int $at = null): void
    {
        $tmp = $file . '.tmp-' . getmypid();
        $payload = json_encode(['at' => $at ?? time(), 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload !== false && @file_put_contents($tmp, $payload, LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
        @unlink($tmp);
    }

    /**
     * 接口不可用且无缓存时的最小兜底。
     * @return array<int,array<string,mixed>>
     */
    public static function fallback(string $name): array
    {
        if ($name === 'language') {
            $rows = [
                ['zh-CN', '简体中文'], ['zh-TW', '繁體中文'], ['en', 'English'], ['ja', '日本語'], ['ru', 'Русский'],
                ['es', 'Español'], ['fr', 'Français'], ['de', 'Deutsch'], ['pt', 'Português'], ['ar', 'العربية'], ['ko', '한국어'],
            ];
            return array_map(static fn(array $x): array => ['code' => $x[0], 'label' => $x[1], 'name' => $x[1], 'name_en' => '', 'parent' => '', 'sort' => 0], $rows);
        }
        if ($name === 'country') {
            $rows = [
                ['US', '美国'], ['CN', '中国'], ['GB', '英国'], ['DE', '德国'], ['FR', '法国'], ['ES', '西班牙'], ['IT', '意大利'],
                ['CA', '加拿大'], ['AU', '澳大利亚'], ['JP', '日本'], ['KR', '韩国'], ['IN', '印度'], ['BR', '巴西'], ['MX', '墨西哥'],
                ['RU', '俄罗斯'], ['SA', '沙特'], ['AE', '阿联酋'], ['SG', '新加坡'], ['HK', '中国香港'], ['TW', '中国台湾'],
                ['ID', '印度尼西亚'], ['TH', '泰国'], ['VN', '越南'], ['MY', '马来西亚'], ['PH', '菲律宾'], ['TR', '土耳其'],
                ['ZA', '南非'], ['NG', '尼日利亚'], ['EG', '埃及'], ['AR', '阿根廷'],
            ];
            return array_map(static fn(array $x): array => ['code' => $x[0], 'label' => $x[1], 'name' => $x[1], 'sort' => 0], $rows);
        }
        $rows = [
            ['USD', '美元', 'US Dollar', '$'], ['EUR', '欧元', 'Euro', '€'], ['CNY', '人民币', 'Chinese Yuan', '¥'],
            ['GBP', '英镑', 'British Pound', '£'], ['JPY', '日元', 'Japanese Yen', '¥'], ['HKD', '港币', 'Hong Kong Dollar', '$'],
            ['TWD', '新台币', 'New Taiwan Dollar', 'NT$'], ['SGD', '新加坡元', 'Singapore Dollar', '$'],
            ['AUD', '澳元', 'Australian Dollar', '$'], ['CAD', '加元', 'Canadian Dollar', '$'], ['KRW', '韩元', 'South Korean Won', '₩'],
            ['INR', '印度卢比', 'Indian Rupee', '₹'], ['BRL', '巴西雷亚尔', 'Brazilian Real', 'R$'], ['MXN', '墨西哥比索', 'Mexican Peso', '$'],
            ['AED', '阿联酋迪拉姆', 'UAE Dirham', 'د.إ'], ['RUB', '俄罗斯卢布', 'Russian Ruble', '₽'], ['THB', '泰铢', 'Thai Baht', '฿'],
            ['VND', '越南盾', 'Vietnamese Dong', '₫'], ['IDR', '印度尼西亚卢比', 'Indonesian Rupiah', 'Rp'], ['MYR', '林吉特', 'Malaysian Ringgit', 'RM'],
            ['PHP', '菲律宾比索', 'Philippine Peso', '₱'], ['TRY', '土耳其里拉', 'Turkish Lira', '₺'],
        ];
        return array_map(static fn(array $x): array => ['code' => $x[0], 'label' => $x[1], 'name' => $x[2], 'symbol' => $x[3], 'sort' => 0], $rows);
    }
}
