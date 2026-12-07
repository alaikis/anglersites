<?php
/**
 * 请求上下文：一次请求只算一次。
 *
 * 这里只采集「站点渲染需要知道的那点事」，不落库、不写日志、不带 UA 原文。
 * 字段白名单（对外口径）：
 *   device / os / os_version / browser / language
 *   country / region / city
 *   referrer_host / utm_source / utm_medium / utm_campaign / query.*
 *   time / day_of_week / bucket / is_new_visitor / entry_tag
 *
 * 不提供：user_agent_raw、is_reviewer、is_auditor 之类的东西。
 *
 * 关于 is_bot：采集结果里仍带 is_bot（后台看板显示用），但它**不在 FIELDS 里**，
 * 因此不能写进条件表达式、不能参与响应/分身分流。机器判定只服务统计与排查，
 * 详见 app/Bot.php 顶部的用途边界说明。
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
        'time', 'day_of_week', 'bucket', 'is_new_visitor', 'entry_tag',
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

        return self::$cache = [
            'device' => self::device($ua),
            'os' => self::os($ua),
            'os_version' => self::osVersion($ua),
            'browser' => self::browser($ua),
            'language' => self::language(),
            'country' => (string) ($geo['country'] ?? ''),
            'region' => (string) ($geo['region'] ?? ''),
            'city' => (string) ($geo['city'] ?? ''),
            'referrer_host' => self::referrerHost(),
            'utm_source' => self::q('utm_source'),
            'utm_medium' => self::q('utm_medium'),
            'utm_campaign' => self::q('utm_campaign'),
            'time' => self::localTime($tz),
            'day_of_week' => (int) date('N'),
            'bucket' => self::bucket(),
            'is_new_visitor' => self::isNewVisitor(),
            'entry_tag' => null,
            'is_bot' => self::botClass($ua),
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

    /** 完整判定结果（后台/统计/排查用），不进条件字段 */
    public static function bot(): array
    {
        static $memo = null;
        if ($memo !== null) {
            return $memo;
        }
        $rdns = (string) (Env::get('BOT_RDNS') ?? '1') !== '0';
        return $memo = Bot::detect((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $_SERVER, null, $rdns);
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
}
