<?php
declare(strict_types=1);

/**
 * Meta（Facebook）广告一键接入：OAuth 授权 → 自动发现 Pixel → 写入站点广告配置
 *
 * 平台级凭据（.env）：
 *   META_APP_ID / META_APP_SECRET   Meta 开发者应用
 *   META_REDIRECT_URI               可选，写死回调地址（多域名部署时用）
 * 回调地址（在 Meta 应用「Facebook 登录 → 设置 → 有效 OAuth 重定向 URI」登记）：
 *   <后台域名>/admin/ads/meta/oauth/callback
 *
 * 安全：
 *  - state 为 HMAC 签名载荷（site_id + user_id + 过期时间 + 随机串），防 CSRF / 重放；
 *  - 令牌只写站点 settings，不进 URL（多 Pixel 选择页用一次性 pending 暂存）；
 *  - Graph 响应做结构校验，不信任外部输入。
 */
final class AdsMeta
{
    public const SCOPES = 'ads_read,ads_management,business_management';
    public const STATE_TTL = 900;      // 授权 state 有效期（秒）
    public const PENDING_TTL = 900;    // 多 Pixel 选择页 pending 有效期（秒）

    public const PENDING_KEY = 'ads_meta_oauth_pending';
    public const CONNECTED_KEY = 'ads_meta_connected';
    public const CONNECTED_AT_KEY = 'ads_meta_connected_at';
    public const PIXEL_NAME_KEY = 'ads_meta_pixel_name';
    public const TOKEN_EXPIRES_KEY = 'ads_meta_token_expires_at';

    /** 平台级（site_id='0'）Meta 应用凭据键：后台/MCP 可写，作为 .env 未配置时的兜底 */
    public const PLATFORM_SITE = '0';
    public const PLATFORM_APP_ID_KEY = 'meta_app_id';
    public const PLATFORM_APP_SECRET_KEY = 'meta_app_secret';
    public const PLATFORM_REDIRECT_URI_KEY = 'meta_redirect_uri';

    /** 向导第 1 步“已在 Meta 建应用”的站点级确认标志 */
    public const WIZARD_APP_READY_KEY = 'meta_wizard_app_ready';

    /** 读取站点级向导第 1 步确认标志 */
    public static function wizardAppReady(string $siteId): bool
    {
        return Settings::get($siteId, self::WIZARD_APP_READY_KEY) === '1';
    }

    /** 标记站点级向导第 1 步已完成（用户在 Meta 控制台建好了应用） */
    public static function markWizardAppReady(string $siteId): void
    {
        Settings::set($siteId, self::WIZARD_APP_READY_KEY, '1');
    }

    /** 清除站点级向导第 1 步确认标志（断开接入或重置向导时调用） */
    public static function clearWizardAppReady(string $siteId): void
    {
        Settings::del($siteId, self::WIZARD_APP_READY_KEY);
    }

    /**
     * 平台级 Meta 应用凭据读取（settings site_id='0'）。
     * 优先级：.env 已配置则 .env 赢；否则平台设置；否则空。
     * 返回值仅含「.env 未显式配置」的键对应的平台设置值（trim 后，空串表示未配）。
     */
    public static function platformSettings(): array
    {
        $g = Settings::all(self::PLATFORM_SITE);
        return [
            'meta_app_id' => trim((string) ($g[self::PLATFORM_APP_ID_KEY] ?? '')),
            'meta_app_secret' => trim((string) ($g[self::PLATFORM_APP_SECRET_KEY] ?? '')),
            'meta_redirect_uri' => trim((string) ($g[self::PLATFORM_REDIRECT_URI_KEY] ?? '')),
        ];
    }

    /**
     * 写平台级 Meta 应用凭据（site_id='0'）。
     * 语义：app_id / redirect_uri 留空 = 清空该字段（平台级无「保持原值」概念）；
     *       app_secret 留空或传回打码占位（'********'）= 保持原值（避免误清密钥），传新值 = 覆盖。
     * @param array{app_id?:string,app_secret?:string,redirect_uri?:string} $in
     * @return array 打码后的平台级配置（platformMasked 形状）
     */
    public static function setPlatform(array $in): array
    {
        $prev = self::platformSettings();
        $appId = trim((string) ($in['app_id'] ?? ''));
        $secret = trim((string) ($in['app_secret'] ?? ''));
        if ($secret === '' || $secret === '********') {
            $secret = $prev['meta_app_secret'];
        }
        $redirect = trim((string) ($in['redirect_uri'] ?? ''));
        Settings::set(self::PLATFORM_SITE, self::PLATFORM_APP_ID_KEY, $appId);
        Settings::set(self::PLATFORM_SITE, self::PLATFORM_APP_SECRET_KEY, $secret);
        Settings::set(self::PLATFORM_SITE, self::PLATFORM_REDIRECT_URI_KEY, $redirect);
        Audit::log('platform.meta_app.update', self::PLATFORM_SITE, 'settings', null, [
            'meta_app_id' => $appId !== '', 'meta_app_secret' => $secret !== '', 'meta_redirect_uri' => $redirect !== '',
        ]);
        return self::platformMasked();
    }

    /** 平台级凭据对外展示（secret 打码，不泄漏明文） */
    public static function platformMasked(): array
    {
        $p = self::platformSettings();
        $p['meta_app_secret_masked'] = $p['meta_app_secret'] !== ''
            ? (strlen($p['meta_app_secret']) <= 8
                ? str_repeat('*', strlen($p['meta_app_secret']))
                : substr($p['meta_app_secret'], 0, 3) . '******' . substr($p['meta_app_secret'], -3))
            : '';
        $p['meta_app_secret_set'] = $p['meta_app_secret'] !== '';
        return $p;
    }

    /** 当前实例 .env 里已显式配置了哪些 Meta 应用键（仅判断“是否已配”，不回显值） */
    public static function envConfigured(): array
    {
        return [
            'app_id' => trim((string) Env::get('META_APP_ID', '')) !== '',
            'app_secret' => trim((string) Env::get('META_APP_SECRET', '')) !== '',
            'redirect_uri' => trim((string) Env::get('META_REDIRECT_URI', '')) !== '',
        ];
    }

    public static function appId(): string
    {
        $env = trim((string) Env::get('META_APP_ID', ''));
        if ($env !== '') {
            return $env;
        }
        return self::platformSettings()['meta_app_id'];
    }

    public static function appSecret(): string
    {
        $env = trim((string) Env::get('META_APP_SECRET', ''));
        if ($env !== '') {
            return $env;
        }
        return self::platformSettings()['meta_app_secret'];
    }

    public static function ready(): bool
    {
        return self::appId() !== '' && self::appSecret() !== '';
    }

    /** 后台当前访问基地址（scheme://host） */
    public static function baseUrl(): string
    {
        $host = trim((string) (Req::header('host') ?? ($_SERVER['HTTP_HOST'] ?? '')));
        if ($host === '') {
            return '';
        }
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /** 固定回调路径（不随站点 slug 变化，便于在 Meta 应用里只登记一个 URI） */
    public static function callbackPath(): string
    {
        return '/admin/ads/meta/oauth/callback';
    }

    public static function redirectUri(?string $baseUrl = null): string
    {
        $explicit = trim((string) Env::get('META_REDIRECT_URI', ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $fromPlatform = self::platformSettings()['meta_redirect_uri'];
        if ($fromPlatform !== '') {
            return $fromPlatform;
        }
        $base = rtrim((string) ($baseUrl ?? self::baseUrl()), '/');
        return $base . self::callbackPath();
    }

    /* ---------------- state（签名防伪） ---------------- */

    public static function makeState(string $siteId, string $userId, ?int $now = null): string
    {
        $payload = self::b64url((string) json_encode([
            'sid' => $siteId,
            'uid' => $userId,
            'exp' => ($now ?? time()) + self::STATE_TTL,
            'n' => bin2hex(random_bytes(8)),
        ]));
        $sig = self::b64url(hash_hmac('sha256', $payload, Auth::secret(), true));
        return $payload . '.' . $sig;
    }

    /**
     * 校验 state 签名与有效期；成功返回 ['site_id' => ..., 'user_id' => ..., 'exp' => ...]，失败 null。
     */
    public static function parseState(string $state, ?int $now = null): ?array
    {
        $parts = explode('.', $state);
        if (count($parts) !== 2) {
            return null;
        }
        [$payload, $sig] = $parts;
        $expect = self::b64url(hash_hmac('sha256', $payload, Auth::secret(), true));
        if (!hash_equals($expect, $sig)) {
            return null;
        }
        $raw = self::b64urlDecode($payload);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        $sid = (string) ($data['sid'] ?? '');
        $uid = (string) ($data['uid'] ?? '');
        $exp = (int) ($data['exp'] ?? 0);
        if ($sid === '' || $uid === '' || $exp < ($now ?? time())) {
            return null;
        }
        return ['site_id' => $sid, 'user_id' => $uid, 'exp' => $exp];
    }

    public static function authorizeUrl(string $state, string $redirectUri): string
    {
        return 'https://www.facebook.com/' . Ads::META_API_VERSION . '/dialog/oauth?' . http_build_query([
            'client_id' => self::appId(),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /* ---------------- Graph 调用 ---------------- */

    /** @return array{0:int,1:string} */
    public static function httpGet(string $url): array
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "Accept: application/json\r\n",
            'ignore_errors' => true,
            'timeout' => 8,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $code = (int) $m[1];
            }
        }
        return [$code, (string) $resp];
    }

    private static function graphError(mixed $json, string $raw, string $fallback): string
    {
        if (is_array($json)) {
            $err = $json['error'] ?? null;
            if (is_array($err) && !empty($err['message'])) {
                return (string) $err['message'];
            }
        }
        $raw = trim($raw);
        return $raw !== '' ? substr($raw, 0, 200) : $fallback;
    }

    /**
     * 授权 code → 用户令牌（并尝试换长期令牌）。
     * @param callable|null $http fn(string $url): array{0:int,1:string}
     * @return array{ok:bool,token:string,expires_in:int,error:string}
     */
    public static function exchangeCode(string $code, string $redirectUri, ?callable $http = null): array
    {
        $http ??= static fn(string $url): array => self::httpGet($url);
        $ver = Ads::META_API_VERSION;

        $url = 'https://graph.facebook.com/' . $ver . '/oauth/access_token?' . http_build_query([
            'client_id' => self::appId(),
            'client_secret' => self::appSecret(),
            'redirect_uri' => $redirectUri,
            'code' => $code,
        ], '', '&', PHP_QUERY_RFC3986);
        [$c1, $b1] = $http($url);
        $j1 = json_decode($b1, true);
        $token = is_array($j1) ? (string) ($j1['access_token'] ?? '') : '';
        if ($c1 < 200 || $c1 >= 300 || $token === '') {
            return ['ok' => false, 'token' => '', 'expires_in' => 0, 'error' => self::graphError($j1, $b1, '授权码换取令牌失败')];
        }
        $expires = (int) ($j1['expires_in'] ?? 0);

        // 短效令牌 → 长期令牌（约 60 天）；失败就沿用原令牌
        $url2 = 'https://graph.facebook.com/' . $ver . '/oauth/access_token?' . http_build_query([
            'grant_type' => 'fb_exchange_token',
            'client_id' => self::appId(),
            'client_secret' => self::appSecret(),
            'fb_exchange_token' => $token,
        ], '', '&', PHP_QUERY_RFC3986);
        [$c2, $b2] = $http($url2);
        $j2 = json_decode($b2, true);
        if ($c2 >= 200 && $c2 < 300 && is_array($j2) && !empty($j2['access_token'])) {
            $token = (string) $j2['access_token'];
            $expires = (int) ($j2['expires_in'] ?? 5184000);
        }
        return ['ok' => true, 'token' => $token, 'expires_in' => $expires, 'error' => ''];
    }

    /**
     * 发现授权账户下可用的 Pixel。
     * @param callable|null $http fn(string $url): array{0:int,1:string}
     * @return array<int,array{id:string,name:string,account_id:string,account_name:string,business?:string}>
     */
    public static function discoverPixels(string $token, ?callable $http = null): array
    {
        $http ??= static fn(string $url): array => self::httpGet($url);
        $ver = Ads::META_API_VERSION;
        $base = 'https://graph.facebook.com/' . $ver;
        $auth = 'access_token=' . rawurlencode($token);
        $pixels = [];

        $add = static function (string $id, string $name, string $accountId, string $accountName) use (&$pixels): void {
            if ($id === '' || isset($pixels[$id])) {
                return;
            }
            $pixels[$id] = [
                'id' => $id,
                'name' => $name,
                'account_id' => $accountId,
                'account_name' => $accountName,
            ];
        };

        // 1) 广告账户 + 内嵌 adspixels
        $url = $base . '/me/adaccounts?' . $auth . '&limit=100&fields=' . rawurlencode('id,name,account_id,adspixels{id,name}');
        [$code, $body] = $http($url);
        $j = json_decode($body, true);
        $accounts = ($code >= 200 && $code < 300 && is_array($j) && is_array($j['data'] ?? null)) ? $j['data'] : [];
        foreach ($accounts as $acct) {
            if (!is_array($acct)) {
                continue;
            }
            $acctName = (string) ($acct['name'] ?? '');
            $acctId = (string) ($acct['account_id'] ?? preg_replace('/^act_/', '', (string) ($acct['id'] ?? '')));
            $embedded = $acct['adspixels']['data'] ?? null;
            if (!is_array($embedded)) {
                // 某些应用不返回内嵌字段 → 单独取该账户的 Pixel
                $u2 = $base . '/act_' . rawurlencode($acctId) . '/adspixels?' . $auth . '&limit=100&fields=' . rawurlencode('id,name');
                [$c2, $b2] = $http($u2);
                $j2 = json_decode($b2, true);
                $embedded = ($c2 >= 200 && $c2 < 300 && is_array($j2) && is_array($j2['data'] ?? null)) ? $j2['data'] : [];
            }
            foreach ($embedded as $px) {
                if (!is_array($px)) {
                    continue;
                }
                $add((string) ($px['id'] ?? ''), (string) ($px['name'] ?? ''), $acctId, $acctName);
            }
        }

        // 2) 业务账户（Business Manager）下的 Pixel 兜底
        if ($pixels === []) {
            $url = $base . '/me/businesses?' . $auth . '&limit=100&fields=' . rawurlencode('id,name,adspixels{id,name}');
            [$code, $body] = $http($url);
            $j = json_decode($body, true);
            $bizs = ($code >= 200 && $code < 300 && is_array($j) && is_array($j['data'] ?? null)) ? $j['data'] : [];
            foreach ($bizs as $biz) {
                if (!is_array($biz)) {
                    continue;
                }
                $bizId = (string) ($biz['id'] ?? '');
                $bizName = (string) ($biz['name'] ?? '');
                $embedded = $biz['adspixels']['data'] ?? [];
                if (!is_array($embedded)) {
                    continue;
                }
                foreach ($embedded as $px) {
                    if (!is_array($px)) {
                        continue;
                    }
                    $add((string) ($px['id'] ?? ''), (string) ($px['name'] ?? ''), $bizId, $bizName);
                }
            }
        }

        return array_values($pixels);
    }

    /* ---------------- 写入站点配置 ---------------- */

    /**
     * 一键接入写入：旧单值 settings 键保留（向后兼容），同时在 site_ad_accounts
     * 增补一个 meta 账户（同 pixel_id 去重 → 更新，不覆盖其他账户）。
     */
    public static function applyConnection(string $siteId, array $pixel, string $token, int $expiresIn = 0, ?int $now = null): void
    {
        $now ??= time();
        Settings::set($siteId, 'ads_meta_pixel_id', (string) ($pixel['id'] ?? ''));
        Settings::set($siteId, self::PIXEL_NAME_KEY, (string) ($pixel['name'] ?? ''));
        Settings::set($siteId, 'ads_meta_capi_token', $token);
        Settings::set($siteId, 'ads_meta_capi_enabled', '1');
        Settings::set($siteId, 'ads_tracking_enabled', '1');
        Settings::set($siteId, self::CONNECTED_KEY, '1');
        Settings::set($siteId, self::CONNECTED_AT_KEY, gmdate('c', $now));
        if ($expiresIn > 0) {
            Settings::set($siteId, self::TOKEN_EXPIRES_KEY, gmdate('c', $now + $expiresIn));
        }
        // 多账户：连接第二个 Pixel 是「加一个账户」，不是覆盖已有账户
        if (class_exists('Ads') && (string) ($pixel['id'] ?? '') !== '') {
            Ads::upsertAccount($siteId, 'meta', [
                'pixel_id' => (string) $pixel['id'],
                'capi_token' => $token,
                'capi_enabled' => 1,
                'label' => (string) ($pixel['name'] ?? ''),
            ]);
        }
        self::clearPending($siteId);
        Audit::log('ads.meta.oauth.connected', $siteId, 'settings', null, ['pixel_id' => (string) ($pixel['id'] ?? '')]);
    }

    /** 暂存授权结果 + 待选 Pixel（有效期 PENDING_TTL） */
    public static function savePending(string $siteId, string $token, int $expiresIn, array $pixels, ?int $now = null): void
    {
        Settings::set($siteId, self::PENDING_KEY, [
            'token' => $token,
            'expires_in' => $expiresIn,
            'pixels' => array_values($pixels),
            'exp' => ($now ?? time()) + self::PENDING_TTL,
        ]);
        Settings::set($siteId, self::CONNECTED_KEY, '0');
    }

    /** @return array{token:string,expires_in:int,pixels:array,exp:int}|null */
    public static function pending(string $siteId, ?int $now = null): ?array
    {
        $v = Settings::all($siteId)[self::PENDING_KEY] ?? null;
        if (!is_array($v)) {
            return null;
        }
        if ((int) ($v['exp'] ?? 0) < ($now ?? time())) {
            self::clearPending($siteId);
            return null;
        }
        $token = (string) ($v['token'] ?? '');
        $pixels = is_array($v['pixels'] ?? null) ? $v['pixels'] : [];
        if ($token === '' || $pixels === []) {
            return null;
        }
        return ['token' => $token, 'expires_in' => (int) ($v['expires_in'] ?? 0), 'pixels' => $pixels, 'exp' => (int) $v['exp']];
    }

    public static function clearPending(string $siteId): void
    {
        Db::q('DELETE FROM settings WHERE site_id = ? AND key = ?', [$siteId, self::PENDING_KEY]);
    }

    /** 断开一键接入（只清 Meta 字段；GA4 / Google Ads 配置保留） */
    public static function disconnect(string $siteId): void
    {
        foreach ([
            'ads_meta_pixel_id', self::PIXEL_NAME_KEY, 'ads_meta_capi_token',
            'ads_meta_capi_enabled', self::CONNECTED_KEY, self::CONNECTED_AT_KEY, self::TOKEN_EXPIRES_KEY,
        ] as $k) {
            Db::q('DELETE FROM settings WHERE site_id = ? AND key = ?', [$siteId, $k]);
        }
        Settings::set($siteId, 'ads_meta_capi_enabled', '0');
        self::clearPending($siteId);
        Audit::log('ads.meta.oauth.disconnected', $siteId, 'settings', null, []);
    }

    public static function isConnected(string $siteId): bool
    {
        $s = Settings::all($siteId);
        return !empty($s[self::CONNECTED_KEY])
            && trim((string) ($s['ads_meta_pixel_id'] ?? '')) !== ''
            && trim((string) ($s['ads_meta_capi_token'] ?? '')) !== '';
    }

    /**
     * 一键接入令牌有效期状态。一键 OAuth 给的是用户长期令牌（约 60 天）；
     * 系统用户令牌没有到期时间 → expires_at 为空，expired/soon 均为 false。
     * @return array{expires_at:string,days_left:?int,expired:bool,soon:bool}
     */
    public static function tokenState(string $siteId, ?int $now = null): array
    {
        $now ??= time();
        $iso = trim((string) (Settings::all($siteId)[self::TOKEN_EXPIRES_KEY] ?? ''));
        $ts = $iso !== '' ? strtotime($iso) : false;
        if ($ts === false) {
            return ['expires_at' => '', 'days_left' => null, 'expired' => false, 'soon' => false];
        }
        $left = (int) floor(($ts - $now) / 86400);
        return [
            'expires_at' => $iso,
            'days_left' => $left,
            'expired' => $ts <= $now,
            'soon' => $ts > $now && $left <= 7,
        ];
    }

    /**
     * 一键接入状态汇总：连接状态 + 令牌有效期 + 多账户列表。
     * @return array{connected:bool,token_state:array{expires_at:string,days_left:?int,expired:bool,soon:bool},days_left:?int,accounts:array}
     */
    public static function status(string $siteId, ?int $now = null): array
    {
        $now ??= time();
        $tokenState = self::tokenState($siteId, $now);
        $accounts = [];
        foreach (Ads::accounts($siteId, 'meta') as $a) {
            $accounts[] = [
                'id' => (string) ($a['id'] ?? ''),
                'label' => (string) ($a['label'] ?? ''),
                'pixel_id' => (string) (($a['config'] ?? [])['pixel_id'] ?? ''),
                'enabled' => (bool) ($a['enabled'] ?? true),
            ];
        }
        return [
            'connected' => self::isConnected($siteId),
            'token_state' => $tokenState,
            'days_left' => $tokenState['days_left'],
            'accounts' => $accounts,
        ];
    }

    /**
     * 扫描站点 Meta 账户令牌有效期（供 cron 告警用）。
     * 返回该站点所有 meta 账户中已过期或 7 天内到期的账户 id 列表；
     * 不自动刷新令牌（需人工重新走一键接入），只做只读检测。
     *
     * @return array{expiring:array<int,string>,expired:array<int,string>}
     *         expiring: days_left ∈ [0, 7]；expired: 已过期
     */
    public static function scanTokenExpiry(string $siteId, ?int $now = null): array
    {
        $now ??= time();
        $expiring = [];
        $expired = [];
        // 令牌过期时间存于站点 settings（ads_meta_token_expires_at），对全部 meta 账户统一适用
        $ts = self::tokenState($siteId, $now);
        if ($ts['expired']) {
            // 已过期：把所有 meta 账户列入 expired
            foreach (Ads::accounts($siteId, 'meta') as $a) {
                $expired[] = (string) ($a['id'] ?? 'legacy');
            }
            return ['expiring' => $expiring, 'expired' => $expired];
        }
        $daysLeft = $ts['days_left'];
        if ($daysLeft !== null && $daysLeft <= 7) {
            foreach (Ads::accounts($siteId, 'meta') as $a) {
                $expiring[] = (string) ($a['id'] ?? 'legacy');
            }
        }
        return ['expiring' => $expiring, 'expired' => $expired];
    }

    /* ---------------- base64url ---------------- */

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $s): string
    {
        $pad = strlen($s) % 4;
        if ($pad > 0) {
            $s .= str_repeat('=', 4 - $pad);
        }
        return (string) base64_decode(strtr($s, '-_', '+/'), true);
    }
}
