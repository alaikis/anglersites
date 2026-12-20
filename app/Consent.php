<?php
declare(strict_types=1);

/**
 * 广告同意状态机：none / granted / denied / withdrawn / expired + consent_log 审计。
 *
 *  - 访客身份用「站点 + IP hash + 会话 hash」摘要（visitor_hash），不明文存 IP；
 *  - 状态存站点 settings（`ads_consent_state` 单访客兜底 + 服务端门禁读 consent_log）；
 *  - 同意 TTL 默认 180 天（与客户端 cookie 一致），到期自动 expired，重新弹同意条；
 *  - 服务端门禁：Ads::collect / 转发前调用 Consent::canTrack，拒绝/撤回/过期一律不收集。
 */
final class Consent
{
    /** 同意有效期（秒），与 _ads_head.php cookie 180 天保持一致 */
    public const TTL = 180 * 86400;

    public const NONE = 'none';
    public const GRANTED = 'granted';
    public const DENIED = 'denied';
    public const WITHDRAWN = 'withdrawn';
    public const EXPIRED = 'expired';

    private const STATE_KEY = 'ads_consent_state';
    private const DECISION_KEY = 'ads_consent_decision';
    private const DECISION_AT_KEY = 'ads_consent_decision_at';

    /** 当前访客标识：站点 + IP hash + 会话 hash（不明文存 IP） */
    public static function visitorHash(string $siteId): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $ipHash = $ip !== '' ? substr(hash_hmac('sha256', $ip, (string) (Env::get('APP_SECRET') ?: 'anglersites')), 0, 32) : '';
        $sess = Req::sessionHash();
        return hash('sha256', $siteId . '|' . $ipHash . '|' . $sess);
    }

    /** 当前状态（含过期自动落 expired）。@return array{state:string,visitor_hash:string,expires_at:string} */
    public static function state(string $siteId, ?int $now = null): array
    {
        $now ??= time();
        $s = Settings::all($siteId);
        $visitor = self::visitorHash($siteId);
        $state = in_array((string) ($s[self::STATE_KEY] ?? ''), [self::GRANTED, self::DENIED, self::WITHDRAWN, self::EXPIRED], true)
            ? (string) $s[self::STATE_KEY] : self::NONE;
        $expiresAt = trim((string) ($s[self::DECISION_AT_KEY] ?? ''));
        $ts = $expiresAt !== '' ? strtotime($expiresAt) : false;
        if ($state === self::GRANTED && ($ts === false || $ts <= $now)) {
            $state = self::EXPIRED;
            self::persistState($siteId, self::EXPIRED);
        }
        return ['state' => $state, 'visitor_hash' => $visitor, 'expires_at' => $expiresAt];
    }

    private static function persistState(string $siteId, string $state, ?string $expiresAt = null): void
    {
        if ($state === self::NONE) {
            Db::q('DELETE FROM settings WHERE site_id = ? AND key IN (?, ?, ?)', [$siteId, self::STATE_KEY, self::DECISION_KEY, self::DECISION_AT_KEY]);
            return;
        }
        Settings::set($siteId, self::STATE_KEY, $state);
        Settings::set($siteId, self::DECISION_KEY, $state === self::GRANTED ? 'granted' : 'denied');
        if ($expiresAt !== null) {
            Settings::set($siteId, self::DECISION_AT_KEY, $expiresAt);
        }
    }

    /**
     * 记录一次同意变更（状态机 + 审计）。
     * 合法转移：none→granted/denied，granted→withdrawn/expired，denied/withdrawn/expired→granted/denied，任意→none。
     * @return array{from_state:string,to_state:string,expires_at:string}
     */
    public static function record(string $siteId, string $to, string $source = 'banner', ?int $now = null): array
    {
        $now ??= time();
        if (!in_array($to, [self::GRANTED, self::DENIED, self::WITHDRAWN, self::NONE], true)) {
            throw new InvalidArgumentException('unknown consent target state: ' . $to);
        }
        $from = self::state($siteId, $now)['state'];
        if ($to === self::GRANTED) {
            $expiresAt = gmdate('c', $now + self::TTL);
        } elseif ($to === self::NONE) {
            $expiresAt = '';
        } else {
            $expiresAt = $from === self::GRANTED ? self::state($siteId, $now)['expires_at'] : '';
        }
        self::persistState($siteId, $to === self::NONE ? self::NONE : $to, $to === self::NONE ? null : ($expiresAt !== '' ? $expiresAt : null));
        Db::insert('consent_log', [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'visitor_hash' => self::visitorHash($siteId),
            'from_state' => $from,
            'to_state' => $to,
            'source' => $source,
            'decision_at' => gmdate('c', $now),
            'expires_at' => $expiresAt !== '' ? $expiresAt : null,
            'created_at' => Str::now(),
        ]);
        if ($to === self::GRANTED) {
            Audit::log('consent.granted', $siteId, 'consent', null, ['source' => $source]);
        } elseif ($to !== self::NONE) {
            Audit::log('consent.' . $to, $siteId, 'consent', null, ['source' => $source]);
        }
        return ['from_state' => $from, 'to_state' => $to, 'expires_at' => $expiresAt];
    }

    /** 同意审计流水（最近 N 条） */
    public static function log(string $siteId, int $limit = 50): array
    {
        return Db::all('SELECT * FROM consent_log WHERE site_id = ? ORDER BY created_at DESC LIMIT ' . (int) $limit, [$siteId]);
    }

    /** 服务端门禁：是否可跟踪。站点不要求同意时恒放行；拒绝/撤回/过期/未决一律不收集。 */
    public static function canTrack(string $siteId, ?int $now = null): bool
    {
        if (!Ads::consentRequired($siteId)) {
            return true;
        }
        return self::state($siteId, $now)['state'] === self::GRANTED;
    }
}
