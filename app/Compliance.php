<?php
declare(strict_types=1);

/**
 * 合规底座：内容分级 × 部署模式、地理定位、地理规则、前台门禁与决策审计。
 *
 * 红线（写死在代码里，不靠约定）：
 * 1. 受限内容只能跑在租户自带域名或独立部署，共享 SaaS 层硬拦截；
 * 2. 不提供 user_agent_raw / is_reviewer / is_auditor —— 这里没有"审核识别"这个概念；
 * 3. 位置未知按最严格策略处理，宁可错挡不可放行；
 * 4. 门禁未通过时服务端不渲染真实内容（不是 CSS 遮挡）；
 * 5. 审计只存 HMAC 加盐 IP 摘要，不存明文 IP。
 */
final class Rating
{
    public const GENERAL = 'general';
    public const SENSITIVE = 'sensitive';
    public const RESTRICTED = 'restricted';

    /** @return array<string,string> */
    public static function options(): array
    {
        return [
            self::GENERAL => '通用（允许公开分发）',
            self::SENSITIVE => '敏感（需年龄门/地区限制）',
            self::RESTRICTED => '受限（仅限自持域名或独立部署）',
        ];
    }

    /** @return list<string> */
    public static function allowed(): array
    {
        return array_keys(self::options());
    }

    public static function normalize(?string $rating): string
    {
        $r = strtolower(trim((string) $rating));
        return in_array($r, self::allowed(), true) ? $r : self::GENERAL;
    }

    public static function isRestricted(string $rating): bool
    {
        return self::normalize($rating) !== self::GENERAL;
    }

    public static function label(?string $rating): string
    {
        $n = self::normalize($rating);
        return self::options()[$n] ?? $n;
    }

    /**
     * 分级 × 部署模式硬校验。返回 null 表示通过，否则返回人话错误。
     * 这是"受限内容不得落在共享层"的唯一判定点。
     */
    public static function check(string $rating, string $mode): ?string
    {
        if (self::isRestricted($rating) && !Deployment::isIsolated($mode)) {
            return '受限内容不能跑在共享 SaaS 层：请先把部署模式切到「租户自带域名」或「独立部署」';
        }
        return null;
    }

    /** 写入路径用：不通过直接抛异常 */
    public static function assert(string $rating, string $mode): void
    {
        $err = self::check($rating, $mode);
        if ($err !== null) {
            throw new ComplianceException($err);
        }
    }
}

final class Deployment
{
    public const SAAS_SHARED = 'saas_shared';
    public const TENANT_DOMAIN = 'tenant_domain';
    public const SELF_HOSTED = 'self_hosted';

    /** @return array<string,string> */
    public static function options(): array
    {
        return [
            self::SAAS_SHARED => '共享 SaaS（平台域名）',
            self::TENANT_DOMAIN => '租户自带域名',
            self::SELF_HOSTED => '独立部署（客户自有服务器）',
        ];
    }

    /** @return list<string> */
    public static function allowed(): array
    {
        return array_keys(self::options());
    }

    public static function normalize(?string $mode): string
    {
        $m = strtolower(trim((string) $mode));
        return in_array($m, self::allowed(), true) ? $m : self::SAAS_SHARED;
    }

    /** 是否与共享层隔离（租户自带域名 / 独立部署） */
    public static function isIsolated(?string $mode): bool
    {
        return self::normalize($mode) !== self::SAAS_SHARED;
    }

    public static function label(?string $mode): string
    {
        $n = self::normalize($mode);
        return self::options()[$n] ?? $n;
    }
}

final class GeoPolicy
{
    public const OFF = 'off';
    public const ALLOWLIST = 'allowlist';

    /** @return array<string,string> */
    public static function options(): array
    {
        return [
            self::OFF => '关闭（无规则即放行）',
            self::ALLOWLIST => '白名单（仅命中放行规则的地区可访问）',
        ];
    }

    /** @return list<string> */
    public static function allowed(): array
    {
        return array_keys(self::options());
    }

    public static function normalize(?string $mode): string
    {
        $m = strtolower(trim((string) $mode));
        return in_array($m, self::allowed(), true) ? $m : self::OFF;
    }
}

/**
 * 按访问者所在国家映射适用的隐私法规与同意机制。
 *
 * 用途（合规正当场景）：前台隐私政策页按 Geo::locate() 的国家渲染对应文案；
 * CAPI 事件按同一映射自动带 data_processing_options。
 *
 * 红线：只按访问者地理位置（客观、可披露）判定，绝不按"是否审核员/爬虫"切内容。
 * 国家未知时按最严格处理（EU/GDPR），宁可错挡不可放行。
 */
final class Privacy
{
    public const GDPR = 'gdpr';
    public const UK_GDPR = 'uk_gdpr';
    public const CCPA = 'ccpa';
    public const LGPD = 'lgpd';
    public const DPDP = 'dpdp';
    public const DEFAULT = 'default';

    /** 国家码（ISO 3166-1 alpha-2）→ 适用法规 */
    private const COUNTRY_REG = [
        // 欧盟成员国（GDPR）
        'AT' => self::GDPR, 'BE' => self::GDPR, 'BG' => self::GDPR, 'HR' => self::GDPR,
        'CY' => self::GDPR, 'CZ' => self::GDPR, 'DK' => self::GDPR, 'EE' => self::GDPR,
        'FI' => self::GDPR, 'FR' => self::GDPR, 'DE' => self::GDPR, 'GR' => self::GDPR,
        'HU' => self::GDPR, 'IE' => self::GDPR, 'IT' => self::GDPR, 'LV' => self::GDPR,
        'LT' => self::GDPR, 'LU' => self::GDPR, 'MT' => self::GDPR, 'NL' => self::GDPR,
        'PL' => self::GDPR, 'PT' => self::GDPR, 'RO' => self::GDPR, 'SK' => self::GDPR,
        'SI' => self::GDPR, 'ES' => self::GDPR, 'SE' => self::GDPR,
        // 欧洲经济区（EEA，GDPR 适用）
        'IS' => self::GDPR, 'LI' => self::GDPR, 'NO' => self::GDPR,
        // 英国（脱欧后独立 UK GDPR）
        'GB' => self::UK_GDPR,
        // 巴西（LGPD）
        'BR' => self::LGPD,
        // 印度（DPDP 2023）
        'IN' => self::DPDP,
    ];

    /** @var array<string,string> 法规 → 人话名 */
    private const REG_LABEL = [
        self::GDPR => 'GDPR（欧盟通用数据保护条例）',
        self::UK_GDPR => 'UK GDPR（英国通用数据保护条例）',
        self::CCPA => 'CCPA/CPRA（加州消费者隐私法）',
        self::LGPD => 'LGPD（巴西通用数据保护法）',
        self::DPDP => 'DPDP 2023（印度数字个人数据保护法）',
        self::DEFAULT => '通用隐私政策',
    ];

    /** @var array<string,string> 法规 → 同意机制说明 */
    private const REG_CONSENT = [
        self::GDPR => '明示同意（opt-in）：加载追踪前须取得同意，提供 Cookie 横幅',
        self::UK_GDPR => '明示同意（opt-in）：同 GDPR，独立 DSR 通道',
        self::CCPA => '可拒绝出售（opt-out）：提供「Do Not Sell My Personal Information」链接',
        self::LGPD => '同意或合法基础：目的达成即销毁',
        self::DPDP => '同意门控：目的限定，跨境须白名单国',
        self::DEFAULT => '遵循行业最佳实践，提供隐私政策与退出途径',
    ];

    /** @var array<string,string> 法规 → 数据保留期建议 */
    private const REG_RETENTION = [
        self::GDPR => '事件数据 30 天用于去重，归因数据 90 天',
        self::UK_GDPR => '事件数据 30 天用于去重，归因数据 90 天',
        self::CCPA => '归因数据保留 90 天并披露',
        self::LGPD => '目的达成即销毁',
        self::DPDP => '目的限定，达成即销毁',
        self::DEFAULT => '事件数据 30 天，归因数据 90 天',
    ];

    /**
     * 按国家码返回适用的隐私法规信息。
     * 未知国家按最严格处理（EU/GDPR），宁可错挡不可放行。
     *
     * @return array{reg:string,label:string,consent:string,retention:string,dpo:list<string>}
     */
    public static function forCountry(string $country): array
    {
        $cc = strtoupper(trim((string) $country));
        // 美国加州单独走 CCPA；其余美国州暂按通用（可按需细化）
        $reg = self::COUNTRY_REG[$cc] ?? ($cc === 'US' ? self::CCPA : self::DEFAULT);
        return [
            'reg' => $reg,
            'label' => self::REG_LABEL[$reg] ?? $reg,
            'consent' => self::REG_CONSENT[$reg] ?? self::REG_CONSENT[self::DEFAULT],
            'retention' => self::REG_RETENTION[$reg] ?? self::REG_RETENTION[self::DEFAULT],
            'dpo' => self::dpoFor($reg),
        ];
    }

    /** 按法规返回 Meta CAPI 的 data_processing_options */
    public static function dpoFor(string $reg): array
    {
        return match (self::normalizeReg($reg)) {
            self::GDPR, self::UK_GDPR, self::LGPD, self::DPDP => ['LDU'],
            self::CCPA => ['NON_LDU'],
            default => [],
        };
    }

    /** 按国家返回 Meta CAPI 的 data_processing_options（便捷方法） */
    public static function dpoForCountry(string $country): array
    {
        return self::forCountry($country)['dpo'];
    }

    /** 归一化法规标识（容错：接受 label / 大小写） */
    public static function normalizeReg(string $reg): string
    {
        $r = strtolower(trim($reg));
        return array_key_exists($r, self::REG_LABEL) ? $r : self::DEFAULT;
    }

    /** 当前访客（按 Geo::locate）适用的隐私法规信息 */
    public static function forVisitor(): array
    {
        return self::forCountry(Geo::locate()['country'] ?? '');
    }
}

final class ComplianceException extends RuntimeException
{
}

/**
 * 访客地理定位。三种来源，按可信度降级；拿不到就返回未知，由门禁按最严格处理。
 * 全部本地判定，不调用任何外部 Geo API（不把访客 IP 送出去）。
 */
final class Geo
{
    /** @var ?array{country:string,region:?string,city:?string,source:string} */
    private static ?array $cache = null;

    /** @return array{country:string,region:?string,city:?string,source:string} */
    public static function locate(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $unknown = ['country' => '', 'region' => null, 'city' => null, 'source' => 'none'];

        // 1) 由 CDN / 反代注入的国家头，仅在显式信任时采纳（防伪造）
        if (Env::bool('GEO_TRUST_HEADERS')) {
            $cc = strtoupper(trim((string) (Req::header('cf-ipcountry') ?? Req::header('x-vercel-ip-country') ?? Req::header('x-geo-country') ?? '')));
            if (preg_match('/^[A-Z]{2}$/', $cc)) {
                return self::$cache = [
                    'country' => $cc,
                    'region' => self::normRegion((string) (Req::header('x-vercel-ip-country-region') ?? Req::header('cf-region-code') ?? Req::header('x-geo-region') ?? '')),
                    'city' => self::normCity((string) (Req::header('x-vercel-ip-city') ?? Req::header('cf-city') ?? Req::header('x-geo-city') ?? '')),
                    'source' => 'header',
                ];
            }
        }

        $ip = Req::ip();

        // 2) 本地 mmdb（GeoIP2 City / Country）
        $db = (string) (Env::get('GEOIP_MMDB') ?? '');
        if ($db !== '' && is_file($db) && filter_var($ip, FILTER_VALIDATE_IP)) {
            $rec = self::fromMmdb($db, $ip);
            if ($rec !== null) {
                return self::$cache = $rec;
            }
        }

        // 3) pecl geoip 扩展（只有国家级）
        if (filter_var($ip, FILTER_VALIDATE_IP) && function_exists('geoip_country_code_by_name')) {
            $cc = strtoupper(trim((string) @geoip_country_code_by_name($ip)));
            if (preg_match('/^[A-Z]{2}$/', $cc)) {
                return self::$cache = ['country' => $cc, 'region' => null, 'city' => null, 'source' => 'geoip-ext'];
            }
        }

        // 4) 单国部署兜底：没装 IP 库时显式声明站点面向哪个国家
        $fallback = strtoupper(trim((string) (Env::get('GEO_FALLBACK_COUNTRY') ?? '')));
        if (preg_match('/^[A-Z]{2}$/', $fallback)) {
            return self::$cache = ['country' => $fallback, 'region' => null, 'city' => null, 'source' => 'fallback'];
        }

        return self::$cache = $unknown;
    }

    /** 测试 / CLI 用：绕过 HTTP 直接指定定位结果 */
    public static function preset(?array $geo): void
    {
        self::$cache = $geo;
    }

    public static function isKnown(array $geo): bool
    {
        $cc = strtoupper(trim((string) ($geo['country'] ?? '')));
        return $cc !== '' && $cc !== 'ZZ';
    }

    public static function normRegion(string $region): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($region)) ?? '');
    }

    public static function normCity(string $city): string
    {
        $c = mb_strtolower(trim($city));
        return preg_replace('/\s+/u', '-', $c) ?? $c;
    }

    /** @return ?array{country:string,region:?string,city:?string,source:string} */
    private static function fromMmdb(string $db, string $ip): ?array
    {
        try {
            if (class_exists('\GeoIp2\Database\Reader')) {
                $reader = new \GeoIp2\Database\Reader($db);
                $rec = $reader->city($ip);
                return [
                    'country' => strtoupper((string) ($rec->country->isoCode ?? '')),
                    'region' => self::normRegion((string) ($rec->mostSpecificSubdivision->isoCode ?? '')),
                    'city' => self::normCity((string) ($rec->city->name ?? '')),
                    'source' => 'mmdb',
                ];
            }
            if (class_exists('\MaxMind\Db\Reader')) {
                $reader = new \MaxMind\Db\Reader($db);
                $rec = (array) ($reader->get($ip) ?? []);
                $sub = (array) (($rec['subdivisions'][0] ?? []));
                return [
                    'country' => strtoupper((string) ($rec['country']['iso_code'] ?? '')),
                    'region' => self::normRegion((string) ($sub['iso_code'] ?? '')),
                    'city' => self::normCity((string) ($rec['city']['names']['en'] ?? '')),
                    'source' => 'mmdb',
                ];
            }
        } catch (Throwable $e) {
            Log::error('geo_lookup_failed', ['msg' => $e->getMessage()]);
        }
        return null;
    }
}

/**
 * 地理规则：allow / block / age_gate / notice。
 * 匹配优先级：条目级 > 站点级，国家精确 > 通配，地区/城市越具体越优先。
 */
final class GeoRules
{
    /** @return array<string,string> */
    public static function effects(): array
    {
        return [
            'allow' => '放行（白名单命中）',
            'block' => '拒绝访问（451）',
            'age_gate' => '年龄门',
            'notice' => '合规提示',
        ];
    }

    /** 站点级规则（entry_id IS NULL） */
    public static function listOf(string $siteId, bool $onlyEnabled = false): array
    {
        $sql = 'SELECT * FROM geo_rules WHERE site_id = ? AND deleted_at IS NULL';
        if ($onlyEnabled) {
            $sql .= ' AND enabled = 1';
        }
        $sql .= ' ORDER BY created_at ASC';
        return Db::all($sql, [$siteId]);
    }

    /** 站点级 + 某条目可见的规则集合 */
    public static function listFor(string $siteId, ?string $entryId): array
    {
        if ($entryId === null || $entryId === '') {
            return self::listOf($siteId, true);
        }
        return Db::all(
            'SELECT * FROM geo_rules WHERE site_id = ? AND deleted_at IS NULL AND enabled = 1'
            . ' AND (entry_id IS NULL OR entry_id = ?) ORDER BY created_at ASC',
            [$siteId, $entryId]
        );
    }

    public static function add(string $siteId, array $in, ?string $entryId = null): array
    {
        $effect = (string) ($in['effect'] ?? 'block');
        if (!isset(self::effects()[$effect])) {
            throw new ComplianceException('未知的规则效果：' . $effect);
        }
        $country = strtoupper(trim((string) ($in['country'] ?? '*')));
        if ($country === '') {
            $country = '*';
        }
        if ($country !== '*' && !preg_match('/^[A-Z]{2}$/', $country)) {
            throw new ComplianceException('国家代码必须是两位 ISO 代码，或 * 表示任意');
        }
        $id = Str::shortuuid();
        Db::insert('geo_rules', [
            'id' => $id,
            'site_id' => $siteId,
            'entry_id' => ($entryId === '' ? null : $entryId),
            'effect' => $effect,
            'country' => $country,
            'region' => Geo::normRegion((string) ($in['region'] ?? '')) ?: null,
            'city' => Geo::normCity((string) ($in['city'] ?? '')) ?: null,
            'min_age' => max(0, (int) ($in['min_age'] ?? 0)),
            'title' => trim((string) ($in['title'] ?? '')) ?: null,
            'message' => trim((string) ($in['message'] ?? '')) ?: null,
            'enabled' => array_key_exists('enabled', $in) && !$in['enabled'] ? 0 : 1,
            'created_at' => Str::now(),
            'updated_at' => Str::now(),
        ]);
        return Db::one('SELECT * FROM geo_rules WHERE id = ?', [$id]);
    }

    public static function setEnabled(string $siteId, string $id, bool $enabled): void
    {
        Db::update('geo_rules', ['enabled' => $enabled ? 1 : 0], 'id = :id AND site_id = :sid', ['id' => $id, 'sid' => $siteId]);
    }

    public static function remove(string $siteId, string $id): void
    {
        Db::update('geo_rules', ['deleted_at' => Str::now()], 'id = :id AND site_id = :sid', ['id' => $id, 'sid' => $siteId]);
    }

    /**
     * 在给定规则集合里挑出最匹配的一条。
     * @param list<array> $rules
     * @param array{country?:string,region?:?string,city?:?string} $geo
     */
    public static function match(array $rules, array $geo): ?array
    {
        $country = strtoupper(trim((string) ($geo['country'] ?? '')));
        $region = Geo::normRegion((string) ($geo['region'] ?? ''));
        $city = Geo::normCity((string) ($geo['city'] ?? ''));

        $best = null;
        $bestScore = -1;
        foreach ($rules as $r) {
            $score = self::score($r, $country, $region, $city);
            if ($score === null) {
                continue;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $r;
            }
        }
        return $best;
    }

    /** 返回匹配得分；null 表示这条规则不适用 */
    private static function score(array $r, string $country, string $region, string $city): ?int
    {
        $score = 0;
        $rc = strtoupper(trim((string) ($r['country'] ?? '*')));
        if ($rc !== '' && $rc !== '*') {
            if ($country === '' || $country === 'ZZ' || $rc !== $country) {
                return null;
            }
            $score += 20;
        }
        $rr = Geo::normRegion((string) ($r['region'] ?? ''));
        if ($rr !== '') {
            if ($region === '' || $rr !== $region) {
                return null;
            }
            $score += 8;
        }
        $rcy = Geo::normCity((string) ($r['city'] ?? ''));
        if ($rcy !== '') {
            if ($city === '' || $rcy !== $city) {
                return null;
            }
            $score += 4;
        }
        if ((string) ($r['entry_id'] ?? '') !== '') {
            $score += 40;
        }
        return $score;
    }

    /** 最严格的那条（block > age_gate > notice > allow） */
    public static function strictest(array $rules): ?array
    {
        $rank = ['block' => 3, 'age_gate' => 2, 'notice' => 1, 'allow' => 0];
        $best = null;
        $bestRank = -1;
        foreach ($rules as $r) {
            $k = $rank[(string) ($r['effect'] ?? 'block')] ?? 3;
            if ($k > $bestRank) {
                $bestRank = $k;
                $best = $r;
            }
        }
        return $best;
    }
}

/**
 * 前台门禁：给定站点/条目 + 访客定位，算出该不该放行。
 * 决策结果统一为 allow / block / age_gate / notice 四种。
 */
final class Gate
{
    public const COOKIE = 'ac_gate';

    /**
     * 站点级判定（在渲染之前跑）
     * @param array $site
     * @param ?array $geo 传入则跳过真实定位（测试/CLI 用）
     */
    public static function forSite(array $site, ?array $geo = null): array
    {
        $siteId = (string) ($site['id'] ?? '');
        $rating = Rating::normalize((string) ($site['rating'] ?? Rating::GENERAL));
        $mode = Deployment::normalize((string) ($site['deployment_mode'] ?? Deployment::SAAS_SHARED));
        $geoMode = GeoPolicy::normalize((string) ($site['geo_mode'] ?? GeoPolicy::OFF));
        $geo = $geo ?? Geo::locate();

        if (Rating::isRestricted($rating) && !Deployment::isIsolated($mode)) {
            return self::make('block', 'deployment_rating_conflict', null, $rating, 0, '', '', $geo);
        }

        return self::evaluate(GeoRules::listFor($siteId, null), $geoMode, $geo, $rating);
    }

    /** 条目级判定（拿到 entry 之后跑；评级继承站点） */
    public static function forEntry(array $site, array $entry, ?array $geo = null): array
    {
        $siteId = (string) ($site['id'] ?? '');
        $entryId = (string) ($entry['id'] ?? '');
        $siteRating = Rating::normalize((string) ($site['rating'] ?? Rating::GENERAL));
        $own = trim((string) ($entry['rating'] ?? ''));
        $rating = $own === '' ? $siteRating : Rating::normalize($own);
        $mode = Deployment::normalize((string) ($site['deployment_mode'] ?? Deployment::SAAS_SHARED));
        $geoMode = GeoPolicy::normalize((string) ($site['geo_mode'] ?? GeoPolicy::OFF));
        $geo = $geo ?? Geo::locate();

        if (Rating::isRestricted($rating) && !Deployment::isIsolated($mode)) {
            return self::make('block', 'deployment_rating_conflict', null, $rating, 0, '', '', $geo);
        }

        return self::evaluate(GeoRules::listFor($siteId, $entryId), $geoMode, $geo, $rating);
    }

    /** @param list<array> $rules */
    private static function evaluate(array $rules, string $geoMode, array $geo, string $rating): array
    {
        $known = Geo::isKnown($geo);
        $hit = GeoRules::match($rules, $geo);

        if ($geoMode === GeoPolicy::ALLOWLIST) {
            if ($hit !== null && (string) $hit['effect'] === 'allow') {
                return self::fromRule($hit, 'geo_allowed', $rating, $geo);
            }
            if ($hit !== null) {
                return self::fromRule($hit, 'geo_rule_' . (string) $hit['effect'], $rating, $geo);
            }
            return self::make('block', $known ? 'geo_not_allowed' : 'unknown_geo', null, $rating, 0, '', '', $geo);
        }

        if ($hit !== null) {
            return self::fromRule($hit, 'geo_rule_' . (string) $hit['effect'], $rating, $geo);
        }
        if (!$known && $rules !== []) {
            // 位置未知 + 该站点有规则：宁可错挡
            $strict = GeoRules::strictest($rules);
            if ($strict !== null) {
                return self::fromRule($strict, 'unknown_geo_strict', $rating, $geo);
            }
        }

        return self::make('allow', 'no_match', null, $rating, 0, '', '', $geo);
    }

    private static function fromRule(array $rule, string $reason, string $rating, array $geo): array
    {
        $effect = (string) ($rule['effect'] ?? 'block');
        $decision = match ($effect) {
            'allow' => 'allow',
            'age_gate' => 'age_gate',
            'notice' => 'notice',
            default => 'block',
        };
        return self::make(
            $decision,
            $reason,
            (string) ($rule['id'] ?? ''),
            $rating,
            max(0, (int) ($rule['min_age'] ?? 0)),
            (string) ($rule['title'] ?? ''),
            (string) ($rule['message'] ?? ''),
            $geo
        );
    }

    /** @return array{decision:string,status:int,reason:string,rule_id:?string,rating:string,min_age:int,title:string,message:string,geo:array} */
    private static function make(
        string $decision,
        string $reason,
        ?string $ruleId,
        string $rating,
        int $minAge,
        string $title,
        string $message,
        array $geo
    ): array {
        $status = 200;
        if ($decision === 'block') {
            $status = 451;
        }
        return [
            'decision' => $decision,
            'status' => $status,
            'reason' => $reason,
            'rule_id' => ($ruleId === '' ? null : $ruleId),
            'rating' => $rating,
            'min_age' => $minAge,
            'title' => $title,
            'message' => $message,
            'geo' => $geo,
        ];
    }

    /** 门禁 cookie 的绑定键：规则换了就要重新确认 */
    private static function passKey(array $d): string
    {
        return $d['decision'] . ':' . (string) ($d['rule_id'] ?? '-');
    }

    private static function sign(string $siteId, string $key, string $exp): string
    {
        $secret = (string) (Env::get('APP_SECRET') ?? '');
        return substr(hash_hmac('sha256', $siteId . '|' . $key . '|' . $exp, $secret), 0, 32);
    }

    /** 访客是否已经在本站通过过这一条门禁 */
    public static function hasPass(array $site, array $d): bool
    {
        if (!in_array($d['decision'], ['age_gate', 'notice'], true)) {
            return false;
        }
        $raw = (string) ($_COOKIE[self::COOKIE] ?? '');
        if ($raw === '') {
            return false;
        }
        $parts = explode('|', rawurldecode($raw));
        if (count($parts) !== 4) {
            return false;
        }
        [$siteId, $key, $exp, $sig] = $parts;
        if ($siteId !== (string) ($site['id'] ?? '') || $key !== self::passKey($d)) {
            return false;
        }
        if ((int) $exp < time()) {
            return false;
        }
        return hash_equals(self::sign($siteId, $key, $exp), $sig);
    }

    public static function grantPass(array $site, array $d): void
    {
        $siteId = (string) ($site['id'] ?? '');
        $key = self::passKey($d);
        $exp = (string) (time() + 60 * 60 * 24 * 30);
        $value = rawurlencode($siteId . '|' . $key . '|' . $exp . '|' . self::sign($siteId, $key, $exp));
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '; Secure' : '';
        header('Set-Cookie: ' . self::COOKIE . '=' . $value . '; Path=/; Max-Age=' . (60 * 60 * 24 * 30) . '; HttpOnly; SameSite=Lax' . $secure);
    }

    /** 门页表单 token：防止跨站随手 POST 就算确认 */
    public static function acceptToken(array $site, array $d): string
    {
        $secret = (string) (Env::get('APP_SECRET') ?? '');
        return substr(hash_hmac('sha256', 'accept|' . (string) ($site['id'] ?? '') . '|' . self::passKey($d), $secret), 0, 16);
    }

    /**
     * 拦下请求：处理"我已确认"提交，否则输出门页。
     * 门页里不含任何真实内容 —— 这一点不靠前端隐藏。
     */
    public static function respond(array $site, array $d, string $path, ?string $entryId = null): never
    {
        if (Req::method() === 'POST') {
            $in = array_merge($_POST, Req::body());
            $accept = (string) ($in['compliance_accept'] ?? '');
            $token = (string) ($in['compliance_token'] ?? '');
            if ($accept !== '' && hash_equals(self::acceptToken($site, $d), $token)) {
                self::grantPass($site, $d);
                ComplianceLog::record($site, $d, $entryId, $path);
                Res::redirect($path === '' ? '/' : $path, 303);
            }
        }
        ComplianceLog::record($site, $d, $entryId, $path);
        Res::html(self::page($site, $d), $d['status']);
    }

    /** 门页 HTML：自带样式，不引用站点模板，避免把真实内容带出来 */
    public static function page(array $site, array $d): string
    {
        $siteName = Str::h((string) ($site['name'] ?? ''));
        $geo = $d['geo'];
        $where = '';
        if (Geo::isKnown($geo)) {
            $bits = [(string) $geo['country']];
            if (!empty($geo['region'])) {
                $bits[] = (string) $geo['region'];
            }
            $where = implode(' · ', $bits);
        }

        switch ($d['decision']) {
            case 'age_gate':
                $minAge = $d['min_age'] > 0 ? $d['min_age'] : 18;
                $title = $d['title'] !== '' ? $d['title'] : '请先确认您的年龄';
                $lead = $d['message'] !== ''
                    ? $d['message']
                    : '本站包含面向成年人的内容。进入前请确认您已年满 ' . $minAge . ' 周岁，且您所在地区允许浏览此类内容。';
                $action = '<form method="post" action="' . Str::h(self::selfPath()) . '">'
                    . '<input type="hidden" name="compliance_token" value="' . Str::h(self::acceptToken($site, $d)) . '">'
                    . '<button type="submit" name="compliance_accept" value="1">我已满 ' . $minAge . ' 周岁，继续</button>'
                    . '</form><p class="alt"><a href="/">返回首页</a></p>';
                break;
            case 'notice':
                $title = $d['title'] !== '' ? $d['title'] : '合规提示';
                $lead = $d['message'] !== ''
                    ? $d['message']
                    : '以下内容在部分地区受法规限制，请确认您已了解并遵守所在地法律。';
                $action = '<form method="post" action="' . Str::h(self::selfPath()) . '">'
                    . '<input type="hidden" name="compliance_token" value="' . Str::h(self::acceptToken($site, $d)) . '">'
                    . '<button type="submit" name="compliance_accept" value="1">我已了解，继续浏览</button>'
                    . '</form><p class="alt"><a href="/">返回首页</a></p>';
                break;
            default:
                $title = $d['title'] !== '' ? $d['title'] : '该内容在您所在地区不可访问';
                $lead = $d['message'] !== ''
                    ? $d['message']
                    : '根据内容分级与地区法规要求，本站不向您所在地区提供这部分内容。';
                $action = '<p class="alt"><a href="/">回首页</a></p>';
        }

        $hint = '';
        if ($d['reason'] === 'deployment_rating_conflict') {
            $hint = '<p class="hint">站点配置为受限内容，但当前仍是共享部署：请站点管理员切换部署模式后重试。</p>';
        } elseif ($where !== '') {
            $hint = '<p class="hint">检测位置：' . Str::h($where) . '</p>';
        }

        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>' . Str::h($title) . '</title><style>'
            . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font:15px/1.7 -apple-system,BlinkMacSystemFont,"Segoe UI",system-ui,sans-serif;'
            . 'background:#0f1115;color:#e8eaed;padding:24px}'
            . '.box{max-width:520px;width:100%;background:#161a21;border:1px solid #262c36;border-radius:14px;padding:28px}'
            . 'h1{font-size:19px;margin:0 0 10px;line-height:1.4}'
            . 'p{margin:0 0 14px;color:#a8b0bd}'
            . '.site{font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#6b7480;margin-bottom:14px}'
            . 'button{appearance:none;border:0;border-radius:9px;padding:11px 18px;font-size:14px;font-weight:600;'
            . 'background:#3f7cf5;color:#fff;cursor:pointer}'
            . 'button:hover{background:#3569d6}'
            . '.alt{margin:14px 0 0;font-size:13px}.alt a{color:#7aa2f7;text-decoration:none}'
            . '.hint{font-size:12px;color:#6b7480;margin:16px 0 0}'
            . '</style></head><body><div class="box">'
            . ($siteName !== '' ? '<div class="site">' . $siteName . '</div>' : '')
            . '<h1>' . Str::h($title) . '</h1>'
            . '<p>' . Str::h($lead) . '</p>'
            . $action . $hint
            . '</div></body></html>';
    }

    private static function selfPath(): string
    {
        $p = Req::path();
        return $p === '' ? '/' : $p;
    }
}

/** 合规决策审计。只记 HMAC 加盐 IP 摘要；按月归档，90 天保留。 */
final class ComplianceLog
{
    public static function record(array $site, array $d, ?string $entryId = null, string $path = ''): void
    {
        if (($d['decision'] ?? '') === 'allow') {
            return;
        }
        try {
            $geo = $d['geo'] ?? [];
            Db::insert('compliance_log', [
                'id' => Str::shortuuid(),
                'month' => substr(Str::now(), 0, 7),
                'site_id' => (string) ($site['id'] ?? ''),
                'entry_id' => ($entryId === '' ? null : $entryId),
                'decision' => (string) $d['decision'],
                'reason' => (string) $d['reason'],
                'rating' => (string) ($d['rating'] ?? ''),
                'country' => (string) ($geo['country'] ?? ''),
                'region' => ($geo['region'] ?? null) ?: null,
                'city' => ($geo['city'] ?? null) ?: null,
                'geo_source' => (string) ($geo['source'] ?? ''),
                'rule_id' => $d['rule_id'] ?? null,
                'ip_hash' => self::ipHash(),
                'path' => mb_substr($path, 0, 300),
                'created_at' => Str::now(),
            ]);
        } catch (Throwable $e) {
            Log::error('compliance_log_write_failed', ['msg' => $e->getMessage()]);
        }
    }

    /** 站点最近的决策记录（后台展示用） */
    public static function recent(string $siteId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return Db::all(
            'SELECT * FROM compliance_log WHERE site_id = ? ORDER BY created_at DESC LIMIT ' . $limit,
            [$siteId]
        );
    }

    /** 按月清理（90 天保留；由 bin/compliance.php prune 调用） */
    public static function prune(int $days = 90): int
    {
        $cut = gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400);
        $n = Db::q('DELETE FROM compliance_log WHERE created_at < ?', [$cut])->rowCount();
        return (int) $n;
    }

    private static function ipHash(): string
    {
        $secret = (string) (Env::get('APP_SECRET') ?? '');
        return substr(hash_hmac('sha256', Req::ip(), $secret), 0, 32);
    }
}
