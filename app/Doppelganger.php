<?php
/**
 * 渔夫建站 · 分身稳定性（response stickiness）
 *
 * 命名口径：投放位(slot) → 响应组(group) → 响应(response)。
 *   本体 parent_id 为空；分身 parent_id 非空，默认沿用本体载荷、只覆盖差异字段。
 *
 * 这个类只解决一件事：**同一访客拿到的分身，不飘**。
 * 三层保障，从强到弱：
 *   1) 粘性绑定 response_sticky：dfid 命中且该分身仍健康 → 直接返回，连哈希都不算；
 *      好处是权重、组结构、甚至优先级调整后，老访客也不会突然换脸。
 *   2) 种子重算：绑定缺席时，按槽上 seed_json 指定维度算稳定哈希；
 *      cookie 维度六成以上的情况能用上，其次是 ip(取 /24、/64 前缀抗漂移) / ua / lang。
 *   3) 会话兜底：维度全缺时退回请求级摘要，记 seed_degraded，事后能看出来分流失真多少。
 *
 * 与 API 网关的对应关系：
 *   响应组 = upstream group，组条件 = 路由匹配，policy = 负载均衡策略，
 *   健康熔断 = 熔断剔除，兜底 = 默认后端。差异只有一条：
 *   网关可以每次随机挑一台，这里不行——同一个人每次刷新必须是同一个分身。
 *
 * 红线：种子只用于分流，不用于识别身份。这里不做深度指纹，也不提供
 * user_agent_raw / is_reviewer 这类可反查个体的字段。
 */
declare(strict_types=1);

final class Doppelganger
{
    /** 池内调度策略 */
    public const POLICIES = ['weighted', 'failover', 'least_fail', 'random'];

    /** 可用的分流种子维度 */
    public const SEEDS = ['cookie', 'ip', 'ua', 'lang', 'session'];

    /** 粘性标识 cookie 名与有效期（一年） */
    public const COOKIE = 'dfid';
    public const COOKIE_TTL = 31536000;

    /** 连续失败多少次挂起、挂起多久（秒） */
    public const DEGRADE_STREAK = 3;
    public const DEGRADE_SECONDS = 300;

    // ------------------------------------------------------------ 粘性标识

    /**
     * 取当前访客的粘性标识。
     * $issue=false 用于预览、测试、后台解释等不该给访客发 cookie 的场景。
     */
    public static function stickyId(bool $issue = true): string
    {
        $cur = trim((string) (Req::cookie(self::COOKIE) ?? ''));
        if (preg_match('/^[a-f0-9]{32}$/', $cur)) {
            return $cur;
        }
        if (!$issue) {
            return '';
        }
        $id = bin2hex(random_bytes(16));
        // CLI（跑测试、跑命令）不发 cookie，否则会污染输出、也拿不到回访语义
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie(self::COOKIE, $id, [
                'expires' => time() + self::COOKIE_TTL,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => self::isHttps(),
            ]);
        }
        return $id;
    }

    /** 对外可读的粘性标识（预览 Banner 用，不做签发） */
    public static function peek(): string
    {
        $cur = trim((string) (Req::cookie(self::COOKIE) ?? ''));
        return preg_match('/^[a-f0-9]{32}$/', $cur) ? $cur : '';
    }

    private static function isHttps(): bool
    {
        if ((string) ($_SERVER['HTTPS'] ?? '') === 'on') {
            return true;
        }
        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    // ------------------------------------------------------------ 分流种子

    /**
     * 按槽配置的维度组合算稳定种子。
     * 返回 ['seed' => 32 位十六进制, 'source' => 实际用上的维度, 'degraded' => 是否有维度缺席]
     */
    public static function seedOf(array $ctx, array $dims): array
    {
        $want = [];
        foreach ($dims as $d) {
            $d = strtolower(trim((string) $d));
            if (in_array($d, self::SEEDS, true) && !in_array($d, $want, true)) {
                $want[] = $d;
            }
        }
        if ($want === []) {
            $want = ['cookie'];
        }
        $parts = [];
        $used = [];
        foreach ($want as $d) {
            $v = self::dim($ctx, $d);
            if ($v === '') {
                continue;
            }
            $parts[] = $d . '=' . $v;
            $used[] = $d;
        }
        $degraded = $used !== $want;
        if ($parts === []) {
            $parts[] = 'session=' . Req::ipHash();
            $used = ['session'];
            $degraded = true;
        }
        return [
            'seed' => substr(hash('sha256', 'doppel|' . implode('&', $parts)), 0, 32),
            'source' => implode('+', $used),
            'degraded' => $degraded,
        ];
    }

    /** 单个维度的取值；务必只返回摘要，不返回明文 IP / UA */
    private static function dim(array $ctx, string $d): string
    {
        switch ($d) {
            case 'cookie':
                // ctx 里带 dfid 优先（测试与内部调用可注入），其次读真实 cookie，最后退回旧的分桶 cookie
                $id = trim((string) ($ctx['dfid'] ?? ''));
                if ($id === '') {
                    $id = self::peek();
                }
                if ($id !== '') {
                    return $id;
                }
                $bucket = trim((string) ($ctx['bucket'] ?? ''));
                return $bucket === '' ? '' : 'b:' . $bucket;

            case 'ip':
                // seed_ip 只给测试与后台诊断注入用，值本身不做任何留存
                $raw = trim((string) ($ctx['seed_ip'] ?? ''));
                if ($raw === '') {
                    $raw = Req::ip();
                }
                $shape = self::ipShape($raw);
                return $shape === '' ? '' : substr(hash('sha256', 'ip|' . $shape), 0, 16);

            case 'ua':
                $ua = trim((string) ($ctx['seed_ua'] ?? ''));
                if ($ua === '') {
                    $ua = (string) (Req::header('user-agent') ?? '');
                }
                return $ua === '' ? '' : substr(hash('sha256', 'ua|' . $ua), 0, 16);

            case 'lang':
                return strtolower(trim((string) ($ctx['language'] ?? '')));

            case 'session':
                return substr((string) Req::ipHash(), 0, 16);
        }
        return '';
    }

    /**
     * IP 归一化，抗漂移：
     *   IPv4 取 /24（同城同运营商通常同段），IPv6 取 /64 前缀（同一设备基本不变）。
     * 不做完整地址哈希——手机切基站、临时 IPv6 轮换都会让完整地址天天变。
     */
    public static function ipShape(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return '';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $p = explode('.', $ip);
            return $p[0] . '.' . $p[1] . '.' . $p[2];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($ip);
            return $packed === false ? '' : bin2hex(substr($packed, 0, 8));
        }
        return '';
    }

    // ------------------------------------------------------------ 粘性绑定

    public static function recall(string $slotId, string $key): ?string
    {
        if ($key === '') {
            return null;
        }
        $row = Db::one(
            'SELECT response_id FROM response_sticky WHERE slot_id = ? AND sticky_key = ?',
            [$slotId, $key]
        );
        return $row === null ? null : (string) $row['response_id'];
    }

    public static function bind(string $siteId, string $slotId, string $key, string $responseId): void
    {
        if ($key === '' || $responseId === '') {
            return;
        }
        $now = Str::now();
        $cur = Db::one(
            'SELECT id, response_id FROM response_sticky WHERE slot_id = ? AND sticky_key = ?',
            [$slotId, $key]
        );
        if ($cur !== null) {
            if ((string) $cur['response_id'] !== $responseId) {
                Db::q(
                    'UPDATE response_sticky SET response_id = ?, site_id = ?, updated_at = ? WHERE id = ?',
                    [$responseId, $siteId, $now, (string) $cur['id']]
                );
                return;
            }
            Db::q('UPDATE response_sticky SET updated_at = ? WHERE id = ?', [$now, (string) $cur['id']]);
            return;
        }
        Db::insert('response_sticky', [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'slot_id' => $slotId,
            'sticky_key' => $key,
            'response_id' => $responseId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** 分身被删除或停用时，把绑到它身上的记录一并清掉 */
    public static function unbind(string $responseId): void
    {
        Db::q('DELETE FROM response_sticky WHERE response_id = ?', [$responseId]);
    }

    /** 清理 N 天没动过的绑定，避免表无限增长；返回清理条数 */
    public static function prune(int $days = 90): int
    {
        $days = max(1, $days);
        $cut = date('Y-m-d H:i:s', time() - $days * 86400);
        $n = (int) Db::val('SELECT COUNT(*) FROM response_sticky WHERE updated_at < ?', [$cut]);
        if ($n > 0) {
            Db::q('DELETE FROM response_sticky WHERE updated_at < ?', [$cut]);
        }
        return $n;
    }

    // ------------------------------------------------------------ 健康熔断

    public static function healthy(array $row, ?string $now = null): bool
    {
        $until = trim((string) ($row['degraded_until'] ?? ''));
        if ($until === '') {
            return true;
        }
        // 统一按时间戳比，别拿字符串比——'2026-12-02 21:15:49' 和 '2026-12-02T21:12:52Z'
        // 直接比字符串会因为空格(32) 小于 'T'(84) 被判成"已过期"，熔断等于没开。
        $u = strtotime($until);
        $n = strtotime($now ?? Str::now());
        if ($u === false || $n === false) {
            return true;
        }
        return $u <= $n;
    }

    public static function markFail(string $id): void
    {
        if ($id === '') {
            return;
        }
        $now = Str::now();
        Db::q(
            'UPDATE responses SET fail_count = fail_count + 1, fail_streak = fail_streak + 1, updated_at = ? WHERE id = ?',
            [$now, $id]
        );
        $streak = (int) Db::val('SELECT fail_streak FROM responses WHERE id = ?', [$id]);
        if ($streak >= self::DEGRADE_STREAK) {
            // 与 Str::now() 同一套 ISO 口径，读写一致才好比
            $until = gmdate('Y-m-d\TH:i:s\Z', time() + self::DEGRADE_SECONDS);
            Db::q('UPDATE responses SET degraded_until = ? WHERE id = ?', [$until, $id]);
        }
    }

    public static function markOk(string $id): void
    {
        if ($id === '') {
            return;
        }
        $now = Str::now();
        Db::q(
            'UPDATE responses SET fail_count = 0, fail_streak = 0, degraded_until = NULL, last_ok_at = ?, updated_at = ? WHERE id = ?',
            [$now, $now, $id]
        );
    }

    // ------------------------------------------------------------ 池内调度

    /**
     * 从一组候选分身里挑一个。
     * 关键约束：整池都熔断时，宁可返回一个不健康的，也不能返回空——空白对投放等于烧钱。
     */
    public static function pick(array $rows, string $bucket, string $policy): ?array
    {
        if ($rows === []) {
            return null;
        }
        $policy = strtolower(trim($policy));
        if (!in_array($policy, self::POLICIES, true)) {
            $policy = 'weighted';
        }
        $now = Str::now();
        $live = [];
        foreach ($rows as $r) {
            if (self::healthy($r, $now)) {
                $live[] = $r;
            }
        }
        if ($live === []) {
            $live = $rows;
        }
        switch ($policy) {
            case 'failover':
                return $live[0];
            case 'least_fail':
                return self::pickLeastFail($live);
            case 'random':
                return $live[random_int(0, count($live) - 1)];
        }
        return self::pickWeighted($live, $bucket);
    }

    /** 主备：rows 已按 priority DESC, created_at ASC 排好，直接取第一个健康项 */
    private static function pickLeastFail(array $rows): array
    {
        $best = $rows[0];
        foreach ($rows as $r) {
            $a = (int) ($r['fail_streak'] ?? 0);
            $b = (int) ($best['fail_streak'] ?? 0);
            if ($a < $b) {
                $best = $r;
                continue;
            }
            if ($a === $b && (int) ($r['priority'] ?? 0) > (int) ($best['priority'] ?? 0)) {
                $best = $r;
            }
        }
        return $best;
    }

    /**
     * 按权重稳定分流：bucket 相同，结果恒定；bucket 不同，按 weight 比例分布。
     * 权重只决定"不同人之间的比例"，不决定"同一个人每次的结果"。
     */
    public static function pickWeighted(array $rows, string $bucket): ?array
    {
        $list = [];
        $total = 0;
        foreach ($rows as $r) {
            $w = max(1, (int) ($r['weight'] ?? 100));
            $list[] = [$r, $w];
            $total += $w;
        }
        if ($list === [] || $total <= 0) {
            return null;
        }
        if ($bucket === '') {
            return $list[0][0];
        }
        $seed = (int) (hexdec(substr(hash('sha256', 'pool|' . $bucket), 0, 8)) % $total);
        $acc = 0;
        foreach ($list as [$r, $w]) {
            $acc += $w;
            if ($seed < $acc) {
                return $r;
            }
        }
        return $list[0][0];
    }

    // ------------------------------------------------------------ 配置读写

    public static function policyOf(array $group): string
    {
        $p = strtolower(trim((string) ($group['policy'] ?? 'weighted')));
        return in_array($p, self::POLICIES, true) ? $p : 'weighted';
    }

    /** 槽级种子维度；脏数据一律退回 ['cookie']，别让配置错误变成随机飘 */
    public static function seedsOf(array $slot): array
    {
        $raw = (string) ($slot['seed_json'] ?? '');
        $dims = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($dims)) {
            return ['cookie'];
        }
        $out = [];
        foreach ($dims as $d) {
            $d = strtolower(trim((string) $d));
            if (in_array($d, self::SEEDS, true) && !in_array($d, $out, true)) {
                $out[] = $d;
            }
        }
        return $out === [] ? ['cookie'] : $out;
    }
}
