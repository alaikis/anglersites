<?php
/**
 * 风险分：把「这次请求有多可疑」压成一个 0-100 的数，落在事件流水里。
 *
 * 用途边界（和 Bot.php 同一条线，写死在设计里）：
 *   ✅ 统计剔除：报表里按风险档过滤，看真人流量、看异常比例。
 *   ✅ 流量排查：谁在扫站、哪个 IP 段在刷、什么时候开始的。
 *   ✅ 运营观测：风险分构成可解释，每次都能说清"为什么给这个分"。
 *   ❌ 内容下发：risk_score / risk_band / risk_parts / fp_weak 全部不进 Conditions 白名单，
 *      不允许作为响应或分身的分流条件。分高只能"被看见"，不能"被换一套内容"。
 *
 * 分怎么来的（乘性无、纯加权，便于解释）：
 *   1) 判定层：Bot::detect() 的档位给一个基础分（已验证爬虫最低，疑似伪装真人最高）。
 *   2) 请求特征层：服务端请求头本身就自相矛盾的地方（自称 Chromium 却没有 Sec-CH-UA 等）。
 *   3) 行为层：同 IP 摘要最近 10 分钟的请求密度、路径发散度、404 占比。
 *   4) 弱指纹层：服务端可算的弱指纹（UA + 语言 + 编码 + 客户端提示 + IP /24），
 *      看它是否在短时间内跨多个 IP 摘要出现 —— 换 IP 不换设备的典型特征。
 *
 * 弱指纹说明（重要）：
 *   这是纯服务端签名，不是浏览器端 JS 指纹。它区分不了同型号同版本的两台机器，
 *   只能做"同一签名短时间内换了很多 IP"这类粗筛。真正的浏览器指纹（canvas/webgl/audio）
 *   要前端执行 JS 才能拿到，属于后续 client_fp 回传层的事，不在这里假装有。
 */
declare(strict_types=1);

final class Risk
{
    /** 分档阈值：<MEDIUM 低，<HIGH 中，其余高 */
    public const BAND_MEDIUM = 30;
    public const BAND_HIGH = 65;

    /** 行为窗口（分钟）：只看最近这段，避免历史包袱 */
    private const WINDOW_MIN = 10;

    /** 弱指纹跨 IP 的观察窗（分钟） */
    private const FP_WINDOW_MIN = 60;

    /** 判定档位的基础分 */
    private const BASE = [
        'human' => 0,
        'verified_bot' => 5,
        'search_bot' => 25,
        'preview_bot' => 30,
        'declared_bot' => 35,
        'suspect_bot' => 55,
        'unknown' => 0,
    ];

    /**
     * 算一次风险分。同一请求内只算一次（memo）。
     *
     * @param array $bot    Bot::detect() 的返回值
     * @param array $server 默认 $_SERVER，测试时可注入
     * @param string|null $ipHash IP 摘要，传 null 时用 ResponsePool::ipHash()
     * @return array{score:int,band:string,parts:array<string,int>,reasons:array<int,string>,fp_weak:string}
     */
    public static function evaluate(array $bot, array $server = [], ?string $ipHash = null): array
    {
        if ($server === []) {
            $server = $_SERVER;
        }
        $ipHash = $ipHash ?? self::safeIpHash();

        $parts = [];
        $reasons = [];
        $score = 0;

        // ---- 1) 判定层
        $kind = (string) ($bot['kind'] ?? 'unknown');
        $base = self::BASE[$kind] ?? 0;
        if ($base > 0) {
            $parts['bot'] = $base;
            $score += $base;
            $reasons[] = 'bot:' . $kind . '(+' . $base . ')';
        }

        // ---- 2) 请求特征层：只看"自相矛盾"和"缺失"，不重复 Bot 已计过的项
        foreach (self::headerSignals($server, $bot) as [$name, $delta]) {
            $parts[$name] = ($parts[$name] ?? 0) + $delta;
            $score += $delta;
            $reasons[] = $name . '(+' . $delta . ')';
        }

        // ---- 3) 行为层
        foreach (self::behaviorSignals($ipHash) as [$name, $delta]) {
            $parts[$name] = ($parts[$name] ?? 0) + $delta;
            $score += $delta;
            $reasons[] = $name . '(+' . $delta . ')';
        }

        // ---- 4) 弱指纹层
        $fp = self::fingerprint($server);
        foreach (self::fingerprintSignals($fp, $ipHash) as [$name, $delta]) {
            $parts[$name] = ($parts[$name] ?? 0) + $delta;
            $score += $delta;
            $reasons[] = $name . '(+' . $delta . ')';
        }

        $score = max(0, min(100, $score));

        return [
            'score' => $score,
            'band' => self::band($score),
            'parts' => $parts,
            'reasons' => $reasons === [] ? ['no_signal'] : $reasons,
            'fp_weak' => $fp,
        ];
    }

    /** 分数 -> 档位 */
    public static function band(int $score): string
    {
        if ($score >= self::BAND_HIGH) {
            return 'high';
        }
        if ($score >= self::BAND_MEDIUM) {
            return 'medium';
        }
        return 'low';
    }

    /** 档位中文名，后台/报表统一口径 */
    public static function label(string $band): string
    {
        return [
            'low' => '低风险',
            'medium' => '中风险',
            'high' => '高风险',
            'unknown' => '未评分（老数据）',
        ][$band] ?? $band;
    }

    /**
     * 弱指纹（服务端）：同 UA/语言/编码/客户端提示/IP 段的稳定组合。
     * 换密钥即失效，不落明文请求头。
     */
    public static function fingerprint(array $server = []): string
    {
        if ($server === []) {
            $server = $_SERVER;
        }
        $ip = (string) ($server['REMOTE_ADDR'] ?? '');
        $net = '';
        if ($ip !== '') {
            $parts = explode('.', $ip);
            if (count($parts) === 4) {
                $net = $parts[0] . '.' . $parts[1] . '.' . $parts[2];
            } else {
                $net = substr($ip, 0, 12);
            }
        }
        $raw = implode('|', [
            (string) ($server['HTTP_USER_AGENT'] ?? ''),
            (string) ($server['HTTP_ACCEPT'] ?? ''),
            (string) ($server['HTTP_ACCEPT_LANGUAGE'] ?? ''),
            (string) ($server['HTTP_ACCEPT_ENCODING'] ?? ''),
            (string) ($server['HTTP_SEC_CH_UA'] ?? ($server['HTTP_SEC_CH_UA_PLATFORM'] ?? '')),
            $net,
        ]);
        return substr(hash_hmac('sha256', $raw, (string) (Env::get('APP_SECRET') ?: 'anglersites')), 0, 32);
    }

    // ------------------------------------------------------------ 分层信号

    /**
     * 请求特征层：和 Bot::behaviorSignals 不重叠，只补"自相矛盾/细节缺失"。
     *
     * @return array<int,array{0:string,1:int}>
     */
    private static function headerSignals(array $server, array $bot): array
    {
        $out = [];
        $ua = (string) ($server['HTTP_USER_AGENT'] ?? '');
        $claimsChromium = (bool) preg_match('/Chrome\/\d+/i', $ua);

        // 自称 Chrome 系却不带 sec-ch-ua：要么老版本（能解释），要么 UA 是抄的
        if ($claimsChromium && !isset($server['HTTP_SEC_CH_UA'])) {
            $out[] = ['hdr:chromium_without_client_hints', 6];
        }
        // 完全没有 Accept：真正的浏览器导航请求一定会带
        if (trim((string) ($server['HTTP_ACCEPT'] ?? '')) === '') {
            $out[] = ['hdr:no_accept', 8];
        }
        // 语言缺失：真人浏览器几乎不会
        if (trim((string) ($server['HTTP_ACCEPT_LANGUAGE'] ?? '')) === '') {
            $out[] = ['hdr:no_accept_language', 5];
        }
        // HTTP/1.0 或 HEAD：脚本/探测工具的常见特征（Bot 已计过的项不重复加）
        if ((string) ($server['SERVER_PROTOCOL'] ?? '') === 'HTTP/1.0') {
            $out[] = ['hdr:http_1_0', 5];
        }
        // 判定层已经明确是机器，就不要再用"缺头"叠分（机器本来就不装浏览器）
        if ($out !== [] && (string) ($bot['kind'] ?? '') !== 'human') {
            return array_slice($out, 0, 1);
        }
        return $out;
    }

    /**
     * 行为层：同一 IP 摘要最近 10 分钟的请求节奏。
     *
     * @return array<int,array{0:string,1:int}>
     */
    private static function behaviorSignals(string $ipHash): array
    {
        if ($ipHash === '') {
            return [];
        }
        $win = sprintf('-%d minutes', self::WINDOW_MIN);
        $rows = self::query(
            "SELECT COUNT(*) AS n,
                    COUNT(DISTINCT path) AS paths,
                    SUM(CASE WHEN status >= 400 THEN 1 ELSE 0 END) AS errs
               FROM response_events
              WHERE ip_hash = ? AND created_at >= datetime('now', ?)",
            [$ipHash, $win]
        );
        $r = $rows[0] ?? [];
        $n = (int) ($r['n'] ?? 0);
        $paths = (int) ($r['paths'] ?? 0);
        $errs = (int) ($r['errs'] ?? 0);

        $out = [];
        if ($n >= 100) {
            $out[] = ['beh:burst_100', 25];
        } elseif ($n >= 30) {
            $out[] = ['beh:burst_30', 15];
        }
        if ($paths >= 10 && $n >= 15) {
            $out[] = ['beh:sweep', 10];
        }
        if ($n >= 10 && $errs / max(1, $n) >= 0.5) {
            $out[] = ['beh:error_heavy', 10];
        }
        return $out;
    }

    /**
     * 弱指纹层：同一签名短时间内跨多个 IP 摘要 —— 换 IP 不换设备的典型特征。
     *
     * @return array<int,array{0:string,1:int}>
     */
    private static function fingerprintSignals(string $fp, string $ipHash): array
    {
        if ($fp === '') {
            return [];
        }
        $win = sprintf('-%d minutes', self::FP_WINDOW_MIN);
        $rows = self::query(
            "SELECT COUNT(DISTINCT ip_hash) AS ips
               FROM response_events
              WHERE fp_weak = ? AND created_at >= datetime('now', ?) AND ip_hash <> ''",
            [$fp, $win]
        );
        $ips = (int) ($rows[0]['ips'] ?? 0);
        if ($ips >= 3) {
            return [['fp:rotating_ips', 10]];
        }
        return [];
    }

    /**
     * 查询兜底：老库没 009 迁移、表不存在、字段缺失，都不能影响事件落库。
     */
    private static function query(string $sql, array $params): array
    {
        try {
            return Db::all($sql, $params);
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function safeIpHash(): string
    {
        try {
            return ResponsePool::ipHash();
        } catch (Throwable $e) {
            return '';
        }
    }
}
