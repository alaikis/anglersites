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

    /** 迁移/建表后调用：清列缓存（否则同进程内旧缓存会让 insert 漏掉新列） */
    public static function resetColumns(): void
    {
        self::$columns = [];
    }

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
    /** 访问日志里记「本体/分身 + 命中规则」的列（迁移 38） */
    public const VARIANT_COLUMNS = ['variant_id', 'variant_name', 'variant_role', 'variant_source', 'rule_key', 'rule_text'];

    /** 明细默认永久保留（统计页可配置保留期或手动清理）；汇总 400 天，这里的窗口只读汇总表，查询成本恒定 */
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
     * 访问事件明细：支持按 天数/国家/状态/爬虫/路径/日志标签 筛选 + 分页。
     * @param array $f {days,country,status,bot,path,log_tag}
     * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per:int}
     */
    public static function recentEvents(string $siteId, array $f = [], int $page = 1, int $per = 50): array
    {
        $days = max(1, min(400, (int) ($f['days'] ?? 7)));
        $per = max(1, min(200, (int) $per));
        $page = max(1, (int) $page);
        $where = 'site_id = ? AND day >= ?';
        $args = [$siteId, self::fromDay($days)];
        $country = strtoupper(trim((string) ($f['country'] ?? '')));
        if ($country !== '') {
            $where .= ' AND country = ?';
            $args[] = $country;
        }
        $status = trim((string) ($f['status'] ?? ''));
        if ($status !== '' && is_numeric($status)) {
            $where .= ' AND status = ?';
            $args[] = (int) $status;
        }
        $bot = (string) ($f['bot'] ?? '');
        if ($bot === '1') {
            $where .= ' AND is_bot = 1';
        } elseif ($bot === '0') {
            $where .= ' AND is_bot = 0';
        }
        $q = trim((string) ($f['path'] ?? ''));
        if ($q !== '') {
            $where .= ' AND path LIKE ?';
            $args[] = '%' . $q . '%';
        }
        $tag = trim((string) ($f['log_tag'] ?? ''));
        if ($tag !== '') {
            $where .= ' AND log_tag = ?';
            $args[] = $tag;
        }
        $vr = trim((string) ($f['variant'] ?? ''));
        if ($vr === 'derivative' || $vr === 'variant' || $vr === 'origin') {
            $where .= ' AND variant_role = ?';
            $args[] = $vr;
        } elseif ($vr === 'none') {
            $where .= " AND (variant_role IS NULL OR variant_role = '')";
        }
        $total = (int) Db::val("SELECT COUNT(*) FROM analytics_events WHERE {$where}", $args);
        $rows = Db::all(
            "SELECT ts, path, status, country, region, device, browser, os,
                    referrer_host, utm_source, is_bot, session_hash,
                    utm_medium, utm_campaign, click_id, source_platform, traffic_type,
                    bot_kind, bot_platform, bot_score, crawl_kind, official_crawler, log_tag,
                    variant_id, variant_name, variant_role, variant_source, rule_key, rule_text
               FROM analytics_events WHERE {$where} ORDER BY ts DESC LIMIT ? OFFSET ?",
            array_merge($args, [$per, ($page - 1) * $per])
        );
        return ['items' => $rows, 'total' => $total, 'page' => $page, 'per' => $per];
    }

    /** 近 N 天出现过的国家（按量排序），用于日志筛选下拉 */
    public static function countries(string $siteId, int $days = 30): array
    {
        return Db::all(
            "SELECT country, COUNT(*) AS n FROM analytics_events
              WHERE site_id = ? AND day >= ? AND country IS NOT NULL AND country != ''
              GROUP BY country ORDER BY n DESC LIMIT 60",
            [$siteId, self::fromDay($days)]
        );
    }

    /**
     * 广告来源归因（访问事件口径）：按 utm_campaign × source_platform 聚合，
     * 带 utm_medium 细分与最近一次时间；无归因维度的事件归入「未归因」桶。
     *
     * @return array{by_campaign:array<int,array<string,mixed>>,by_platform:array<int,array<string,mixed>>,recent:array<int,array<string,mixed>>}
     */
    public static function adAttribution(string $siteId, int $days = 30, int $limit = 20): array
    {
        $from = self::fromDay(max(1, min(400, $days)));
        $limit = max(1, min(200, $limit));
        $byCampaign = Db::all(
            "SELECT COALESCE(NULLIF(utm_campaign, ''), '') AS campaign,
                    COALESCE(NULLIF(source_platform, ''), '') AS platform,
                    COUNT(*) AS n,
                    COALESCE(SUM(CASE WHEN traffic_type = 'paid' THEN 1 ELSE 0 END), 0) AS paid,
                    MAX(ts) AS last_at
               FROM analytics_events
               WHERE site_id = ? AND day >= ? AND is_bot = 0
               GROUP BY campaign, platform ORDER BY n DESC LIMIT ?",
            [$siteId, $from, $limit]
        );
        $byPlatform = Db::all(
            "SELECT source_platform, utm_medium, COUNT(*) AS n, MAX(ts) AS last_at
               FROM analytics_events
               WHERE site_id = ? AND day >= ? AND is_bot = 0 AND source_platform != ''
               GROUP BY source_platform, utm_medium ORDER BY n DESC LIMIT ?",
            [$siteId, $from, $limit]
        );
        $recent = Db::all(
            "SELECT ts, path, utm_source, utm_medium, utm_campaign, click_id, source_platform, traffic_type, referrer_host, device, country
               FROM analytics_events
               WHERE site_id = ? AND day >= ? AND is_bot = 0
                 AND (click_id != '' OR source_platform != '' OR utm_campaign != '' OR utm_medium != '' OR COALESCE(utm_source, '') != '')
               ORDER BY ts DESC LIMIT ?",
            [$siteId, $from, min(50, $limit)]
        );
        return [
            'days' => $days,
            'from' => $from,
            'by_campaign' => $byCampaign,
            'by_platform' => $byPlatform,
            'recent' => $recent,
        ];
    }

    /**
     * 站外下载/跳转效果：按 response_events 的 target_url（仅站外目标）聚合，
     * 带设备/国家/引荐分布与按天趋势。
     *
     * @return array{days:int,total:int,by_target:array<int,array<string,mixed>>,daily:array<int,array<string,mixed>>}
     */
    public static function offsiteClickStats(string $siteId, int $days = 30, int $limit = 20): array
    {
        $days = max(1, min(400, $days));
        $from = self::fromDay($days);
        $limit = max(1, min(200, $limit));
        $byTarget = Db::all(
            "SELECT target_url,
                    COUNT(*) AS clicks,
                    COUNT(DISTINCT ip_hash) AS uv,
                    COALESCE(SUM(CASE WHEN bot_kind = 'human' THEN 1 ELSE 0 END), 0) AS human,
                    MAX(created_at) AS last_at
               FROM response_events
               WHERE site_id = ? AND day >= ? AND target_url IS NOT NULL AND target_url != ''
                 AND (target_url LIKE 'http://%' OR target_url LIKE 'https://%')
               GROUP BY target_url ORDER BY clicks DESC LIMIT ?",
            [$siteId, $from, $limit]
        );
        $daily = Db::all(
            "SELECT day, COUNT(*) AS clicks
               FROM response_events
               WHERE site_id = ? AND day >= ? AND target_url IS NOT NULL AND target_url != ''
                 AND (target_url LIKE 'http://%' OR target_url LIKE 'https://%')
               GROUP BY day ORDER BY day ASC",
            [$siteId, $from]
        );
        $detail = Db::all(
            "SELECT target_url, device, country, COUNT(*) AS n
               FROM response_events
               WHERE site_id = ? AND day >= ? AND target_url IS NOT NULL AND target_url != ''
                 AND (target_url LIKE 'http://%' OR target_url LIKE 'https://%')
               GROUP BY target_url, device, country ORDER BY n DESC LIMIT " . ($limit * 10),
            [$siteId, $from]
        );
        // 把 设备/国家 分布挂到 by_target 上（同 target_url 合并）
        $dist = [];
        foreach ($detail as $d) {
            $dist[(string) $d['target_url']][] = $d;
        }
        foreach ($byTarget as &$row) {
            $row['devices'] = $dist[(string) $row['target_url']] ?? [];
        }
        unset($row);
        $total = 0;
        foreach ($byTarget as $row) {
            $total += (int) $row['clicks'];
        }
        return ['days' => $days, 'from' => $from, 'total' => $total, 'by_target' => $byTarget, 'daily' => $daily];
    }

    /**
     * 页面热点（page_heat 聚合 + 明细回补）：按 (path, el_id) 汇总点击/滚动/停留，
     * 计算 heat_value = 该页内本元素 clicks / 该页最大 clicks（0..1 归一，页级口径）。
     *
     * @return array{days:int,pages:array<string,array<string,mixed>>}
     */
    public static function pageHeat(string $siteId, ?string $path = null, int $days = 30): array
    {
        $days = max(1, min(400, $days));
        $from = self::fromDay($days);
        $where = 'site_id = ? AND day >= ?';
        $args = [$siteId, $from];
        if ($path !== null && $path !== '') {
            $where .= ' AND path = ?';
            $args[] = $path;
        }
        $rows = Db::all(
            'SELECT path, el_id,
                    SUM(clicks) AS clicks, SUM(scrolls) AS scrolls,
                    MAX(dwell_avg_ms) AS dwell_avg_ms, SUM(pv) AS pv
               FROM page_heat WHERE ' . $where . '
               GROUP BY path, el_id ORDER BY path, clicks DESC',
            $args
        );
        // 该页 PV：优先 analytics_daily 同窗口合计
        $pvByPath = [];
        $pvRows = Db::all(
            'SELECT path, SUM(pv) AS pv FROM analytics_daily WHERE site_id = ? AND day >= ? GROUP BY path',
            [$siteId, $from]
        );
        foreach ($pvRows as $r) {
            $pvByPath[(string) $r['path']] = (int) $r['pv'];
        }
        // 明细兜底：page_heat 没数但 interaction_events 有的，补进聚合
        $evRows = Db::all(
            "SELECT path, el_id, MAX(el_type) AS el_type,
                    SUM(CASE WHEN ev_type = 'click' THEN 1 ELSE 0 END) AS clicks,
                    SUM(CASE WHEN ev_type = 'scroll' THEN 1 ELSE 0 END) AS scrolls,
                    AVG(CASE WHEN ev_type = 'dwell' THEN dwell_ms END) AS dwell_avg_ms
               FROM interaction_events WHERE " . $where . "
               GROUP BY path, el_id",
            $args
        );
        $merged = [];
        $elType = [];
        foreach ($evRows as $r) {
            $key = (string) $r['path'] . '||' . (string) $r['el_id'];
            $elType[$key] = (string) ($r['el_type'] ?? '');
        }
        foreach ($rows as $r) {
            $key = (string) $r['path'] . '||' . (string) $r['el_id'];
            $merged[$key] = $r;
        }
        // 明细只补「page_heat 没有但 interaction_events 有」的行；两表都有的以 page_heat 聚合为准，避免双计
        foreach ($evRows as $r) {
            $key = (string) $r['path'] . '||' . (string) $r['el_id'];
            if (!isset($merged[$key])) {
                $merged[$key] = $r;
            }
        }
        // 每页求最大 clicks，归一 heat_value
        $pages = [];
        foreach ($merged as $key => $row) {
            $p = (string) $row['path'];
            $el = (string) $row['el_id'];
            $clicks = (int) ($row['clicks'] ?? 0);
            $scrolls = (int) ($row['scrolls'] ?? 0);
            if ($clicks <= 0 && $scrolls <= 0) {
                continue;
            }
            $pages[$p]['max_clicks'] = max((int) ($pages[$p]['max_clicks'] ?? 0), $clicks);
            $item = [
                'el_id' => $el,
                'el_type' => $elType[$key] ?? (string) ($row['el_type'] ?? ''),
                'clicks' => $clicks,
                'scrolls' => $scrolls,
                'dwell_avg_ms' => (int) ($row['dwell_avg_ms'] ?? 0),
                'pv' => (int) ($pvByPath[$p] ?? 0),
            ];
            $pages[$p]['elements'][] = $item;
        }
        foreach ($pages as &$pg) {
            $max = (int) ($pg['max_clicks'] ?? 0);
            foreach ($pg['elements'] as &$el) {
                $el['heat_value'] = $max > 0 ? round($el['clicks'] / $max, 3) : 0.0;
                $el['click_density'] = $el['pv'] > 0 ? round($el['clicks'] / $el['pv'], 3) : 0.0;
            }
            unset($el);
            usort($pg['elements'], static fn(array $a, array $b): int => (int) $b['clicks'] <=> (int) $a['clicks']);
            $top = [];
            $n = 0;
            foreach ($pg['elements'] as $el) {
                if ($n >= 20) {
                    break;
                }
                $top[] = $el;
                $n++;
            }
            $pg['elements'] = $top;
            $pg['top_path_clicks'] = $pg['elements'] !== [] ? (int) $pg['elements'][0]['clicks'] : 0;
        }
        unset($pg);
        return ['days' => $days, 'from' => $from, 'pages' => $pages];
    }

    /** 交互信标：写 interaction_events + upsert page_heat，30 天保留（与 analytics_events 一致） */
    public static function recordInteraction(array $in, string $siteId): void
    {
        $evType = (string) ($in['ev_type'] ?? '');
        if (!in_array($evType, ['click', 'scroll', 'dwell'], true)) {
            return;
        }
        $path = '/' . trim((string) ($in['path'] ?? '/'), '/');
        $path = $path === '' ? '/' : mb_substr($path, 0, 255);
        $elId = mb_substr((string) ($in['el_id'] ?? ''), 0, 128);
        $elType = mb_substr((string) ($in['el_type'] ?? ''), 0, 32);
        $device = mb_substr((string) ($in['device'] ?? ''), 0, 20);
        $referer = mb_substr((string) ($in['referer'] ?? ''), 0, 500);
        $xNorm = isset($in['x']) ? (float) $in['x'] : null;
        $yNorm = isset($in['y']) ? (float) $in['y'] : null;
        $scrollDepth = isset($in['scroll_depth']) ? (float) $in['scroll_depth'] : null;
        $dwellMs = isset($in['dwell_ms']) ? (int) $in['dwell_ms'] : null;
        $xNorm = $xNorm === null ? null : max(0.0, min(1.0, $xNorm));
        $yNorm = $yNorm === null ? null : max(0.0, min(1.0, $yNorm));
        $scrollDepth = $scrollDepth === null ? null : max(0.0, min(1.0, $scrollDepth));
        $dwellMs = $dwellMs === null ? null : max(0, min(3_600_000, $dwellMs));

        try {
            Db::insert('interaction_events', [
                'id' => Str::shortuuid(),
                'site_id' => $siteId,
                'day' => Str::day(),
                'ts' => Str::now(),
                'session_hash' => Req::sessionHash(),
                'path' => $path,
                'entry_slug' => mb_substr((string) ($in['entry_slug'] ?? ''), 0, 128),
                'design_id' => mb_substr((string) ($in['design_id'] ?? ''), 0, 64),
                'el_id' => $elId,
                'el_type' => $elType !== '' ? $elType : null,
                'ev_type' => $evType,
                'x_norm' => $xNorm,
                'y_norm' => $yNorm,
                'scroll_depth' => $scrollDepth,
                'dwell_ms' => $dwellMs,
                'device' => $device !== '' ? $device : null,
                'referer' => $referer !== '' ? $referer : null,
            ]);
        } catch (Throwable $e) {
            Log::error('interaction_event_failed', ['msg' => $e->getMessage()]);
        }

        // page_heat upsert：clicks / scrolls 计数，dwell 取窗口均值，pv 由 analytics_daily 供参考
        // 聚合按 (path, el_id)，页级事件（scroll/dwell 无元素）用 el_id='' 单行承接
        try {
            $pv = (int) (Db::val(
                'SELECT COALESCE(SUM(pv),0) FROM analytics_daily WHERE site_id = ? AND day = ? AND path = ?',
                [$siteId, Str::day(), $path]
            ) ?? 0);
            $heatEl = $evType === 'click' ? $elId : '';
            $insClicks = $evType === 'click' ? 1 : 0;
            $insScrolls = $evType === 'scroll' ? 1 : 0;
            $insDwell = $evType === 'dwell' ? (int) ($dwellMs ?? 0) : 0;
            Db::q(
                'INSERT INTO page_heat(site_id, day, path, el_id, clicks, scrolls, dwell_avg_ms, pv)
                 VALUES(?,?,?,?,?,?,?,0)
                 ON CONFLICT(site_id, day, path, el_id) DO UPDATE SET
                    clicks = clicks + CASE WHEN ? = \'click\' THEN 1 ELSE 0 END,
                    scrolls = scrolls + CASE WHEN ? = \'scroll\' THEN 1 ELSE 0 END,
                    dwell_avg_ms = CASE WHEN ? = \'dwell\' AND ? > 0
                        THEN CASE WHEN page_heat.dwell_avg_ms = 0 THEN ? ELSE (page_heat.dwell_avg_ms + ?) / 2 END
                        ELSE page_heat.dwell_avg_ms END,
                    pv = CASE WHEN ? > 0 THEN ? ELSE page_heat.pv END',
                [$siteId, Str::day(), $path, $heatEl, $insClicks, $insScrolls, $insDwell,
                 $evType, $evType, $evType, (int) ($dwellMs ?? 0), (int) ($dwellMs ?? 0), (int) ($dwellMs ?? 0),
                 $pv, $pv]
            );
        } catch (Throwable $e) {
            Log::error('page_heat_upsert_failed', ['msg' => $e->getMessage()]);
        }

        // 30 天保留：老明细直接删（page_heat 聚合保留 400 天，由 cron/发布链路清理，这里只清明细）
        try {
            $cutoff = gmdate('Y-m-d', time() - 29 * 86400);
            Db::q('DELETE FROM interaction_events WHERE site_id = ? AND day < ?', [$siteId, $cutoff]);
        } catch (Throwable $e) {
            // 清理失败不影响本次写入
        }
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

    /**
     * 归因维度的请求上下文：一次请求一次（Context 自带缓存），
     * CLI / 无 Context 依赖的调用方拿不到时返回全空，落库列留空不报错。
     *
     * @return array<string,string>
     */
    private static function contextOf(string $siteId): array
    {
        $empty = [
            'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '',
            'source_platform' => '', 'traffic_type' => '', 'click_ids' => [],
        ];
        if (!class_exists('Context', false)) {
            return $empty;
        }
        try {
            $site = ['timezone' => class_exists('Settings', false) ? (string) (Settings::all($siteId)['timezone'] ?? '') : ''];
            $c = Context::collect($site);
            return [
                'utm_source' => (string) ($c['utm_source'] ?? ''),
                'utm_medium' => (string) ($c['utm_medium'] ?? ''),
                'utm_campaign' => (string) ($c['utm_campaign'] ?? ''),
                'source_platform' => (string) ($c['source_platform'] ?? ''),
                'traffic_type' => (string) ($c['traffic_type'] ?? ''),
                'click_ids' => is_array($c['click_ids'] ?? null) ? $c['click_ids'] : [],
            ];
        } catch (Throwable $e) {
            return $empty;
        }
    }

    /**
     * click-id 值落库：gclid=xxx; fbclid=yyy（URL 编码，≤500 字符，可查询）。
     * 空值返回 null（列留空，统计时按「未归因」处理）。
     */
    private static function clickIdValues(array $ctx): ?string
    {
        $ids = $ctx['click_ids'];
        if (!is_array($ids) || $ids === []) {
            return null;
        }
        $parts = [];
        foreach ($ids as $k => $v) {
            $parts[] = $k . '=' . rawurlencode((string) $v);
        }
        $s = implode(';', $parts);
        return strlen($s) <= 500 ? $s : substr($s, 0, 500);
    }

    public static function collect(array $in, string $siteId, array $meta = []): void
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $bot = self::botOf($ua);
        $botKind = (string) ($bot['kind'] ?? 'human');
        // PV 口径保守：只有「明确的机器（声明/官方/预览）」才从浏览量里剔除；
        // 空 UA 的埋点、以及仅缺请求头的疑似（suspect_bot）仍按人计入，避免漏计。
        // 更细的档位仍完整写进 bot_kind / crawl_kind 供统计观察。
        $isBot = self::isPvBot($botKind, $ua);
        $crawl = self::crawlKindOf($botKind);

        // 广告归因维度：Context 一次请求只算一次；取不到（如 CLI/老调用）时退回请求自带字段
        $ctx = self::contextOf($siteId);
        $row = [
            'id' => Str::shortuuid(),
            'ts' => Str::now(),
            'day' => Str::day(),
            'site_id' => $siteId,
            'session_hash' => Req::sessionHash(),
            'path' => substr((string) ($in['path'] ?? '/'), 0, 500),
            'status' => (int) ($in['status'] ?? 200),
            'referrer_host' => self::hostOf((string) ($in['referrer'] ?? '')),
            'utm_source' => $ctx['utm_source'] !== '' ? $ctx['utm_source'] : (isset($in['utm_source']) ? substr((string) $in['utm_source'], 0, 100) : null),
            'utm_medium' => $ctx['utm_medium'] !== '' ? $ctx['utm_medium'] : null,
            'utm_campaign' => $ctx['utm_campaign'] !== '' ? $ctx['utm_campaign'] : null,
            'click_id' => self::clickIdValues($ctx),
            'source_platform' => $ctx['source_platform'] !== '' ? $ctx['source_platform'] : null,
            'traffic_type' => $ctx['traffic_type'] !== '' ? $ctx['traffic_type'] : null,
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
            // 默认日志标签：机器=bot，付费流量=paid，其余=default
            'log_tag' => $isBot ? 'bot' : ((($ctx['traffic_type'] ?? '') === 'paid') ? 'paid' : 'default'),
        ];
        // 本体 / 分身 / 命中规则：由调用方（响应分发、内容变体）传入
        foreach (self::VARIANT_COLUMNS as $vk) {
            $row[$vk] = isset($meta[$vk]) && trim((string) $meta[$vk]) !== ''
                ? mb_substr((string) $meta[$vk], 0, 255)
                : null;
        }
        // 扩展点：访问事件（只能改 analytics_events 已有列，未知键会被裁掉）
        $row = (array) Hooks::filter('analytics.event', $row, ['site_id' => $siteId]);
        $row = array_intersect_key($row, array_flip(Db::columns('analytics_events')));
        try {
            Db::insert('analytics_events', $row);
        } catch (Throwable $e) {
            // 老库还没跑迁移时降级：宁可丢观测列，也不能把事件本身丢了
            foreach (['bot_kind', 'bot_platform', 'bot_score', 'crawl_kind', 'official_crawler', 'utm_medium', 'utm_campaign', 'click_id', 'source_platform', 'traffic_type', 'log_tag', 'variant_id', 'variant_name', 'variant_role', 'variant_source', 'rule_key', 'rule_text'] as $k) {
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
        self::autoPrune($siteId);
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
     * 回填本次请求的「本体 / 分身 + 命中规则」。
     * track() 在请求开头就记账，变体/响应是渲染时才定的，所以按 request_id 补写。
     */
    public static function attachDecision(string $siteId, array $meta): void
    {
        $rid = Req::requestId();
        if ($rid === '' || $meta === []) {
            return;
        }
        $set = [];
        foreach (self::VARIANT_COLUMNS as $k) {
            if (!array_key_exists($k, $meta)) {
                continue;
            }
            $set[$k] = trim((string) $meta[$k]) !== '' ? mb_substr((string) $meta[$k], 0, 255) : null;
        }
        if ($set === []) {
            return;
        }
        try {
            Db::update('analytics_events', $set, 'request_id = :rid AND site_id = :sid', ['rid' => $rid, 'sid' => $siteId]);
        } catch (Throwable $e) {
            // 老库没跑 38 迁移：日志本身已经记了，只是少了变体列
            if (class_exists('Log')) {
                Log::warn('analytics_variant_columns_missing', ['msg' => $e->getMessage()]);
            }
        }
    }

    /** 内容变体 → 日志字段：优先写受众条件组名，其次条件表达式 */
    public static function variantMeta(array $variant, string $source = 'variant'): array
    {
        $soulId = (string) ($variant['soul_id'] ?? '');
        $soulName = '';
        if ($soulId !== '') {
            try {
                $soulName = (string) (Db::val('SELECT name FROM audience_groups WHERE id = ? AND deleted_at IS NULL', [$soulId]) ?? '');
            } catch (Throwable $e) {
                $soulName = '';
            }
        }
        $rule = $soulName !== '' ? '受众条件组 ' . $soulName : '';
        if ($rule === '') {
            $conds = json_decode((string) ($variant['conditions_json'] ?? ''), true);
            if (is_array($conds) && ($conds['all'] ?? []) !== []) {
                $rule = '条件 ' . Conditions::toText($conds);
            }
        }
        return [
            'variant_id' => (string) ($variant['id'] ?? ''),
            'variant_name' => (string) ($variant['name'] ?? ''),
            'variant_role' => 'variant',
            'variant_source' => $source,
            'rule_key' => $soulId,
            'rule_text' => $rule,
        ];
    }

    /** 日志保留天数：0 = 永久（默认）；仅清明细，聚合表不动 */
    public static function retentionDays(string $siteId): int
    {
        try {
            $v = Settings::get($siteId, 'analytics_retention_days');
        } catch (Throwable $e) {
            return 0;
        }
        return max(0, min(3650, (int) ($v ?? 0)));
    }

    public static function setRetention(string $siteId, int $days): void
    {
        Settings::set($siteId, 'analytics_retention_days', max(0, min(3650, $days)));
    }

    /** 清理 N 天前的访问明细（analytics_events）；返回删除条数 */
    public static function prune(string $siteId, int $days): int
    {
        $days = max(1, min(3650, $days));
        $cutoff = gmdate('Y-m-d', time() - $days * 86400);
        try {
            $st = Db::q('DELETE FROM analytics_events WHERE site_id = ? AND day < ?', [$siteId, $cutoff]);
            return (int) $st->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** 配了保留期就每天自动清一次（第一个请求触发），0=永久不清理 */
    private static function autoPrune(string $siteId): void
    {
        try {
            $days = self::retentionDays($siteId);
            if ($days < 1) {
                return;
            }
            if ((string) (Settings::get($siteId, 'analytics_pruned_day') ?? '') === Str::day()) {
                return;
            }
            self::prune($siteId, $days);
            Settings::set($siteId, 'analytics_pruned_day', Str::day());
        } catch (Throwable $e) {
            // 清理失败不影响写入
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
/* 扩展运行时按需加载：测试/CLI 只 require app/*.php 时也能用 Hooks */
spl_autoload_register(static function (string $class): void {
    $map = [
        'Hooks' => 'Plugins/Hooks.php',
        'PluginManager' => 'Plugins/PluginManager.php',
        'PluginManifest' => 'Plugins/PluginManifest.php',
    ];
    if (isset($map[$class])) {
        $f = __DIR__ . '/' . $map[$class];
        if (is_file($f)) {
            require_once $f;
        }
    }
});