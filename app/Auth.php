<?php
declare(strict_types=1);

/* ============================================================
 * 认证 / 会话 / PAT / scope / 站点上下文
 * ============================================================ */

final class Auth
{
    public const COOKIE = 'ac_session';
    private static ?array $user = null;
    private static bool $resolved = false;

    public static function secret(): string
    {
        return Env::get('APP_SECRET', 'dev-only-change-me');
    }

    public static function hashPassword(string $password): string
    {
        // 优先 argon2id；PHP 构建不支持时回落 bcrypt（同样是强哈希，不是明文降级）
        // threads 必须为 1：PHP 8.5 起，非线程安全（NTS）构建的 argon2 实现会拒绝 threads != 1 并抛 ValueError，
        // 表现为注册接口 500；本机 PHP 8.3.12 NTS 尚能接受 threads=2，故该问题只在 8.5+ 暴露。
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 1]);
        }
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public static function publicUser(?array $u): ?array
    {
        if ($u === null) {
            return null;
        }
        return ['id' => $u['id'], 'email' => $u['email'], 'name' => $u['name'], 'role' => $u['role']];
    }

    public static function user(): ?array
    {
        if (self::$resolved) {
            return self::$user;
        }
        self::$resolved = true;
        $token = Req::cookie(self::COOKIE);
        if (!$token) {
            return self::$user = null;
        }
        $hash = hash('sha256', $token);
        $row = Db::one(
            'SELECT s.id AS sid, s.expires_at, u.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ?',
            [$hash]
        );
        if (!$row || $row['expires_at'] < Str::now()) {
            return self::$user = null;
        }
        self::$user = $row;
        return self::$user;
    }

    public static function id(): ?string
    {
        return self::user()['id'] ?? null;
    }

    public static function requireUser(): array
    {
        $u = self::user();
        if ($u === null) {
            if (str_starts_with(Req::path(), '/api/')) {
                Res::err('UNAUTHENTICATED', '未登录', 401);
            }
            Res::redirect('/login?next=' . urlencode(Req::path()));
        }
        return $u;
    }

    public static function startSession(string $userId): string
    {
        $token = Str::rand(32);
        Db::insert('sessions', [
            'id' => Str::shortuuid(),
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 14),
            'ip_hash' => Req::ipHash(),
            'ua_hash' => substr(hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 32),
            'created_at' => Str::now(),
        ]);
        $secure = (($_SERVER['HTTPS'] ?? '') === 'on') || Env::bool('COOKIE_SECURE', false);
        setcookie(self::COOKIE, $token, [
            'expires' => time() + 86400 * 14,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $secure,
        ]);
        return $token;
    }

    public static function logout(): void
    {
        $token = Req::cookie(self::COOKIE);
        if ($token) {
            Db::q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
        }
        setcookie(self::COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }

    /**
     * 生成一次性魔法登录链接（HMAC 签名 + 短 TTL + 单次使用 + 绑定用户/站点）。
     * 智能体接入场景：让终端用户开一个链接即自动登录后台，再顺路完成 Meta 一键授权，全程零密码。
     * @param string $userId  要登录的用户
     * @param string $next    登录后跳转的站内相对路径（如 /admin/s/{slug}/ads/meta/oauth/start）
     * @param int    $ttlSec  有效期（秒），默认 15 分钟
     * @return array{token:string,ttl_sec:int,next:string}
     */
    public static function magicLink(string $userId, string $next = '', int $ttlSec = 900): array
    {
        $next = $next !== '' && str_starts_with($next, '/') ? $next : '';
        $token = Str::rand(28);
        $sig = hash_hmac('sha256', $userId . '|' . $next . '|' . $token, self::secret());
        Settings::set('0', 'magic_link', [
            'token' => $token,
            'sig' => $sig,
            'user_id' => $userId,
            'next' => $next,
            'used' => false,
            'created_at' => Str::now(),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + $ttlSec),
        ]);
        return ['token' => $token, 'ttl_sec' => $ttlSec, 'next' => $next];
    }

    /**
     * 校验并消费一个魔法登录链接（单次使用）。成功返回 [userId, next]，失败抛 4xx。
     */
    public static function consumeMagicLink(string $token): array
    {
        $row = Settings::all('0')['magic_link'] ?? null;
        if (!is_array($row) || trim((string) ($row['token'] ?? '')) === '') {
            throw new HttpError('链接不存在或已失效，请重新生成', 400, 'MAGIC_LINK_INVALID');
        }
        $expectSig = hash_hmac('sha256', (string) ($row['user_id'] ?? '') . '|' . (string) ($row['next'] ?? '') . '|' . $token, self::secret());
        if (!hash_equals((string) ($row['sig'] ?? ''), $expectSig) || (string) ($row['token'] ?? '') !== $token) {
            throw new HttpError('链接签名校验失败', 400, 'MAGIC_LINK_INVALID');
        }
        if (!empty($row['used'])) {
            throw new HttpError('链接已被使用，请重新生成', 410, 'MAGIC_LINK_USED');
        }
        $exp = strtotime((string) ($row['expires_at'] ?? ''));
        if ($exp === false || $exp < time()) {
            throw new HttpError('链接已过期，请重新生成', 410, 'MAGIC_LINK_EXPIRED');
        }
        $userId = (string) ($row['user_id'] ?? '');
        $u = Db::one('SELECT id FROM users WHERE id = ? AND status = ?', [$userId, 'active']);
        if ($u === null) {
            throw new HttpError('账号不可用', 403, 'MAGIC_LINK_USER_INVALID');
        }
        Settings::set('0', 'magic_link', [...$row, 'used' => true, 'used_at' => Str::now()]);
        return [$userId, (string) ($row['next'] ?? '')];
    }

    public static function csrf(): string
    {
        $s = Db::one('SELECT id FROM sessions WHERE token_hash = ?', [hash('sha256', (string) Req::cookie(self::COOKIE))]);
        return $s ? hash_hmac('sha256', $s['id'], self::secret()) : '';
    }

    public static function assertCsrf(): void
    {
        $given = (string) (Req::input('_csrf') ?? Req::header('x-csrf-token') ?? '');
        if ($given === '' || !hash_equals(self::csrf(), $given)) {
            throw new HttpError('表单已过期，请刷新页面后重试', 403, 'CSRF_INVALID');
        }
    }

    /** 注册：一次建出 user + site + 默认集合，避免出现"有账号没有站"的空态 */
    public static function register(string $email, string $password, string $siteName, ?string $inviteCode = null): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpError('邮箱格式不正确', 422, 'INVALID_EMAIL');
        }
        if (mb_strlen($password) < 12) {
            throw new HttpError('密码至少 12 位', 422, 'WEAK_PASSWORD');
        }
        if (preg_match('/^(password|123456|qwerty|admin)/i', $password)) {
            throw new HttpError('密码过于简单', 422, 'WEAK_PASSWORD');
        }
        $open = Env::bool('REGISTRATION_OPEN', true);
        $count = (int) Db::val('SELECT COUNT(*) FROM users');
        if (!$open && $count > 0) {
            $expected = Env::get('INVITE_CODE', '');
            if ($expected === '' || !hash_equals($expected, (string) $inviteCode)) {
                throw new HttpError('当前未开放注册，请使用邀请码', 403, 'REGISTRATION_CLOSED');
            }
        }
        if (Db::one('SELECT id FROM users WHERE lower(email) = ?', [$email])) {
            throw new HttpError('该邮箱无法注册，请更换或直接登录', 409, 'EMAIL_UNAVAILABLE');
        }

        return Db::tx(function () use ($email, $password, $siteName) {
            $userId = Str::shortuuid();
            Db::insert('users', [
                'id' => $userId,
                'email' => $email,
                'password_hash' => self::hashPassword($password),
                'name' => explode('@', $email)[0],
                'role' => 'owner',
                'status' => 'active',
                'created_at' => Str::now(),
            ]);
            $site = Sites::create($userId, $siteName !== '' ? $siteName : '我的站点');
            self::startSession($userId);
            Audit::log('user.register', $site['id'], 'user', $userId, ['email' => $email]);
            return ['user_id' => $userId, 'site' => $site];
        });
    }

    public static function login(string $email, string $password): array
    {
        Rate::assert('login:ip:' . Req::ipHash(), 5, 900, '尝试次数过多，请 15 分钟后再试');
        Rate::assert('login:email:' . strtolower($email), 10, 900, '尝试次数过多，请 15 分钟后再试');
        $u = Db::one('SELECT * FROM users WHERE lower(email) = ?', [strtolower(trim($email))]);
        // 统一响应，避免邮箱枚举
        if (!$u || !password_verify($password, $u['password_hash'])) {
            Log::warn('login.failed', ['email_hash' => substr(hash('sha256', strtolower($email)), 0, 16)]);
            throw new HttpError('邮箱或密码不正确', 401, 'BAD_CREDENTIALS');
        }
        if ($u['status'] !== 'active') {
            throw new HttpError('账号已停用', 403, 'ACCOUNT_DISABLED');
        }
        self::startSession($u['id']);
        Audit::log('user.login', null, 'user', $u['id']);
        return $u;
    }

    /* ---------------- PAT：创建时绑站，禁止跨站 ---------------- */

    public static function createPat(string $userId, string $siteId, string $name, array $scopes, ?int $ttlDays = null): array
    {
        Membership::assert($userId, $siteId);
        $raw = 'ac_pat_' . Str::rand(24);
        Db::insert('api_tokens', [
            'id' => Str::shortuuid(),
            'user_id' => $userId,
            'site_id' => $siteId,
            'name' => $name,
            'token_hash' => hash('sha256', $raw),
            'scopes_json' => json_encode(array_values($scopes)),
            'expires_at' => $ttlDays ? gmdate('Y-m-d\TH:i:s\Z', time() + $ttlDays * 86400) : null,
            'created_at' => Str::now(),
        ]);
        return ['token' => $raw, 'site_id' => $siteId, 'scopes' => array_values($scopes)];
    }

    /** Bearer 鉴权：返回 ['user_id','site_id','scopes'] */
    public static function bearer(): ?array
    {
        $h = (string) Req::header('authorization');
        if (!str_starts_with($h, 'Bearer ')) {
            return null;
        }
        $raw = substr($h, 7);
        $row = Db::one('SELECT * FROM api_tokens WHERE token_hash = ?', [hash('sha256', $raw)]);
        if (!$row) {
            return null;
        }
        if ($row['expires_at'] !== null && $row['expires_at'] < Str::now()) {
            return null;
        }
        Db::q('UPDATE api_tokens SET last_used_at = ? WHERE id = ?', [Str::now(), $row['id']]);
        return [
            'user_id' => $row['user_id'],
            'site_id' => $row['site_id'],
            'scopes' => json_decode($row['scopes_json'], true) ?: [],
            'token_id' => $row['id'],
        ];
    }
}

final class Scope
{
    public const ALL = [
        'content:read', 'content:read_drafts', 'content:write', 'content:publish',
        'media:read', 'media:write', 'schema:read', 'schema:write',
        'site:read', 'site:write', 'domain:write', 'analytics:read', 'logs:read',
        'reports:read', 'reports:write', 'admin',
    ];

    public static function assert(array $scopes, string $need): void
    {
        // 空 scope 表示只校验令牌有效性（如 whoami 自助接口），不要求具体权限
        if ($need === '') {
            return;
        }
        if (in_array('admin', $scopes, true) || in_array($need, $scopes, true)) {
            return;
        }
        throw new HttpError('权限不足：需要 ' . $need, 403, 'INSUFFICIENT_SCOPE');
    }
}

final class Membership
{
    public static function assert(string $userId, string $siteId): array
    {
        $site = Db::one(
            'SELECT s.* FROM sites s JOIN site_members m ON m.site_id = s.id
             WHERE s.id = ? AND m.user_id = ? AND s.deleted_at IS NULL',
            [$siteId, $userId]
        );
        if (!$site) {
            throw new HttpError('站点不存在或无权访问', 404, 'SITE_NOT_FOUND');
        }
        return $site;
    }

    public static function sitesOf(string $userId): array
    {
        return Db::all(
            'SELECT s.*, (SELECT hostname FROM domains d WHERE d.site_id = s.id AND d.is_primary = 1) AS primary_host
             FROM sites s JOIN site_members m ON m.site_id = s.id
             WHERE m.user_id = ? AND s.deleted_at IS NULL ORDER BY s.created_at ASC',
            [$userId]
        );
    }
}

/** 站点上下文：URL slug / X-Site-Id，缺失一律 400，绝不默认第一个站 */
final class SiteContext
{
    public static function resolve(string $key, ?string $userId = null): array
    {
        $userId ??= (string) Auth::id();
        if ($userId === '') {
            throw new HttpError('未登录', 401, 'UNAUTHENTICATED');
        }
        $site = Db::one(
            'SELECT s.* FROM sites s JOIN site_members m ON m.site_id = s.id
             WHERE (s.slug = ? OR s.id = ?) AND m.user_id = ? AND s.deleted_at IS NULL',
            [$key, $key, $userId]
        );
        if (!$site) {
            throw new HttpError('站点不存在或无权访问', 404, 'SITE_NOT_FOUND');
        }
        return $site;
    }

    public static function fromHeaderOrFail(?string $userId = null): array
    {
        $key = Req::header('x-site-id') ?? Req::query('site_id');
        if (!$key) {
            throw new HttpError('缺少站点上下文 X-Site-Id', 400, 'SITE_CONTEXT_REQUIRED');
        }
        return self::resolve((string) $key, $userId);
    }

    /** 按 Host 头解析前台站点（带代理透传头兜底，支持大小写/端口/尾部点） */
    public static function byHost(string $host): ?array
    {
        foreach (self::hostCandidates($host) as $h) {
            $site = Db::one(
                'SELECT s.* FROM sites s JOIN domains d ON d.site_id = s.id
                 WHERE d.hostname = ? AND s.deleted_at IS NULL AND s.status = ?',
                [$h, 'active']
            );
            if ($site) {
                return $site;
            }
        }
        return null;
    }

    /**
     * 候选主机名：真实 Host 优先，其次代理/隧道透传头。
     * VPN、CDN、Cloudflare for SaaS、nginx 反代都可能把 Host 改成回源地址，
     * 此时原始域名通常在 X-Forwarded-Host / X-Original-Host / Forwarded 里。
     * @return string[]
     */
    private static function hostCandidates(string $host): array
    {
        $values = [$host];
        foreach (['x-forwarded-host', 'x-original-host', 'x-host', 'forwarded'] as $hdr) {
            $v = Req::header($hdr);
            if ($v !== null && $v !== '') {
                $values[] = $v;
            }
        }

        // Forwarded 里的 host= 需要单独抽出来，再统一拆分处理
        $parts = [];
        foreach ($values as $v) {
            $parts[] = $v;
            if (preg_match_all('/host=("?)([^;,"]+)\1/i', $v, $mm)) {
                foreach ($mm[2] as $p) {
                    $parts[] = $p;
                }
            }
        }

        $out = [];
        foreach ($parts as $value) {
            foreach (explode(',', $value) as $one) {
                $one = trim($one);
                if ($one === '') {
                    continue;
                }
                $h = strtolower($one);
                if (str_contains($h, ':')) {
                    $h = explode(':', $h)[0]; // 去掉端口
                }
                $h = rtrim($h, '.');
                if ($h !== '' && filter_var($h, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && !in_array($h, $out, true)) {
                    $out[] = $h;
                }
            }
        }
        return $out;
    }

    /**
     * 是否本站自身域名（主域名 / 本地开发地址）。
     * 未绑定任何站点的第三方域名不在此列：那类请求一律给产品落地页，
     * 不能因为访客手里恰好带着登录 cookie 就把他弹到 /admin。
     */
    public static function isSystemHost(string $host): bool
    {
        $host = self::bareHost($host);
        if ($host === '') {
            return false;
        }
        foreach (self::systemHosts() as $one) {
            if ($host === $one || str_ends_with($host, '.' . $one)) {
                return true;
            }
        }
        return false;
    }

    /** 归一化主机名：小写、去端口、去尾部点；非法返回空串 */
    private static function bareHost(string $host): string
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return '';
        }
        if (preg_match('/^\[([0-9a-f:.]+)\](?::\d+)?$/', $host, $m)) {
            $host = $m[1];
        } elseif (str_contains($host, ':')) {
            $host = (string) strtok($host, ':');
        }
        $host = rtrim($host, '.');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }
        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? $host : '';
    }

    /** 本站域名候选：APP_URL 的 host 与 SITE_BASE_DOMAIN */
    private static function systemHosts(): array
    {
        $out = [];
        $appUrl = (string) (Env::get('APP_URL') ?? '');
        if ($appUrl !== '') {
            $h = self::bareHost((string) parse_url($appUrl, PHP_URL_HOST));
            if ($h !== '') {
                $out[] = $h;
            }
        }
        $base = (string) (Env::get('SITE_BASE_DOMAIN') ?? '');
        if ($base !== '') {
            $h = self::bareHost($base);
            if ($h !== '') {
                $out[] = $h;
            }
        }
        return array_values(array_unique($out));
    }
}
