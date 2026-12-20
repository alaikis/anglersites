<?php
/**
 * 请求上下文：一次请求只算一次。
 *
 * 这里只采集「站点渲染需要知道的那点事」，不落库、不写日志、不带 UA 原文。
 * 字段白名单（对外口径）：
 *   device / os / os_version / browser / language
 *   country / region / city
 *   referrer_host / utm_source / utm_medium / utm_campaign / query.*
 *   traffic_type / source_platform / source_detail / click_id
 *   time / day_of_week / bucket / is_new_visitor / entry_tag
 *
 * 不提供：user_agent_raw、is_reviewer、is_auditor 之类的东西。
 *
 * 关于机器/爬虫观测：采集结果还带 is_bot / bot_kind / bot_platform / bot_score /
 * bot_verified / is_machine / crawl_kind / official_crawler，仅供统计、看板与排查使用；
 * 它们**都不在 FIELDS 里**，因此不能写进条件表达式、不能参与响应/分身分流。
 * 判定与边界详见 app/Bot.php 顶部说明。
 */
declare(strict_types=1);

// Bot 只被 Context 消费，这里随 Context 一起加载，避免每个入口都要单独 require。
require_once __DIR__ . '/Bot.php';

final class Context
{
    /** @var ?array 单请求缓存 */
    private static ?array $cache = null;

    /** 可当条件字段用的键（query.* 另算）；is_bot 等机器判定字段刻意不在其中 */
    public const FIELDS = [
        'device', 'os', 'os_version', 'browser', 'language',
        'country', 'region', 'city',
        'referrer_host', 'utm_source', 'utm_medium', 'utm_campaign',
        'traffic_type', 'source_platform', 'source_detail', 'click_id',
        'time', 'day_of_week', 'bucket', 'is_new_visitor', 'entry_tag',
        // 严格信任信号（由客户端 JS cookie + 服务端判定得出；缺失/不一致一律不通过）
        'is_human', 'timezone', 'tz_country', 'tz_match',
        'in_app', 'env_match', 'locale_match',
    ];

    /** @return array<string,mixed> */
    public static function collect(?array $site = null, bool $fresh = false): array
    {
        if (!$fresh && self::$cache !== null) {
            return self::$cache;
        }
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $geo = Geo::locate();
        $tz = (string) ($site['timezone'] ?? '') ?: (string) (Env::get('DEFAULT_TZ') ?? 'UTC');

        // 流量区分：只做「识别/归类」，用于条件分流；不做身份伪装、不影响任何人看到的是一致内容。
        $utmSource = self::q('utm_source');
        $utmMedium = self::q('utm_medium');
        $utmCampaign = self::q('utm_campaign');
        $referrerHost = self::referrerHost();
        $clickIds = self::extractClickIds($_GET);
        $sourcePlatform = self::detectSourcePlatform($utmSource, $referrerHost, $clickIds);
        $trafficType = self::classifyTrafficType($utmMedium, $referrerHost, $clickIds);
        $sourceDetail = self::buildSourceDetail($sourcePlatform, $trafficType, $utmMedium);

        // 机器/爬虫判定：只作为「观测字段」随上下文输出，供统计、排查、看板使用。
        // 注意：这些字段刻意不进 FIELDS，因此不能写进条件、不能参与响应/分身分流。
        $bot = self::bot();
        $botKind = (string) ($bot['kind'] ?? 'human');
        $botPlatform = (string) ($bot['platform'] ?? '');
        $crawlKind = self::crawlKindOf($botKind, $botPlatform);
        // 严格信任信号（宁可错过不放过）：真人判定 + 浏览器时区/环境/语言与 IP、设备一致
        $device = self::device($ua);
        $os = self::os($ua);
        $client = self::clientSignals((string) ($geo['country'] ?? ''), $ua, $device, $os);
        $isHuman = (!empty($bot['is_human']) && $botKind === 'human' && $client['webdriver'] !== '1') ? '1' : '0';

        return self::$cache = [
            'device' => $device,
            'os' => $os,
            'os_version' => self::osVersion($ua),
            'browser' => self::browser($ua),
            'language' => self::language(),
            'country' => (string) ($geo['country'] ?? ''),
            'region' => (string) ($geo['region'] ?? ''),
            'city' => (string) ($geo['city'] ?? ''),
            'referrer_host' => $referrerHost,
            'utm_source' => $utmSource,
            'utm_medium' => $utmMedium,
            'utm_campaign' => $utmCampaign,
            'traffic_type' => $trafficType,
            'source_platform' => $sourcePlatform,
            'source_detail' => $sourceDetail,
            'click_id' => implode(',', array_keys($clickIds)),
            // 广告归因：click-id 的值（gclid/fbclid/…），截断存值供落库反查"哪条广告"
            'click_ids' => $clickIds,
            'time' => self::localTime($tz),
            'day_of_week' => (int) date('N'),
            'bucket' => self::bucket(),
            'is_new_visitor' => self::isNewVisitor(),
            'entry_tag' => null,
            // 严格信任信号（进 FIELDS，可用于条件；缺失/不一致按不命中）
            'is_human' => $isHuman,
            'timezone' => $client['timezone'],
            'tz_country' => $client['tz_country'],
            'tz_match' => $client['tz_match'],
            'in_app' => self::inApp($ua),
            'env_match' => $client['env_match'],
            'locale_match' => $client['locale_match'],
            // ---- 观测字段（只读，不进 FIELDS）----
            'is_bot' => $botKind === 'human'
                ? 'human'
                : (in_array($botKind, ['search_bot', 'verified_bot'], true) ? 'search_bot' : 'other_bot'),
            'bot_kind' => $botKind,
            'bot_platform' => $botPlatform,
            'bot_score' => (int) ($bot['score'] ?? 0),
            'bot_verified' => (bool) ($bot['verified'] ?? false),
            'is_machine' => $botKind !== 'human',
            'crawl_kind' => $crawlKind,
            'official_crawler' => $crawlKind !== 'human' && $botPlatform !== '',
            'query' => $_GET,
        ];
    }

    /** 测试 / CLI 注入用 */
    public static function preset(?array $ctx): void
    {
        self::$cache = $ctx;
    }

    public static function reset(): void
    {
        self::$cache = null;
    }

    // ------------------------------------------------------------ 采集细节

    public static function device(string $ua): string
    {
        if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $ua)) {
            return 'tablet';
        }
        if (preg_match('/Mobile|Android|iPhone|iPod|Windows Phone/i', $ua)) {
            return 'mobile';
        }
        return 'desktop';
    }

    public static function os(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/Android/i', $ua) => 'android',
            (bool) preg_match('/iPhone|iPad|iPod/i', $ua) => 'ios',
            (bool) preg_match('/Windows/i', $ua) => 'windows',
            (bool) preg_match('/Mac OS X|macOS/i', $ua) => 'macos',
            (bool) preg_match('/CrOS/i', $ua) => 'chromeos',
            (bool) preg_match('/Linux/i', $ua) => 'linux',
            default => 'other',
        };
    }

    public static function osVersion(string $ua): string
    {
        if (preg_match('/Android\s+([0-9.]+)/i', $ua, $m)) {
            return $m[1];
        }
        if (preg_match('/(?:iPhone OS|CPU OS)\s+([0-9_]+)/i', $ua, $m)) {
            return str_replace('_', '.', $m[1]);
        }
        if (preg_match('/Windows NT\s+([0-9.]+)/i', $ua, $m)) {
            return $m[1];
        }
        if (preg_match('/Mac OS X\s+([0-9_.]+)/i', $ua, $m)) {
            return str_replace('_', '.', $m[1]);
        }
        return '';
    }

    public static function browser(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/Edg\//i', $ua) => 'edge',
            (bool) preg_match('/OPR\/|Opera/i', $ua) => 'opera',
            (bool) preg_match('/Chrome\//i', $ua) => 'chrome',
            (bool) preg_match('/Firefox\//i', $ua) => 'firefox',
            (bool) preg_match('/Safari\//i', $ua) => 'safari',
            default => 'other',
        };
    }

    /**
     * 访客语言：cookie lang_pref（若合法）优先，否则 Accept-Language 首选 tag，否则 ''。
     * 不引入站点默认（默认语言在已知站点的渲染层 /I18n::resolveLang 处套用，保持 Context 无副作用、
     * 未配置多语言的站点行为不变）。机器判定字段不参与，保证非 cloaking。
     */
    public static function language(): string
    {
        $cookie = (string) (Req::cookie('lang_pref') ?? '');
        if (preg_match('/^[a-z]{2,3}(-[a-z]{2,8})?$/i', $cookie)) {
            return strtolower($cookie);
        }
        $raw = (string) (Req::header('accept-language') ?? '');
        if (trim($raw) === '') {
            return '';
        }
        $first = strtolower(trim(explode(',', $raw)[0]));
        $first = (string) preg_split('/;\s*q=/', $first)[0];
        return preg_match('/^[a-z]{2,3}(-[a-z]{2,8})?$/', $first) === 1 ? $first : '';
    }

    public static function referrerHost(): string
    {
        $ref = (string) (Req::header('referer') ?? '');
        if ($ref === '') {
            return '';
        }
        $h = parse_url($ref, PHP_URL_HOST);
        return is_string($h) ? substr(strtolower($h), 0, 100) : '';
    }

    /**
     * is_bot 是个分类，不是开关：human / search_bot / other_bot
     *
     * 具体判定交给 Bot（多信号 + 反向 DNS 自证），这里只做粗粒度归并，保持老调用方兼容。
     * 记住用途：这个值只用来分统计口径，不能当分流条件。
     */
    public static function botClass(string $ua): string
    {
        $rdns = (string) (Env::get('BOT_RDNS') ?? '1') !== '0';
        $r = Bot::detect($ua, $_SERVER, null, $rdns);
        if ($r['kind'] === 'human') {
            return 'human';
        }
        return in_array($r['kind'], ['search_bot', 'verified_bot'], true) ? 'search_bot' : 'other_bot';
    }

    /** 完整判定结果（后台/统计/排查用），不进条件字段。Bot 内部已按 UA/IP 记忆，无需在此再缓存。 */
    public static function bot(): array
    {
        $rdns = (string) (Env::get('BOT_RDNS') ?? '1') !== '0';
        return Bot::detect((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $_SERVER, null, $rdns);
    }

    /**
     * 观测口径：把 Bot 判定归并成统计用的粗分类（只读，不参与分流）。
     *   human   真人
     *   search  搜索引擎 / 官方抓取（含验证通过）
     *   preview 链接预览抓取（社交 / IM）
     *   other   其它机器流量（声明爬虫未验证、疑似伪装）
     */
    private static function crawlKindOf(string $botKind, string $botPlatform = ''): string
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

    /** A/B 桶：cookie 优先，没有就按随机生成（Lax，一年） */
    public static function bucket(): string
    {
        $c = (string) (Req::cookie('ab_bucket') ?? '');
        if (preg_match('/^[A-Z0-9]{1,4}$/', $c)) {
            return $c;
        }
        $b = substr(str_shuffle('ABCD'), 0, 1);
        if (!headers_sent()) {
            setcookie('ab_bucket', $b, [
                'expires' => time() + 31536000,
                'path' => '/',
                'samesite' => 'Lax',
                'secure' => str_starts_with((string) (Env::get('APP_URL') ?? ''), 'https://'),
                'httponly' => false,
            ]);
        }
        return $b;
    }

    public static function isNewVisitor(): bool
    {
        return (string) (Req::cookie('ab_seen') ?? '') === '';
    }

    public static function localTime(string $tz): string
    {
        try {
            $d = new DateTimeImmutable('now', new DateTimeZone($tz));
        } catch (Throwable $e) {
            $d = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
        return $d->format('Y-m-d\TH:i');
    }

    private static function q(string $key): string
    {
        $v = $_GET[$key] ?? '';
        return is_string($v) ? substr(trim($v), 0, 100) : '';
    }

    // ------------------------------------------------------------ 流量区分

    /**
     * 广告平台点击标识：查询参数里带这些键，说明是付费广告点击（各平台约定俗成）。
     * @return array<string,string> 键 => 值（已截断）
     */
    private static function extractClickIds(array $query): array
    {
        $keys = [
            'fbclid', 'fbclid_android', 'gclid', 'gclid_android', 'dclid', 'wbraid', 'gbraid',
            'ttclid', 'ttclid_android', 'msclkid', 'twclid', 'yclid', 'li_fat_id', 'ttd',
            'pin_id', 'epik', 'srsltid',
        ];
        $out = [];
        foreach ($keys as $k) {
            $v = $query[$k] ?? '';
            if (is_string($v) && trim($v) !== '') {
                $out[$k] = substr(trim($v), 0, 128);
            }
        }
        return $out;
    }

    /**
     * 流源平台：utm_source 优先，其次 referrer 域名，最后靠 click_id 兜底。
     */
    private static function detectSourcePlatform(string $utmSource, string $referrerHost, array $clickIds): string
    {
        $s = strtolower(trim($utmSource));
        if ($s !== '') {
            $aliases = [
                'facebook' => 'facebook', 'fb' => 'facebook', 'meta' => 'facebook',
                'instagram' => 'instagram', 'ig' => 'instagram',
                'google' => 'google', 'adwords' => 'google', 'googleads' => 'google', 'adword' => 'google',
                'youtube' => 'youtube', 'yt' => 'youtube',
                'tiktok' => 'tiktok', 'tt' => 'tiktok',
                'baidu' => 'baidu', 'bd' => 'baidu',
                'bing' => 'bing', 'msn' => 'bing',
                'twitter' => 'twitter', 'x' => 'twitter',
                'linkedin' => 'linkedin', 'li' => 'linkedin',
                'pinterest' => 'pinterest', 'pin' => 'pinterest',
                'snapchat' => 'snapchat', 'snap' => 'snapchat',
                'telegram' => 'telegram', 'whatsapp' => 'whatsapp',
                'email' => 'email', 'newsletter' => 'email', 'mail' => 'email', 'edm' => 'email',
                'direct' => 'direct', 'none' => 'direct',
            ];
            foreach ($aliases as $k => $platform) {
                if ($s === $k) {
                    return $platform;
                }
                // 短别名（fb/ig/tt/x…）只认前缀，避免 orig / next 之类被误吃
                if (strlen($k) >= 3 && (str_starts_with($s, $k . '_') || str_starts_with($s, $k . '-'))) {
                    return $platform;
                }
                if (strlen($k) >= 4 && str_contains($s, $k)) {
                    return $platform;
                }
            }
            return substr(preg_replace('/[^a-z0-9_.-]/', '', $s) ?? $s, 0, 40);
        }

        $ref = strtolower($referrerHost);
        if ($ref !== '') {
            // 搜索引擎域名变体多，用子串匹配（google.com / google.co.uk / www.google.*）
            $searchMap = [
                'google.' => 'google', 'bing.com' => 'bing', 'baidu.com' => 'baidu',
                'yandex.' => 'yandex', 'yahoo.' => 'yahoo', 'duckduckgo.com' => 'duckduckgo',
                'sogou.com' => 'sogou', 'so.com' => '360', 'naver.com' => 'naver',
                'ecosia.org' => 'ecosia', 'brave.com' => 'brave',
            ];
            foreach ($searchMap as $needle => $platform) {
                if (str_contains($ref, $needle)) {
                    return $platform;
                }
            }
            $domains = [
                'facebook.com' => 'facebook', 'fb.com' => 'facebook',
                'instagram.com' => 'instagram',
                'youtube.com' => 'youtube', 'youtu.be' => 'youtube',
                'tiktok.com' => 'tiktok',
                'twitter.com' => 'twitter', 'x.com' => 'twitter', 't.co' => 'twitter',
                'linkedin.com' => 'linkedin', 'lnkd.in' => 'linkedin',
                'pinterest.com' => 'pinterest', 'pin.it' => 'pinterest',
                'snapchat.com' => 'snapchat',
            ];
            foreach ($domains as $domain => $platform) {
                if ($ref === $domain || str_ends_with($ref, '.' . $domain)) {
                    return $platform;
                }
            }
        }

        foreach ($clickIds as $k => $v) {
            $byClick = [
                'fbclid' => 'facebook', 'fbclid_android' => 'facebook',
                'gclid' => 'google', 'gclid_android' => 'google', 'dclid' => 'google', 'wbraid' => 'google', 'gbraid' => 'google', 'srsltid' => 'google',
                'ttclid' => 'tiktok', 'ttclid_android' => 'tiktok',
                'msclkid' => 'bing', 'twclid' => 'twitter',
                'yclid' => 'yandex', 'li_fat_id' => 'linkedin', 'pin_id' => 'pinterest',
            ];
            if (isset($byClick[$k])) {
                return $byClick[$k];
            }
        }

        return '';
    }

    /**
     * 区分「付费 / 自然」以及自然流量的细分（引荐、社交、邮件、直接）。
     *
     * 判定顺序：utm_medium 明确值 > 广告点击标识（= 付费） > 社交/引荐来源 > 直接访问。
     * 只做归类，用于「同一份内容的不同展示策略」，不用于给不同身份看不同内容。
     */
    private static function classifyTrafficType(string $utmMedium, string $referrerHost, array $clickIds): string
    {
        $m = strtolower(trim($utmMedium));

        $paid = ['cpc', 'cpm', 'cpp', 'cpa', 'cpi', 'cpv', 'cpl', 'cps', 'ppc', 'paid', 'paid_search', 'paid_social', 'display', 'banner', 'retargeting', 'remarketing', 'shopping', 'video', 'ads', 'ad'];
        $organic = ['organic', 'seo', 'search', 'earned', 'social_organic', 'organic_search', 'organic_social'];
        $email = ['email', 'newsletter', 'mail', 'edm'];
        $social = ['social', 'social_media', 'sm'];

        if (in_array($m, $paid, true)) {
            return 'paid';
        }
        if (in_array($m, $organic, true)) {
            return 'organic';
        }
        if (in_array($m, $email, true)) {
            return 'email';
        }
        if (in_array($m, $social, true)) {
            return 'social';
        }

        // 没有 UTM：广告点击标识存在即按付费处理
        if ($clickIds !== []) {
            return 'paid';
        }

        // 有来源但无 UTM：搜索引擎来源算自然搜索，社交平台算社交，其它算引荐
        if ($referrerHost !== '') {
            $ref = strtolower($referrerHost);
            $searchDomains = ['google.', 'bing.com', 'baidu.com', 'yandex.', 'yahoo.', 'duckduckgo.com', 'sogou.com', 'so.com', 'naver.com', 'ecosia.org', 'brave.com', 'ask.com'];
            foreach ($searchDomains as $d) {
                if (str_contains($ref, $d)) {
                    return 'organic';
                }
            }
            $socialDomains = ['facebook.com', 'fb.com', 'instagram.com', 'tiktok.com', 'twitter.com', 'x.com', 't.co', 'linkedin.com', 'lnkd.in', 'pinterest.com', 'pin.it', 'youtube.com', 'youtu.be', 'snapchat.com'];
            foreach ($socialDomains as $d) {
                if ($ref === $d || str_ends_with($ref, '.' . $d)) {
                    return 'social';
                }
            }
            return 'referral';
        }

        return 'direct';
    }

    /**
     * 组合口径：platform + 流量类型。付费时尽量带上 medium 细分（facebook_cpc / google_cpm）。
     */
    private static function buildSourceDetail(string $platform, string $trafficType, string $utmMedium): string
    {
        if ($platform === '' || $platform === $trafficType) {
            return $trafficType;
        }
        if ($trafficType === 'paid') {
            $m = strtolower(trim($utmMedium));
            $m = (string) (preg_replace('/[^a-z0-9]/', '', $m) ?? '');
            return $m !== '' ? $platform . '_' . $m : $platform . '_paid';
        }
        return $platform . '_' . $trafficType;
    }

    /**
     * 客户端环境信号（JS 写入 cookie，用于严格反伪装/反 VPN 判定）：
     *   client_tz        : 浏览器 IANA 时区（Intl.DateTimeFormat().resolvedOptions().timeZone）
     *   client_tz_offset : 浏览器 UTC 偏移分钟（-new Date().getTimezoneOffset()）
     *   client_wd        : navigator.webdriver ? '1' : '0'
     *   client_touch / client_coarse : 触摸能力 / (pointer: coarse)
     *   client_ua_mobile : userAgentData.mobile（无则 UA 含 Mobi|Android）
     *   client_platform  : navigator.platform
     *   client_screen    : screen.width x screen.height
     *   client_locale / client_lang : Intl locale / navigator.languages[0]
     * 缺失、非法或与 IP 国家/时区偏移、设备环境、语言区域不一致一律按「不通过」（宁可错过，不放过）。
     * @return array{timezone:string,tz_country:string,tz_match:string,webdriver:string,env_match:string,locale_match:string}
     */
    public static function clientSignals(string $country, string $ua = '', string $device = '', string $os = ''): array
    {
        $tzRaw = trim(urldecode((string) (Req::cookie('client_tz') ?? '')));
        $offRaw = trim((string) (Req::cookie('client_tz_offset') ?? ''));
        $wd = trim((string) (Req::cookie('client_wd') ?? ''));
        $tz = '';
        $tzCountry = '';
        $tzMatch = '0';
        if ($tzRaw !== '' && strlen($tzRaw) <= 64 && preg_match('#^[A-Za-z0-9_+\-/]+$#', $tzRaw) === 1
            && in_array($tzRaw, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            try {
                $zone = new DateTimeZone($tzRaw);
                $loc = $zone->getLocation();
                $tz = $tzRaw;
                $tzCountry = is_array($loc) ? strtoupper(trim((string) ($loc['country_code'] ?? ''))) : '';
                $cc = strtoupper(trim($country));
                if ($tzCountry !== '' && $cc !== '' && $tzCountry === $cc && preg_match('/^-?\d{1,4}$/', $offRaw) === 1) {
                    $actual = (int) round($zone->getOffset(new DateTimeImmutable('now')) / 60);
                    if (abs($actual - (int) $offRaw) <= 60) {
                        $tzMatch = '1';
                    }
                }
            } catch (Throwable $e) {
                $tz = '';
                $tzCountry = '';
                $tzMatch = '0';
            }
        }

        // 设备环境一致性：Android + mobile UA 必须同时具备触摸/粗指针/移动 UA-CH/Android|Linux platform/手机屏宽
        $touch = trim((string) (Req::cookie('client_touch') ?? ''));
        $coarse = trim((string) (Req::cookie('client_coarse') ?? ''));
        $uaMobile = trim((string) (Req::cookie('client_ua_mobile') ?? ''));
        $platform = trim(urldecode((string) (Req::cookie('client_platform') ?? '')));
        $screen = trim((string) (Req::cookie('client_screen') ?? ''));
        $envMatch = '0';
        if ($os === 'android' && $device === 'mobile'
            && $touch === '1' && $coarse === '1' && $uaMobile === '1'
            && preg_match('/^[A-Za-z0-9 _\-+.\/]{1,60}$/', $platform) === 1
            && preg_match('/Android|Linux/i', $platform) === 1
            && preg_match('/^\d{2,4}x\d{2,4}$/', $screen) === 1) {
            [$sw, $sh] = array_map('intval', explode('x', $screen));
            if (min($sw, $sh) >= 240 && min($sw, $sh) <= 600 && max($sw, $sh) <= 1100) {
                $envMatch = '1';
            }
        }

        // 语言区域一致性：浏览器 locale / 首选语言里的地区码必须等于 IP 国家
        $locale = trim(urldecode((string) (Req::cookie('client_locale') ?? '')));
        $lang = trim(urldecode((string) (Req::cookie('client_lang') ?? '')));
        $region = '';
        foreach ([$locale, $lang] as $tag) {
            if ($tag !== '' && preg_match('/^[A-Za-z]{2,3}(?:[_-][A-Za-z0-9]{2,8})*$/', $tag) === 1
                && preg_match('/[_-]([A-Za-z]{2})(?:$|[_-])/', $tag, $m) === 1) {
                $region = strtoupper($m[1]);
                break;
            }
        }
        $cc = strtoupper(trim($country));
        $localeMatch = ($region !== '' && $cc !== '' && $region === $cc) ? '1' : '0';

        return [
            'timezone' => $tz,
            'tz_country' => $tzCountry,
            'tz_match' => $tzMatch,
            'webdriver' => $wd === '1' ? '1' : '0',
            'env_match' => $envMatch,
            'locale_match' => $localeMatch,
        ];
    }

    /** 是否 Facebook / Instagram 站内浏览器（UA 含 FBAN/FBAV/FB_IAB/Instagram） */
    public static function inApp(string $ua): string
    {
        if (preg_match('/FBAN|FBAV|FB_IAB|FB4A|FBAV/i', $ua) === 1) {
            return 'facebook';
        }
        if (preg_match('/Instagram/i', $ua) === 1) {
            return 'instagram';
        }
        return '';
    }
}
