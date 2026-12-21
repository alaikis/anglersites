<?php
declare(strict_types=1);

/**
 * 广告投放跟踪（Google Ads + Meta/Facebook）：站点配置读取、同意门控、
 * 转化事件持久化与服务端转发（Meta Conversions API + GA4 Measurement Protocol）。
 *
 * 合规红线：
 *  - 总开关 ads_tracking_enabled 关闭时，不加载/不收集任何跟踪；
 *  - ads_require_consent 开启时，未同意不注入像素/gtag；
 *  - 转发前对 email/phone 做 SHA-256 哈希，不明文传输 PII；
 *  - 客户端像素与服务端转发共用 event_id，平台据此去重。
 */
final class Ads
{
    public const META_API_VERSION = 'v19.0';
    public const GA4_MP_ENDPOINT = 'https://www.google-analytics.com/mp/collect';
    /** Google Ads 转化端点（gtag 同端点，client 像素与服务端共用 event_id 去重） */
    public const GOOGLE_ADS_ENDPOINT = 'https://www.google.com/rpcs/pagead/conversion';

    /**
     * 多账户视图：顶层单值键（meta_pixel_id 等）保留旧 settings 值，向后兼容旧读取方
     * （_ads_head.php / MCP / Admin）；accounts = 启用账户列表（账户表行 + legacy 回退）。
     * 单值键不再被账户表覆盖：账户表只管 fan-out，旧 settings 键仍是「首个账户」的权威。
     */
    public static function config(string $siteId): array
    {
        $s = Settings::all($siteId);
        $get = static fn(string $k, string $d = ''): string => trim((string) ($s[$k] ?? '')) !== '' ? trim((string) ($s[$k] ?? '')) : $d;
        $flag = static fn(string $k, bool $d = false): bool => array_key_exists($k, $s) ? ((string) $s[$k] === '1') : $d;
        $cfg = [
            'enabled' => $flag('ads_tracking_enabled', false),
            'require_consent' => $flag('ads_require_consent', true),
            'meta_pixel_id' => $get('ads_meta_pixel_id'),
            'meta_capi_token' => $get('ads_meta_capi_token'),
            'meta_capi_enabled' => $flag('ads_meta_capi_enabled', false),
            'meta_test_event_code' => $get('ads_meta_test_event_code'),
            'ga4_id' => $get('ads_ga4_id'),
            'ga4_api_secret' => $get('ads_ga4_api_secret'),
            'google_ads_id' => $get('ads_google_ads_id'),
            'google_ads_label' => $get('ads_google_ads_label'),
            'accounts' => self::enabledAccounts($siteId),
        ];
        return $cfg;
    }

    public static function isEnabled(string $siteId): bool
    {
        return self::config($siteId)['enabled'];
    }

    /**
     * 多账户：列出站点广告账户（site_ad_accounts）+ 旧单值 settings 回退（同 account_key 去重）。
     * 账户表行由 upsertAccount / AdsMeta::applyConnection / MCP 显式写入；
     * 旧站点没账户行时，旧 settings 键派生为「legacy」虚拟账户，保证零迁移向后兼容。
     * @param string|null $platform meta | ga4 | google_ads；null 取全部
     * @return array<int,array<string,mixed>> 每行含 id/site_id/platform/label/enabled/config/account_key
     */
    public static function accounts(string $siteId, ?string $platform = null): array
    {
        if (!self::tableExists('site_ad_accounts')) {
            return [];
        }
        $rows = $platform === null
            ? Db::all('SELECT * FROM site_ad_accounts WHERE site_id = ? ORDER BY priority ASC, created_at ASC', [$siteId])
            : Db::all('SELECT * FROM site_ad_accounts WHERE site_id = ? AND platform = ? ORDER BY priority ASC, created_at ASC', [$siteId, $platform]);
        $out = [];
        $seenKeys = [];
        foreach ($rows as $r) {
            $r = self::shapeAccount($r);
            if (($r['enabled'] ?? true) === false) {
                continue;
            }
            $out[] = $r;
            $seenKeys[(string) ($r['account_key'] ?? '')] = true;
        }
        // 旧 settings 回退：legacy 虚拟账户与表行按 account_key 去重（同像素不重复 fan-out）
        $legacyPlatforms = $platform === null ? ['meta', 'ga4', 'google_ads'] : [$platform];
        foreach ($legacyPlatforms as $lp) {
            $legacy = self::legacyAccount($siteId, $lp);
            if ($legacy !== null && !isset($seenKeys[(string) $legacy['account_key']])) {
                $out[] = $legacy;
            }
        }
        usort($out, static fn(array $a, array $b): int =>
            (int) $a['priority'] <=> (int) $b['priority']
            ?: strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
        return $out;
    }

    /**
     * 启用账户（fan-out 目标）：enabled=1 的账户表行 + legacy 回退（按 account_key 去重，不写库）。
     * collect 用它逐账户转发；旧站点无账户表时自动回退旧配置，行为不变。
     */
    public static function enabledAccounts(string $siteId, ?string $platform = null): array
    {
        return self::accounts($siteId, $platform);
    }

    /** 旧单值 settings 键 → 虚拟账户行（仅当配置完整时） */
    private static function legacyAccount(string $siteId, string $platform): ?array
    {
        $s = Settings::all($siteId);
        $g = static fn(string $k): string => trim((string) ($s[$k] ?? ''));
        if ($platform === 'meta') {
            $cfg = ['pixel_id' => $g('ads_meta_pixel_id'), 'capi_token' => $g('ads_meta_capi_token'), 'capi_enabled' => ((string) ($s['ads_meta_capi_enabled'] ?? '0')) === '1', 'test_event_code' => $g('ads_meta_test_event_code')];
            if ($cfg['pixel_id'] === '' || $cfg['capi_token'] === '' || !$cfg['capi_enabled']) {
                return null;
            }
        } elseif ($platform === 'ga4') {
            $cfg = ['ga4_id' => $g('ads_ga4_id'), 'api_secret' => $g('ads_ga4_api_secret')];
            if ($cfg['ga4_id'] === '' || $cfg['api_secret'] === '') {
                return null;
            }
        } else {
            $cfg = ['customer_id' => $g('ads_google_ads_id'), 'conversion_label' => $g('ads_google_ads_label')];
            if ($cfg['customer_id'] === '') {
                return null;
            }
        }
        return [
            'id' => 'legacy',
            'site_id' => $siteId,
            'platform' => $platform,
            'label' => 'legacy',
            'account_key' => self::dedupKey($platform, $cfg),
            'enabled' => true,
            'priority' => 100,
            'config' => $cfg,
        ];
    }

    /**
     * 单账户视图：优先取账户表行；未找到且 $legacy=true 时回退旧单值 settings 键。
     * @return array{platform:string,config:array}|null
     */
    public static function account(string $siteId, string $accountId, bool $legacy = false): ?array
    {
        if ($accountId !== 'legacy' && self::tableExists('site_ad_accounts')) {
            $row = Db::one('SELECT * FROM site_ad_accounts WHERE site_id = ? AND id = ?', [$siteId, $accountId]);
            if ($row !== null) {
                return self::shapeAccount($row);
            }
        }
        if ($legacy) {
            return self::legacyAccount($siteId, 'meta');
        }
        return null;
    }

    /**
     * 创建/更新账户。$data 支持 label/enabled/priority + 平台字段
     * （pixel_id/capi_token/capi_enabled/test_event_code/ga4_id/api_secret/customer_id/conversion_label）。
     * dedup：同平台下 platform 专属键（meta=pixel_id、ga4=ga4_id、google_ads=customer_id+label）已存在则更新。
     */
    public static function upsertAccount(string $siteId, string $platform, array $data, ?string $id = null): array
    {
        if (!self::tableExists('site_ad_accounts')) {
            throw new RuntimeException('site_ad_accounts 表不存在（未跑 31 迁移）');
        }
        $platform = (string) $platform;
        if (!in_array($platform, ['meta', 'ga4', 'google_ads'], true)) {
            throw new InvalidArgumentException('unknown ad platform: ' . $platform);
        }
        $cfg = self::accountConfig($platform, $data);
        $dedupKey = self::dedupKey($platform, $cfg);
        $now = Str::now();

        $existing = $id !== null ? Db::one('SELECT * FROM site_ad_accounts WHERE site_id = ? AND id = ?', [$siteId, $id]) : null;
        if ($existing !== null) {
            $cfg = self::accountConfig($platform, $cfg + $data);
            $dedupKey = self::dedupKey($platform, $cfg);
            $row = [
                'platform' => $platform,
                'label' => (string) ($data['label'] ?? $existing['label'] ?? ''),
                'account_key' => $dedupKey,
                'config_json' => json_encode($cfg, JSON_UNESCAPED_UNICODE),
                'enabled' => isset($data['enabled']) ? ((int) (int) $data['enabled']) : (int) $existing['enabled'],
                'priority' => isset($data['priority']) ? (int) $data['priority'] : (int) $existing['priority'],
                'updated_at' => $now,
            ];
            Db::q('UPDATE site_ad_accounts SET platform=?, label=?, account_key=?, config_json=?, enabled=?, priority=?, updated_at=? WHERE id = ? AND site_id = ?',
                [$row['platform'], $row['label'], $row['account_key'], $row['config_json'], $row['enabled'], $row['priority'], $now, (string) $existing['id'], $siteId]);
            $out = Db::one('SELECT * FROM site_ad_accounts WHERE id = ?', [(string) $existing['id']]);
            Audit::log('site.ad_account.update', $siteId, 'site_ad_accounts', (string) $existing['id'], ['platform' => $platform]);
            return self::shapeAccount($out);
        }

        $dup = Db::one('SELECT * FROM site_ad_accounts WHERE site_id = ? AND platform = ? AND account_key = ?', [$siteId, $platform, $dedupKey]);
        if ($dup !== null) {
            $cfg = self::accountConfig($platform, array_intersect_key($data, ['label' => 1, 'enabled' => 1, 'priority' => 1, 'pixel_id' => 1, 'capi_token' => 1, 'capi_enabled' => 1, 'test_event_code' => 1, 'ga4_id' => 1, 'api_secret' => 1, 'customer_id' => 1, 'conversion_label' => 1]) + $cfg);
            Db::q('UPDATE site_ad_accounts SET label = ?, config_json = ?, enabled = ?, priority = ?, updated_at = ? WHERE id = ?',
                [(string) ($data['label'] ?? $dup['label']), json_encode($cfg, JSON_UNESCAPED_UNICODE),
                 isset($data['enabled']) ? (int) $data['enabled'] : (int) $dup['enabled'],
                 isset($data['priority']) ? (int) $data['priority'] : (int) $dup['priority'], $now, (string) $dup['id']]);
            $out = Db::one('SELECT * FROM site_ad_accounts WHERE id = ?', [(string) $dup['id']]);
            Audit::log('site.ad_account.upsert', $siteId, 'site_ad_accounts', (string) $dup['id'], ['platform' => $platform]);
            return self::shapeAccount($out);
        }

        $newId = Str::shortuuid();
        Db::insert('site_ad_accounts', [
            'id' => $newId,
            'site_id' => $siteId,
            'platform' => $platform,
            'label' => (string) ($data['label'] ?? ''),
            'account_key' => $dedupKey,
            'config_json' => json_encode($cfg, JSON_UNESCAPED_UNICODE),
            'enabled' => isset($data['enabled']) ? (int) $data['enabled'] : 1,
            'priority' => isset($data['priority']) ? (int) $data['priority'] : 100,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Audit::log('site.ad_account.create', $siteId, 'site_ad_accounts', $newId, ['platform' => $platform]);
        return self::shapeAccount(Db::one('SELECT * FROM site_ad_accounts WHERE id = ?', [$newId]));
    }

    /** 停用账户（保留行，enabled=0）；$id 为空时停用该站点全部账户 */
    public static function disableAccount(string $siteId, ?string $id = null): void
    {
        if (!self::tableExists('site_ad_accounts')) {
            return;
        }
        if ($id !== null && $id !== '') {
            Db::q('UPDATE site_ad_accounts SET enabled = 0, updated_at = ? WHERE id = ? AND site_id = ?', [Str::now(), $id, $siteId]);
        } else {
            Db::q('UPDATE site_ad_accounts SET enabled = 0, updated_at = ? WHERE site_id = ?', [Str::now(), $siteId]);
        }
        Audit::log('site.ad_account.disable', $siteId, 'site_ad_accounts', $id ?? '*', []);
    }

    /** 物理删除账户 */
    public static function deleteAccount(string $siteId, string $accountId): void
    {
        Db::q('DELETE FROM site_ad_accounts WHERE site_id = ? AND id = ?', [$siteId, $accountId]);
        Audit::log('site.ad_account.delete', $siteId, 'site_ad_accounts', $accountId, []);
    }

    /* ---------------- 多账户内部工具 ---------------- */

    private static function tableExists(string $table): bool
    {
        try {
            Db::q("SELECT 1 FROM {$table} LIMIT 1", []);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function dedupKey(string $platform, array $cfg): string
    {
        return match ($platform) {
            'meta' => 'pixel:' . (string) ($cfg['pixel_id'] ?? ''),
            'ga4' => 'ga4:' . (string) ($cfg['ga4_id'] ?? ''),
            'google_ads' => 'aw:' . (string) ($cfg['customer_id'] ?? '') . '/' . (string) ($cfg['conversion_label'] ?? ''),
            default => 'unknown',
        };
    }

    /** 平台字段归一（缺省空值） */
    private static function accountConfig(string $platform, array $data): array
    {
        $g = static fn(string $k): string => trim((string) ($data[$k] ?? ''));
        if ($platform === 'meta') {
            return [
                'pixel_id' => $g('pixel_id'),
                'capi_token' => $g('capi_token'),
                'capi_enabled' => (string) ($data['capi_enabled'] ?? '1') === '0' ? false : true,
                'test_event_code' => $g('test_event_code'),
            ];
        }
        if ($platform === 'ga4') {
            return ['ga4_id' => $g('ga4_id'), 'api_secret' => $g('api_secret')];
        }
        return ['customer_id' => $g('customer_id'), 'conversion_label' => $g('conversion_label')];
    }

    private static function shapeAccount(array $row): array
    {
        $cfg = json_decode((string) ($row['config_json'] ?? '{}'), true) ?: [];
        $row['config'] = $cfg;
        $row['enabled'] = (int) ($row['enabled'] ?? 1) === 1;
        $row['priority'] = (int) ($row['priority'] ?? 100);
        unset($row['config_json']);
        return $row;
    }

    public static function consentRequired(string $siteId): bool
    {
        return self::config($siteId)['require_consent'];
    }

    /** 事件 ID：name-shortuuid，客户端像素与服务端转发共用，平台据此去重 */
    public static function newEventId(string $name): string
    {
        $n = preg_replace('/[^A-Za-z0-9_]/', '', $name);
        return ($n !== '' ? $n : 'event') . '-' . Str::shortuuid();
    }

    /**
     * PII 归一 + SHA-256：email 转小写去空格；phone 去非数字（可带国家码）。
     * 输出仅含已哈希字段，不明文传输。
     */
    public static function hashUser(array $user): array
    {
        $out = [];
        if (!empty($user['email'])) {
            $e = strtolower(preg_replace('/\s+/', '', (string) $user['email']));
            if ($e !== '') {
                $out['em'] = hash('sha256', $e);
            }
        }
        if (!empty($user['phone'])) {
            $p = preg_replace('/[^0-9+]/', '', (string) $user['phone']);
            $p = ltrim($p, '+');
            if ($p !== '') {
                $out['ph'] = hash('sha256', $p);
            }
        }
        if (!empty($user['external_id'])) {
            $out['external_id'] = hash('sha256', (string) $user['external_id']);
        }
        return $out;
    }

    /**
     * Meta CAPI user_data 归一：PII 哈希 + 透传浏览器/点击标识（fbp/fbc）+ 服务端补 IP/UA。
     * fbp/fbc 是 Meta 自己的浏览器/点击标识，无需哈希；格式不合法直接丢弃。
     */
    public static function metaUserData(array $user): array
    {
        $out = self::hashUser($user);
        foreach (['fbp', 'fbc'] as $k) {
            $v = trim((string) ($user[$k] ?? ''));
            if ($v !== '' && preg_match('/^fb\.\d+\.\d+\.[A-Za-z0-9._\-]+$/', $v)) {
                $out[$k] = $v;
            }
        }
        $ip = Req::ip();
        if ($ip !== '' && $ip !== '0.0.0.0' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $out['client_ip_address'] = $ip;
        }
        $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua !== '') {
            $out['client_user_agent'] = substr($ua, 0, 500);
        }
        return $out;
    }

    /**
     * 持久化一条转化事件（pending），返回行 id。
     * 增强列：$accountId（多账户归属）、$logTag（默认标签，可配）、$referer、
     * 快照关联（$snapshot + $snapshotType：page=element_revisions.id / asset=media_assets.id）。
     */
    public static function record(string $siteId, string $platform, string $eventName, string $eventId, array $payload, array $user, ?string $accountId = null, string $logTag = '', array $snapshot = []): string
    {
        $id = Str::shortuuid();
        $row = [
            'id' => $id,
            'site_id' => $siteId,
            'platform' => $platform,
            'event_name' => $eventName,
            'event_id' => $eventId,
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'user_json' => json_encode($user, JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => Str::now(),
            'account_id' => $accountId !== null && $accountId !== '' ? $accountId : null,
            'log_tag' => $logTag !== '' ? $logTag : self::defaultLogTag($siteId),
            'referer' => self::currentReferer(),
            'is_snapshot' => $snapshot !== [] ? 1 : 0,
            'snapshot_id' => $snapshot !== [] ? trim((string) ($snapshot['id'] ?? '')) : null,
            'snapshot_type' => $snapshot !== [] ? trim((string) ($snapshot['type'] ?? '')) : null,
        ];
        try {
            Db::insert('ads_events', $row);
        } catch (Throwable) {
            // 老库没跑 31 迁移时降级：丢增强列，保事件本身
            foreach (['account_id', 'log_tag', 'referer', 'is_snapshot', 'snapshot_id', 'snapshot_type'] as $k) {
                unset($row[$k]);
            }
            Db::insert('ads_events', $row);
        }
        return $id;
    }

    /** 默认 log 标签（站点可配 ads_log_tag；未配置时为空串，事件行 log_tag 落空） */
    public static function defaultLogTag(string $siteId): string
    {
        return trim((string) (Settings::all($siteId)['ads_log_tag'] ?? ''));
    }

    private static function currentReferer(): ?string
    {
        $r = trim((string) (Req::header('referer') ?? ''));
        if ($r === '') {
            return null;
        }
        return substr($r, 0, 1000);
    }

    public static function markSent(string $rowId, int $code, string $body): void
    {
        Db::q('UPDATE ads_events SET status=?, response_code=?, response_body=?, sent_at=?, attempts=attempts+1 WHERE id=?', ['sent', $code, substr($body, 0, 2000), Str::now(), $rowId]);
    }

    public static function markFailed(string $rowId, int $code, string $body): void
    {
        Db::q('UPDATE ads_events SET status=?, response_code=?, response_body=?, attempts=attempts+1 WHERE id=?', ['failed', $code, substr($body, 0, 2000), $rowId]);
    }

    /**
     * 转发一条事件到其平台（meta→CAPI，ga4→MP，google_ads→gtag 转化端点）。
     * 多账户：行带 account_id 时，优先用该账户的 platform 专属配置；否则回退站点首账户/旧 settings 键。
     * $transport 可注入（测试用），签名 fn(string $url, array $headers, string $body): array{0:int,1:string}。
     */
    public static function forward(array $row, array $cfg, ?callable $transport = null): array
    {
        $transport = $transport ?? static fn(string $url, array $headers, string $body): array => self::httpPost($url, $headers, $body);
        $platform = (string) $row['platform'];
        $payload = json_decode((string) $row['payload_json'], true) ?: [];
        $user = json_decode((string) $row['user_json'], true) ?: [];
        $eventName = (string) $row['event_name'];
        $eventId = (string) $row['event_id'];

        // 多账户：行携带 account_id 时优先用账户表该账户配置；'legacy' 或不存在则回退 cfg 单值键
        $accountId = trim((string) ($row['account_id'] ?? ''));
        if ($accountId !== '' && $accountId !== 'legacy') {
            $siteId = (string) $row['site_id'];
            $acct = self::account($siteId, $accountId);
            if ($acct !== null && (string) $acct['platform'] === $platform) {
                $c = $acct['config'];
                if ($platform === 'meta') {
                    $cfg['meta_pixel_id'] = (string) ($c['pixel_id'] ?? '');
                    $cfg['meta_capi_token'] = (string) ($c['capi_token'] ?? '');
                    $cfg['meta_capi_enabled'] = (bool) ($c['capi_enabled'] ?? true);
                    $cfg['meta_test_event_code'] = (string) ($c['test_event_code'] ?? '');
                } elseif ($platform === 'ga4') {
                    $cfg['ga4_id'] = (string) ($c['ga4_id'] ?? '');
                    $cfg['ga4_api_secret'] = (string) ($c['api_secret'] ?? '');
                } elseif ($platform === 'google_ads') {
                    $cfg['google_ads_id'] = (string) ($c['customer_id'] ?? '');
                    $cfg['google_ads_label'] = (string) ($c['conversion_label'] ?? '');
                }
            }
        }

        if ($platform === 'meta') {
            if ($cfg['meta_pixel_id'] === '' || $cfg['meta_capi_token'] === '' || !$cfg['meta_capi_enabled']) {
                return [0, 'meta capi disabled'];
            }
            $url = 'https://graph.facebook.com/' . self::META_API_VERSION . '/' . $cfg['meta_pixel_id'] . '/events?access_token=' . urlencode($cfg['meta_capi_token']);
            $data = [
                'event_name' => $eventName,
                'event_time' => time(),
                'event_id' => $eventId,
                'action_source' => 'website',
            ];
            // 事件来源页（客户端传来，放 payload 保留键 _event_source_url，不进 custom_data）
            if (!empty($payload['_event_source_url']) && is_string($payload['_event_source_url'])) {
                $data['event_source_url'] = $payload['_event_source_url'];
                unset($payload['_event_source_url']);
            }
            if ($user) {
                $data['user_data'] = $user;
            }
            if ($payload) {
                $data['custom_data'] = $payload;
            }
            // 按访客所在国家自动带 data_processing_options（GDPR/UK/LGPD/DPDP → LDU；CCPA → NON_LDU）
            $dpo = Privacy::dpoForCountry(Geo::locate()['country'] ?? '');
            if ($dpo !== []) {
                $data['data_processing_options'] = $dpo;
            }
            $body = ['data' => [$data]];
            if ($cfg['meta_test_event_code'] !== '') {
                $body['test_event_code'] = $cfg['meta_test_event_code'];
            }
            [$code, $resp] = $transport($url, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE));
            return [$code, $resp];
        }

        if ($platform === 'ga4') {
            if ($cfg['ga4_id'] === '' || $cfg['ga4_api_secret'] === '') {
                return [0, 'ga4 mp disabled'];
            }
            $url = self::GA4_MP_ENDPOINT . '?measurement_id=' . urlencode($cfg['ga4_id']) . '&api_secret=' . urlencode($cfg['ga4_api_secret']);
            $clientId = (string) ($payload['_client_id'] ?? $eventId);
            unset($payload['_client_id']);
            $body = [
                'client_id' => $clientId,
                'events' => [[
                    'name' => $eventName,
                    'params' => array_merge($payload, ['event_id' => $eventId]),
                ]],
            ];
            [$code, $resp] = $transport($url, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE));
            return [$code, $resp];
        }

        if ($platform === 'google_ads') {
            // 服务端转发走 gtag 同款 rpcs 端点（与客户端像素共用 event_id 去重）；无凭据安全跳过
            if ($cfg['google_ads_id'] === '' || $cfg['google_ads_label'] === '') {
                return [0, 'google_ads disabled'];
            }
            $currency = (string) ($payload['currency'] ?? 'USD');
            $value = isset($payload['value']) ? (float) $payload['value'] : 0.0;
            $custom = array_diff_key($payload, array_flip(['currency', 'value', '_gclid', '_client_id', 'event_id']));
            $body = [
                'format' => 2,
                'type' => $eventName === 'purchase' ? 'sale' : 'click',
                'google' => [
                    'event_time' => time(),
                    'event_id' => $eventId,
                    'conversion' => [
                        'currency_code' => $currency,
                        'value' => $value,
                        'label' => $cfg['google_ads_label'],
                    ],
                ],
            ];
            if (!empty($payload['_gclid'])) {
                $body['google']['gclid'] = (string) $payload['_gclid'];
            }
            if ($custom !== []) {
                $body['google']['conversion']['parameters'] = $custom;
            }
            if (($row['referer'] ?? null) !== null && $row['referer'] !== '') {
                $body['google']['source_url'] = (string) $row['referer'];
            }
            if ($user) {
                $body['google']['user_data'] = $user;
            }
            [$code, $resp] = $transport(self::GOOGLE_ADS_ENDPOINT, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE));
            return [$code, $resp];
        }

        return [0, 'unknown platform'];
    }

    /** 尽力转发并落状态（inline 用，短超时） */
    public static function forwardAndMark(array $row, ?callable $transport = null): array
    {
        $cfg = self::config((string) $row['site_id']);
        [$code, $resp] = self::forward($row, $cfg, $transport);
        $ok = $code >= 200 && $code < 300;
        if ($ok) {
            self::markSent((string) $row['id'], $code, $resp);
        } else {
            self::markFailed((string) $row['id'], $code, $resp);
        }
        return [$ok, $code, $resp];
    }

    /** 待转发事件（cron 重试用） */
    public static function pending(string $siteId, int $limit = 50): array
    {
        return Db::all('SELECT * FROM ads_events WHERE site_id = ? AND status IN (?, ?) ORDER BY created_at ASC LIMIT ' . (int) $limit, [$siteId, 'pending', 'failed']);
    }

    /**
     * 事件流水（增强列：log_tag/referer/快照筛选）。
     * @return array<int,array<string,mixed>>
     */
    public static function listEvents(string $siteId, int $limit = 100, array $filters = []): array
    {
        $where = ['site_id = ?'];
        $args = [$siteId];
        if (trim((string) ($filters['log_tag'] ?? '')) !== '') {
            $where[] = 'log_tag = ?';
            $args[] = trim((string) $filters['log_tag']);
        }
        if (trim((string) ($filters['platform'] ?? '')) !== '') {
            $where[] = 'platform = ?';
            $args[] = trim((string) $filters['platform']);
        }
        if (trim((string) ($filters['status'] ?? '')) !== '') {
            $where[] = 'status = ?';
            $args[] = trim((string) $filters['status']);
        }
        if (!empty($filters['snapshot'])) {
            $where[] = 'is_snapshot = 1';
        }
        $sql = 'SELECT * FROM ads_events WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC LIMIT ' . (int) $limit;
        return Db::all($sql, $args);
    }

    /** 极简 JSON POST（短超时），返回 [code, body] */
    public static function httpPost(string $url, array $headers, string $body): array
    {
        $hs = '';
        foreach ($headers as $k => $v) {
            $hs .= $k . ': ' . $v . "\r\n";
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => $hs,
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 5,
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

    /**
     * 第一方收集端点：接收转化事件，按启用账户 fan-out 持久化并转发（同平台多账户共用 event_id 去重）。
     * 门控：站点 ads_tracking_enabled 关闭拒收；ads_require_consent 开启时未同意（Consent 状态机）拒收。
     * 请求可选携带：log_tag（缺省用站点默认标签）、snapshot（{id,type:page|asset}，事件快照关联）。
     * Res::json 输出 {ok, event_id, forwarded:[platform:accountId@……]}。
     */
    public static function collect(array $site): void
    {
        $siteId = (string) $site['id'];
        $cfg = self::config($siteId);
        if (!$cfg['enabled']) {
            Res::json(['ok' => false, 'error' => 'tracking_disabled']);
            return;
        }
        // 服务端同意门禁：拒绝/撤回/过期/未决 → 不收集不转发
        if (class_exists('Consent') && !Consent::canTrack($siteId)) {
            Res::json(['ok' => false, 'error' => 'consent_required']);
            return;
        }
        $in = Req::body();
        $eventName = (string) ($in['event_name'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $eventName)) {
            Res::json(['ok' => false, 'error' => 'invalid_event_name']);
            return;
        }
        $eventId = (string) ($in['event_id'] ?? '') !== '' ? (string) $in['event_id'] : self::newEventId($eventName);
        $params = is_array($in['params'] ?? null) ? $in['params'] : [];
        $user = is_array($in['user'] ?? null) ? $in['user'] : [];
        $hashed = self::hashUser($user);
        $sourceUrl = trim((string) ($in['event_source_url'] ?? ''));
        if ($sourceUrl !== '' && !preg_match('#^https?://#i', $sourceUrl)) {
            $sourceUrl = '';
        }
        if ($sourceUrl !== '') {
            $sourceUrl = substr($sourceUrl, 0, 1000);
        }
        // 增强日志：log 标签（缺省站点默认值）+ 快照关联（事件落在哪一页/哪个素材版本上）
        $logTag = trim((string) ($in['log_tag'] ?? '')) !== '' ? substr(trim((string) $in['log_tag']), 0, 100) : self::defaultLogTag($siteId);
        $snapshot = is_array($in['snapshot'] ?? null) ? $in['snapshot'] : [];
        $snapshot = $snapshot !== []
            ? ['id' => trim((string) ($snapshot['id'] ?? '')), 'type' => in_array((string) ($snapshot['type'] ?? ''), ['page', 'asset'], true) ? (string) $snapshot['type'] : 'page']
            : [];

        $forwarded = [];
        // fan-out：优先走 DB 转发渠道（ad_forward_channels）；某平台有启用渠道时按渠道转发并落
        // channel_id/channel_type/platform，无渠道的平台回退旧多账户逻辑（账户表 + 旧 settings）。
        $channelPlatforms = class_exists('AdChannels') && AdChannels::tableExists() ? self::channelPlatforms($siteId) : [];
        foreach (['meta', 'ga4', 'google_ads', 'sprites_ai'] as $platform) {
            if (in_array($platform, $channelPlatforms, true)) {
                $event = [
                    'event_name' => $eventName,
                    'event_id' => $eventId,
                    'payload' => $platform === 'ga4'
                        ? array_merge($params, ['_client_id' => (string) ($in['client_id'] ?? $eventId)])
                        : ($platform === 'meta' && $sourceUrl !== '' ? array_merge($params, ['_event_source_url' => $sourceUrl]) : $params),
                    'user' => $platform === 'meta' ? self::metaUserData($user) : $hashed,
                    'log_tag' => $logTag,
                ];
                $results = AdChannels::fanout($siteId, $platform, $event, static function (array $ch, array $ev): array {
                    return self::sendViaChannelPublic($ch, $ev);
                });
                foreach ($results as $r) {
                    $ch = $r['channel'];
                    $forwarded[] = $platform . ':' . (string) ($ch['name'] !== '' ? $ch['name'] : $ch['id']) . '@' . ($r['ok'] ? 'sent' : 'failed');
                }
                continue;
            }
            // 无 DB 渠道：旧多账户逻辑（账户表 + 旧 settings 回退）
            if (in_array($platform, ['meta', 'ga4', 'google_ads'], true)) {
                $accounts = self::enabledAccounts($siteId, $platform);
                foreach ($accounts as $acct) {
                    $acctCfg = (array) ($acct['config'] ?? []);
                    if ($platform === 'meta') {
                        if (empty($acctCfg['pixel_id']) || empty($acctCfg['capi_token']) || empty($acctCfg['capi_enabled'])) {
                            continue;
                        }
                        $metaParams = $params;
                        if ($sourceUrl !== '') {
                            $metaParams['_event_source_url'] = $sourceUrl;
                        }
                        $rowId = self::record($siteId, 'meta', $eventName, $eventId, $metaParams, self::metaUserData($user), (string) ($acct['id'] ?? 'legacy'), $logTag, $snapshot);
                    } elseif ($platform === 'ga4') {
                        if (empty($acctCfg['ga4_id']) || empty($acctCfg['api_secret'])) {
                            continue;
                        }
                        $rowId = self::record($siteId, 'ga4', $eventName, $eventId, array_merge($params, ['_client_id' => (string) ($in['client_id'] ?? $eventId)]), $hashed, (string) ($acct['id'] ?? 'legacy'), $logTag, $snapshot);
                    } else {
                        if (empty($acctCfg['customer_id']) || empty($acctCfg['conversion_label'])) {
                            continue;
                        }
                        $rowId = self::record($siteId, 'google_ads', $eventName, $eventId, $params, $hashed, (string) ($acct['id'] ?? 'legacy'), $logTag, $snapshot);
                    }
                    $row = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId]);
                    [$ok] = self::forwardAndMark($row);
                    $label = (string) ($acct['label'] ?? '');
                    $forwarded[] = $platform . ':' . ($label !== '' ? $label : (($acct['id'] ?? '') === 'legacy' ? 'legacy' : (string) ($acct['id'] ?? ''))) . ':' . ($ok ? 'sent' : 'failed');
                }
            }
        }

        Res::json(['ok' => true, 'event_id' => $eventId, 'forwarded' => $forwarded]);
    }

    /** 该站点已配置（任意启/停用）的转发渠道覆盖哪些平台 */
    private static function channelPlatforms(string $siteId): array
    {
        $rows = Db::all('SELECT DISTINCT platform FROM ad_forward_channels WHERE site_id = ?', [$siteId]);
        return array_map(static fn(array $r): string => (string) $r['platform'], $rows);
    }

    /**
     * 走 DB 转发渠道发一条事件（MCP ads_channel_test 亦复用）。
     *  - official：复用 forward() 载荷构造（meta 渠道凭据从渠道 auth_header/payload_json 取，缺省回退站点 settings）；
     *  - app_proxy：POST 到渠道 endpoint，auth_header 作为 Authorization。
     * @return array{ok:bool,code:int,body:string}
     */
    public static function sendViaChannelPublic(array $ch, array $event): array
    {
        return self::sendViaChannel($ch, $event);
    }

    /**
     * 走 DB 转发渠道发一条事件。
     *  - official：按 channel_type 对应平台，复用 forward() 的载荷构造（meta 渠道的 pixel/token
     *    从渠道 auth_header/payload_json 取，缺省回退站点 settings）；
     *  - app_proxy：POST 到渠道 endpoint，auth_header 作为 Authorization。
     * @return array{ok:bool,code:int,body:string}
     */
    private static function sendViaChannel(array $ch, array $event): array
    {
        $platform = (string) $ch['platform'];
        $chType = (string) $ch['channel_type'];
        if ($chType === 'app_proxy') {
            $endpoint = trim((string) ($ch['endpoint'] ?? ''));
            if ($endpoint === '') {
                return ['ok' => false, 'code' => 0, 'body' => 'channel endpoint missing'];
            }
            $headers = ['Content-Type' => 'application/json'];
            $auth = trim((string) ($ch['auth_header'] ?? ''));
            if ($auth !== '') {
                $headers['Authorization'] = $auth;
            }
            $body = json_encode([
                'platform' => $platform,
                'event_name' => (string) ($event['event_name'] ?? ''),
                'event_id' => (string) ($event['event_id'] ?? ''),
                'payload' => is_array($event['payload'] ?? null) ? $event['payload'] : [],
                'user' => is_array($event['user'] ?? null) ? $event['user'] : [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            [$code, $resp] = self::httpPost($endpoint, $headers, (string) $body);
            return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'body' => $resp];
        }
        // official：复用平台转发逻辑；渠道级凭据覆盖站点 settings
        $siteId = (string) $ch['site_id'];
        $cfg = self::config($siteId);
        $payloadMap = $ch['payload'] ?? [];
        if ($platform === 'meta') {
            if ((string) ($payloadMap['pixel_id'] ?? '') !== '') {
                $cfg['meta_pixel_id'] = (string) $payloadMap['pixel_id'];
            }
            if ((string) ($ch['auth_header'] ?? '') !== '') {
                $cfg['meta_capi_token'] = trim((string) $ch['auth_header']);
                $cfg['meta_capi_enabled'] = true;
            }
            if ((string) ($payloadMap['test_event_code'] ?? '') !== '') {
                $cfg['meta_test_event_code'] = (string) $payloadMap['test_event_code'];
            }
        } elseif ($platform === 'ga4') {
            if ((string) ($payloadMap['ga4_id'] ?? '') !== '') {
                $cfg['ga4_id'] = (string) $payloadMap['ga4_id'];
            }
            if ((string) ($ch['auth_header'] ?? '') !== '') {
                $cfg['ga4_api_secret'] = trim((string) $ch['auth_header']);
            }
        } elseif ($platform === 'google_ads') {
            if ((string) ($payloadMap['customer_id'] ?? '') !== '') {
                $cfg['google_ads_id'] = (string) $payloadMap['customer_id'];
            }
            if ((string) ($payloadMap['conversion_label'] ?? '') !== '') {
                $cfg['google_ads_label'] = (string) $payloadMap['conversion_label'];
            }
        }
        $row = [
            'site_id' => $siteId,
            'platform' => $platform,
            'event_name' => (string) ($event['event_name'] ?? ''),
            'event_id' => (string) ($event['event_id'] ?? ''),
            'payload_json' => json_encode(is_array($event['payload'] ?? null) ? $event['payload'] : [], JSON_UNESCAPED_UNICODE),
            'user_json' => json_encode(is_array($event['user'] ?? null) ? $event['user'] : [], JSON_UNESCAPED_UNICODE),
        ];
        [$code, $resp] = self::forward($row, $cfg);
        return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'body' => $resp];
    }
}
