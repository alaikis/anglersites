<?php
/**
 * 访客判定：这一条请求，是真人浏览器，还是机器抓取。
 *
 * 用途边界（写死在设计里，不是口头约定）：
 *   ✅ 统计口径：把机器流量从报表里剔掉，让转化率、访问量、地域分布只算真人。
 *   ✅ 运营观测：平台预览/抓取器什么时候来过、抓了什么页、一天几次。
 *   ✅ 安全排查：谁在扫站、扫的节奏。
 *   ❌ 内容下发的判断依据：本类的返回值不进 Conditions 白名单，不允许参与响应/分身分流。
 *      换句话说：判定结果只能「看」，不能「用来说话内容」。
 *
 * 判定逻辑：先看声明，再看能不能自证，最后看行为。三层从强到弱：
 *   1) verified_bot  声明 + 反向 DNS 正反双向校验通过（Google/Bing 官方推荐做法），可信度最高。
 *   2) search_bot / preview_bot / declared_bot  只凭 UA 自报，未通过校验。
 *      注意：UA 是最容易被伪造的字段，"自称 Googlebot" 和 "是 Googlebot" 是两件事。
 *   3) suspect_bot   声称自己是真人浏览器，但请求特征不像（缺 Sec-Fetch-*、缺 Accept-Language 等）。
 *   4) human         没有命中任何信号 —— 只代表"没有发现机器特征"，不代表绝对可信。
 *
 * 关于「审核员」：本类不提供、也不打算提供 is_reviewer / is_auditor。
 *   平台审核多数走真实住宅网络、普通浏览器、正常交互，与真人数据同构，不存在可靠信号；
 *   强行去猜只会带来误判，并且一旦拿它去换内容就是踩广告平台的红线。
 *   platform 字段只记录"哪个平台的抓取器来过"，是流水记录，不是身份识别。
 */
declare(strict_types=1);

final class Bot
{
    /** 判定档位，从强到弱 */
    public const KINDS = ['human', 'verified_bot', 'search_bot', 'preview_bot', 'declared_bot', 'suspect_bot'];

    /** 疑似伪装真人的累计分阈值 */
    private const SUSPECT_THRESHOLD = 50;

    /**
     * 平台识别表：UA 特征 => [platform, 归类]
     * 归类决定落库后的 bot_kind，platform 仅用于观测。
     */
    private const PLATFORMS = [
        '/Googlebot|Google-InspectionTool|AdsBot-Google|Mediapartners-Google|APIs-Google|FeedFetcher-Google|Storebot-Google/i' => ['google', 'search_bot'],
        '/bingbot|BingPreview|adidxbot|msnbot/i' => ['bing', 'search_bot'],
        '/YandexBot|YandexImages|YandexMetrika/i' => ['yandex', 'search_bot'],
        '/Baiduspider|BaiduSpider/i' => ['baidu', 'search_bot'],
        '/DuckDuckBot/i' => ['duckduckgo', 'search_bot'],
        '/Applebot/i' => ['apple', 'search_bot'],
        '/Bytespider|ByteDance/i' => ['bytedance', 'search_bot'],
        '/Sogou|360Spider|ShenmaBot|PetalBot/i' => ['cn_search', 'search_bot'],
        // 社交/IM 链接预览：不是真人打开，但也不是搜索抓取，单独归类便于看"平台来抓过预览"
        '/facebookexternalhit|Facebot|meta-externalagent|facebookcatalog/i' => ['meta', 'preview_bot'],
        '/Twitterbot/i' => ['twitter', 'preview_bot'],
        '/LinkedInBot/i' => ['linkedin', 'preview_bot'],
        '/Slackbot|Slack-ImgProxy/i' => ['slack', 'preview_bot'],
        '/TelegramBot/i' => ['telegram', 'preview_bot'],
        '/WhatsApp/i' => ['whatsapp', 'preview_bot'],
        '/Discordbot/i' => ['discord', 'preview_bot'],
        '/Pinterestbot/i' => ['pinterest', 'preview_bot'],
        // AI 抓取与 SEO 爬虫
        '/GPTBot|OAI-SearchBot|ChatGPT-User/i' => ['openai', 'declared_bot'],
        '/ClaudeBot|anthropic-ai/i' => ['anthropic', 'declared_bot'],
        '/AhrefsBot|SemrushBot|MJ12bot|DotBot|DataForSeoBot/i' => ['seo_tool', 'declared_bot'],
        '/Amazonbot/i' => ['amazon', 'declared_bot'],
        '/UptimeRobot|Pingdom|StatusCake|BetterUptime/i' => ['monitor', 'declared_bot'],
    ];

    /** 兜底：没匹配到具体平台，但明显自报是机器 */
    private const GENERIC_BOT = '/bot\b|crawler|spider|scraper|headless|phantomjs|curl\/|wget\/|python-requests|python-urllib|go-http-client|java\/|libwww|okhttp|scrapy|httpclient|axios\/|node-fetch/i';

    /** 声称是浏览器却缺这些头，说明不是正经浏览器 */
    private const BROWSER_UA = '/Chrome\/|CriOS\/|Firefox\/|FxiOS\/|Edg\/|EdgiOS\/|OPR\/|Version\/[\d.]+.*Safari/i';

    /**
     * 官方校验用的反向 DNS 后缀白名单（平台 => 允许的 PTR 结尾）
     * 只有 PTR 落在这些域名下、且正查能回到原 IP，才算 verified_bot。
     */
    private const RDNS_SUFFIX = [
        'google' => ['googlebot.com', 'google.com'],
        'bing' => ['search.msn.com'],
        'yandex' => ['yandex.ru', 'yandex.net', 'yandex.com'],
        'baidu' => ['baidu.com', 'baidu.jp'],
        'apple' => ['applebot.apple.com', 'apple.com'],
    ];

    /** @var array<string,array> 同请求内不重复做 DNS */
    private static array $memo = [];

    /**
     * 判定一次请求。
     *
     * @param ?string $ua      用户代理，null 时取 $_SERVER
     * @param array   $server  请求变量，默认 $_SERVER
     * @param ?string $ip      客户端 IP，默认 $_SERVER['REMOTE_ADDR']
     * @param bool    $rdns    是否做反向 DNS 校验（测试里关掉，避免外网依赖）
     * @return array{kind:string,score:int,reasons:string[],platform:string,verified:bool,is_human:bool}
     */
    public static function detect(?string $ua = null, array $server = [], ?string $ip = null, bool $rdns = true): array
    {
        $server ??= [];
        if ($server === []) {
            $server = $_SERVER;
        }
        $ua = $ua ?? (string) ($server['HTTP_USER_AGENT'] ?? '');
        $ip = $ip ?? (string) ($server['REMOTE_ADDR'] ?? '');

        $cacheKey = sha1($ua . '|' . $ip . '|' . ($rdns ? '1' : '0') . '|' . substr(sha1(serialize(self::behaviorInputs($server))), 0, 8));
        if (isset(self::$memo[$cacheKey])) {
            return self::$memo[$cacheKey];
        }

        $reasons = [];

        // ---- 第 0 层：完全没有 UA，不用猜了
        if (trim($ua) === '') {
            return self::$memo[$cacheKey] = self::result('declared_bot', 90, ['ua:empty'], '', false);
        }

        // ---- 第 1 层：UA 自报是机器，看能不能自证
        $decl = self::declared($ua);
        if ($decl !== null) {
            [$platform, $kind, $hit] = $decl;
            $reasons[] = 'ua:' . $hit;

            $verify = self::verify($ip, $platform, $rdns);
            if ($verify['ok']) {
                $reasons[] = $verify['reason'];
                return self::$memo[$cacheKey] = self::result('verified_bot', 99, $reasons, $platform, true);
            }
            // 声明了身份但证明不了：照样记机器流量，但降一档标注，别当可信爬虫
            $reasons[] = $verify['reason'];
            $score = $kind === 'search_bot' ? 70 : ($kind === 'preview_bot' ? 65 : 60);
            return self::$memo[$cacheKey] = self::result($kind, $score, $reasons, $platform, false);
        }

        // ---- 第 2 层：自称真人，看行为像不像
        $signals = self::behaviorSignals($ua, $server);
        $score = 0;
        foreach ($signals as $s) {
            $score += $s[1];
            $reasons[] = $s[0] . '(+' . $s[1] . ')';
        }
        if ($score >= self::SUSPECT_THRESHOLD) {
            return self::$memo[$cacheKey] = self::result('suspect_bot', min(95, $score), $reasons, '', false);
        }

        return self::$memo[$cacheKey] = self::result('human', $score, $reasons === [] ? ['no_signal'] : $reasons, '', false);
    }

    /** 只有一个值可判：是不是"非真人流量"（统计剔除就用它） */
    public static function isMachine(string $kind): bool
    {
        return $kind !== 'human';
    }

    /** 档位的中文名，后台表格和报表都用它 */
    public static function label(string $kind): string
    {
        return [
            'human' => '疑似真人',
            'verified_bot' => '已验证爬虫',
            'search_bot' => '搜索引擎（未验证）',
            'preview_bot' => '链接预览抓取',
            'declared_bot' => '其它机器流量',
            'suspect_bot' => '疑似伪装真人',
            'unknown' => '未判定（老数据）',
        ][$kind] ?? $kind;
    }

    /** 后台/CLI 用的一行说明 */
    public static function explain(array $r): string
    {
        $label = self::label((string) ($r['kind'] ?? ''));

        $out = $label . '（分 ' . $r['score'] . '）';
        if (($r['platform'] ?? '') !== '') {
            $out .= ' · ' . $r['platform'];
        }
        if (($r['reasons'] ?? []) !== []) {
            $out .= ' · ' . implode(', ', $r['reasons']);
        }
        return $out;
    }

    /** 清空判定缓存（测试用） */
    public static function flush(): void
    {
        self::$memo = [];
    }

    // ------------------------------------------------------------ 内部

    /** @return array{0:string,1:string,2:string}|null [platform, kind, 命中词] */
    private static function declared(string $ua): ?array
    {
        foreach (self::PLATFORMS as $re => $meta) {
            if (preg_match($re, $ua) === 1) {
                return [$meta[0], $meta[1], $meta[0]];
            }
        }
        if (preg_match(self::GENERIC_BOT, $ua) === 1) {
            return ['', 'declared_bot', 'generic'];
        }
        return null;
    }

    /**
     * 声称的身份与来源 IP 是否对得上。
     * 标准做法是正向确认：PTR 落在允许域名下，再把域名解析回去，必须还是这个 IP。
     *
     * @return array{ok:bool,reason:string}
     */
    private static function verify(string $ip, string $platform, bool $rdns): array
    {
        if ($platform === '' || !isset(self::RDNS_SUFFIX[$platform])) {
            return ['ok' => false, 'reason' => 'verify:unsupported'];
        }
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return ['ok' => false, 'reason' => 'verify:no_ip'];
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return ['ok' => false, 'reason' => 'verify:private_ip'];
        }

        // 若本地维护了官方网段清单，先做一次快速命中（省掉一次 DNS）
        if (self::inOfficialRange($ip, $platform)) {
            return ['ok' => true, 'reason' => 'ip:official_range'];
        }

        if (!$rdns) {
            return ['ok' => false, 'reason' => 'verify:skipped'];
        }

        $host = @gethostbyaddr($ip);
        if (!is_string($host) || $host === '' || $host === $ip) {
            return ['ok' => false, 'reason' => 'verify:no_ptr'];
        }
        $host = rtrim(strtolower($host), '.');

        $matched = false;
        foreach (self::RDNS_SUFFIX[$platform] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            return ['ok' => false, 'reason' => 'verify:ptr_mismatch'];
        }

        // 正查回验：防 DNS 伪造 PTR
        $back = @gethostbyname($host);
        if (!is_string($back) || $back !== $ip) {
            return ['ok' => false, 'reason' => 'verify:fcrdns_mismatch'];
        }

        return ['ok' => true, 'reason' => 'ptr:' . $host];
    }

    /**
     * 官方网段清单（可选）：data/bot-ranges.json
     * 格式 {"google":["66.249.64.0/19"],"bing":["40.77.167.0/24"]}
     * 文件不存在就只走 DNS 校验，不报错。
     */
    private static function inOfficialRange(string $ip, string $platform): bool
    {
        static $ranges = null;
        if ($ranges === null) {
            $ranges = [];
            $file = dirname(__DIR__) . '/data/bot-ranges.json';
            if (is_file($file)) {
                $raw = json_decode((string) file_get_contents($file), true);
                if (is_array($raw)) {
                    $ranges = $raw;
                }
            }
        }
        if (!isset($ranges[$platform]) || !is_array($ranges[$platform])) {
            return false;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($ranges[$platform] as $cidr) {
            if (self::cidrMatch($bin, (string) $cidr)) {
                return true;
            }
        }
        return false;
    }

    private static function cidrMatch(string $binIp, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2) {
            return false;
        }
        $binNet = @inet_pton($parts[0]);
        if ($binNet === false || strlen($binNet) !== strlen($binIp)) {
            return false;
        }
        $bits = (int) $parts[1];
        $maxBits = strlen($binIp) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        if ($bits === 0) {
            return true;
        }
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (strncmp($binIp, $binNet, $bytes) !== 0) {
            return false;
        }
        if ($rest === 0) {
            return true;
        }
        $mask = chr(0xFF << (8 - $rest) & 0xFF);
        return (($binIp[$bytes] & $mask) === ($binNet[$bytes] & $mask));
    }

    /**
     * 自称浏览器但行为不像的信号，每条带权重。
     * 权重是经验值，只求方向对，不追求学术精确。
     *
     * @return array<int,array{0:string,1:int}>
     */
    private static function behaviorSignals(string $ua, array $server): array
    {
        $out = [];
        $claimsBrowser = preg_match(self::BROWSER_UA, $ua) === 1;

        if (preg_match('/headless|puppeteer|playwright|selenium|phantomjs|nightmare|electron\//i', $ua) === 1) {
            $out[] = ['ua:automation_marker', 50];
        }
        if (mb_strlen($ua) < 25) {
            $out[] = ['ua:too_short', 40];
        }
        if ($claimsBrowser && !isset($server['HTTP_SEC_FETCH_MODE'])) {
            // 2020 年后主流浏览器都会带 Sec-Fetch-*，缺了基本就是脚本
            $out[] = ['header:no_sec_fetch', 25];
        }
        if (!isset($server['HTTP_ACCEPT_LANGUAGE'])) {
            $out[] = ['header:no_accept_language', 10];
        }
        if (isset($server['HTTP_ACCEPT']) && stripos((string) $server['HTTP_ACCEPT'], 'text/html') === false) {
            $out[] = ['header:accept_not_html', 20];
        }
        if (($server['SERVER_PROTOCOL'] ?? '') === 'HTTP/1.0') {
            $out[] = ['proto:http_1_0', 15];
        }
        if (($server['REQUEST_METHOD'] ?? '') === 'HEAD') {
            $out[] = ['method:head', 20];
        }
        if ($claimsBrowser && !isset($server['HTTP_ACCEPT_ENCODING'])) {
            $out[] = ['header:no_accept_encoding', 10];
        }

        return $out;
    }

    /** 只参与缓存的键，避免只看 UA/IP 把不同请求判成同一个 */
    private static function behaviorInputs(array $server): array
    {
        return [
            isset($server['HTTP_SEC_FETCH_MODE']),
            isset($server['HTTP_ACCEPT_LANGUAGE']),
            (string) ($server['HTTP_ACCEPT'] ?? ''),
            (string) ($server['SERVER_PROTOCOL'] ?? ''),
            (string) ($server['REQUEST_METHOD'] ?? ''),
            isset($server['HTTP_ACCEPT_ENCODING']),
        ];
    }

    private static function result(string $kind, int $score, array $reasons, string $platform, bool $verified): array
    {
        return [
            'kind' => $kind,
            'score' => $score,
            'reasons' => $reasons,
            'platform' => $platform,
            'verified' => $verified,
            'is_human' => $kind === 'human',
        ];
    }
}
