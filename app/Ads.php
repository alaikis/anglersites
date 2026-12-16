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

    /** 站点广告配置（从 settings 归一） */
    public static function config(string $siteId): array
    {
        $s = Settings::all($siteId);
        $get = static fn(string $k, string $d = ''): string => trim((string) ($s[$k] ?? '')) !== '' ? trim((string) ($s[$k] ?? '')) : $d;
        $flag = static fn(string $k, bool $d = false): bool => array_key_exists($k, $s) ? ((string) $s[$k] === '1') : $d;
        return [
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
        ];
    }

    public static function isEnabled(string $siteId): bool
    {
        return self::config($siteId)['enabled'];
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

    /** 持久化一条转化事件（pending），返回行 id */
    public static function record(string $siteId, string $platform, string $eventName, string $eventId, array $payload, array $user): string
    {
        $id = Str::shortuuid();
        Db::insert('ads_events', [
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
        ]);
        return $id;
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
     * 转发一条事件到其平台（meta→CAPI，ga4→MP）。$transport 可注入（测试用），
     * 签名 fn(string $url, array $headers, string $body): array{0:int,1:string}。
     */
    public static function forward(array $row, array $cfg, ?callable $transport = null): array
    {
        $transport = $transport ?? static fn(string $url, array $headers, string $body): array => self::httpPost($url, $headers, $body);
        $platform = (string) $row['platform'];
        $payload = json_decode((string) $row['payload_json'], true) ?: [];
        $user = json_decode((string) $row['user_json'], true) ?: [];
        $eventName = (string) $row['event_name'];
        $eventId = (string) $row['event_id'];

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
     * 第一方收集端点：接收转化事件，持久化并转发到已启用的广告平台。
     * 门控：站点 ads_tracking_enabled 关闭时拒收（不持久化、不转发）。
     * Res::json 输出 {ok, event_id, forwarded:[platform…]}。
     */
    public static function collect(array $site): void
    {
        $siteId = (string) $site['id'];
        $cfg = self::config($siteId);
        if (!$cfg['enabled']) {
            Res::json(['ok' => false, 'error' => 'tracking_disabled']);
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

        $forwarded = [];
        // Meta：客户端像素已带 event_id 上报，服务端 CAPI 用同一 event_id 去重
        if ($cfg['meta_capi_enabled'] && $cfg['meta_pixel_id'] !== '' && $cfg['meta_capi_token'] !== '') {
            $metaParams = $params;
            if ($sourceUrl !== '') {
                $metaParams['_event_source_url'] = $sourceUrl;
            }
            $rowId = self::record($siteId, 'meta', $eventName, $eventId, $metaParams, self::metaUserData($user));
            $row = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId]);
            [$ok] = self::forwardAndMark($row);
            $forwarded[] = 'meta:' . ($ok ? 'sent' : 'failed');
        }
        // GA4 MP
        if ($cfg['ga4_id'] !== '' && $cfg['ga4_api_secret'] !== '') {
            $params['_client_id'] = (string) ($in['client_id'] ?? $eventId);
            $rowId = self::record($siteId, 'ga4', $eventName, $eventId, $params, $hashed);
            $row = Db::one('SELECT * FROM ads_events WHERE id = ?', [$rowId]);
            [$ok] = self::forwardAndMark($row);
            $forwarded[] = 'ga4:' . ($ok ? 'sent' : 'failed');
        }

        Res::json(['ok' => true, 'event_id' => $eventId, 'forwarded' => $forwarded]);
    }
}
