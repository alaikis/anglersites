<?php
declare(strict_types=1);

/**
 * 后台访问控制：登录地区 / IP / 时段的准入守卫。
 *
 * 设计边界（与访客分身体系彻底分离）：
 *   - 只服务后台登录与后台访问，不参与前台内容分流；
 *   - 字段集独立：country / region / city / ip_cidr / asn / time_window；
 *   - 不使用 is_bot / bot_score / risk_score 等机器判定字段，识别不出审核员也不改变内容；
 *   - geo 查不到、私有 IP、回环 IP 一律按「不匹配」处理（最严格）。
 *
 * 三种模式：
 *   off     不校验（默认）
 *   record  只记录审计，不拦截（灰度观察用）
 *   enforce 真实拦截，拒绝对话返回 403 且不暴露规则原文
 *
 * 规则语义：
 *   - 存在 allow 规则 = 白名单，必须命中才有资格进入；
 *   - 只有 deny 规则 = 黑名单，命中即拒绝；
 *   - 完全没有规则 = 放行（不误伤存量用户）；
 *   - scope=user 的规则优先于 scope=site 的规则。
 */
/** 访问控制拒绝 / 规则校验失败；带 HTTP 状态码与错误码，便于在控制器层统一转成受限页或表单提示 */
final class AccessException extends RuntimeException
{
    public function __construct(string $message, public int $status = 403, public string $errorCode = 'AUTH_ACCESS_DENIED')
    {
        parent::__construct($message);
    }
}

final class Access
{
    public const MODES = ['off', 'record', 'enforce'];
    public const MODE_LABELS = [
        'off' => '关闭校验',
        'record' => '只记录不拦截（灰度）',
        'enforce' => '真实拦截',
    ];
    public const SCOPES = ['site', 'user'];
    public const EFFECTS = ['allow', 'deny'];
    public const FIELDS = ['country', 'region', 'city', 'ip_cidr', 'asn', 'time_window'];
    public const FIELD_LABELS = [
        'country' => '国家/地区',
        'region' => '省/州',
        'city' => '城市',
        'ip_cidr' => 'IP / 网段',
        'asn' => 'ASN',
        'time_window' => '允许时段',
    ];
    public const WEEKDAYS = ['一', '二', '三', '四', '五', '六', '日'];
    public const UNLOCK_TTL = 1800;
    /** 解锁码放行后，会话内的短期通行 cookie（避免刚登进来又被站点规则挡住） */
    public const PASS_COOKIE = 'ac_auth_pass';
    public const PASS_TTL = 7200;

    /** 签发短期通行 cookie：解锁码消费成功后调用 */
    public static function grantPass(string $userId, int $ttl = self::PASS_TTL): void
    {
        $exp = time() + $ttl;
        $sig = self::passSig($userId, (string) $exp);
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || Env::bool('COOKIE_SECURE', false);
        setcookie(self::PASS_COOKIE, $userId . '.' . $exp . '.' . $sig, [
            'expires' => $exp,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function revokePass(): void
    {
        if (isset($_COOKIE[self::PASS_COOKIE])) {
            setcookie(self::PASS_COOKIE, '', ['expires' => time() - 3600, 'path' => '/']);
        }
    }

    /** 当前请求是否处于解锁码放行窗口内（校验签名 + 归属用户 + 有效期） */
    public static function hasPass(string $userId): bool
    {
        $raw = (string) ($_COOKIE[self::PASS_COOKIE] ?? '');
        if ($raw === '') {
            return false;
        }
        $parts = explode('.', $raw);
        if (count($parts) !== 3) {
            return false;
        }
        [$uid, $exp, $sig] = $parts;
        if ($uid !== $userId || (int) $exp < time()) {
            return false;
        }
        return hash_equals(self::passSig($uid, $exp), $sig);
    }

    private static function passSig(string $userId, string $exp): string
    {
        $key = (string) (Env::get('APP_SECRET') ?: Env::get('APP_KEY') ?: 'anglersites');
        return hash_hmac('sha256', $userId . '|' . $exp, $key);
    }

    /* ---------------- 开关 ---------------- */

    public static function mode(string $siteId): string
    {
        $v = (string) (Settings::all($siteId)['auth_guard_mode'] ?? 'off');
        return in_array($v, self::MODES, true) ? $v : 'off';
    }

    public static function setMode(string $siteId, string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new AccessException('模式不合法', 422, 'AUTH_MODE_INVALID');
        }
        Settings::set($siteId, 'auth_guard_mode', $mode);
    }

    /** .env 急救开关：AUTH_GUARD_EMERGENCY=1 时全局跳过地区校验 */
    public static function emergency(): bool
    {
        return Env::bool('AUTH_GUARD_EMERGENCY', false);
    }

    /* ---------------- 规则读写 ---------------- */

    /** 站点内角色（owner / editor / viewer），取 site_members.role */
    public static function roleOf(string $siteId, string $userId): string
    {
        return (string) (Db::val('SELECT role FROM site_members WHERE site_id = ? AND user_id = ?', [$siteId, $userId]) ?? '');
    }

    /** 站点成员列表，供「按账号限制」下拉使用 */
    public static function membersOf(string $siteId): array
    {
        return Db::all(
            'SELECT u.id, u.email, u.name, m.role FROM site_members m JOIN users u ON u.id = m.user_id
             WHERE m.site_id = ? ORDER BY m.role ASC, u.email ASC',
            [$siteId]
        );
    }

    public static function rulesOf(string $siteId, ?string $userId = null, bool $onlyEnabled = false): array
    {
        $sql = 'SELECT * FROM auth_rules WHERE site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        if ($userId !== null) {
            $sql .= ' AND (scope = ? OR (scope = ? AND user_id = ?))';
            $args[] = 'site';
            $args[] = 'user';
            $args[] = $userId;
        }
        if ($onlyEnabled) {
            $sql .= ' AND enabled = 1';
        }
        $sql .= ' ORDER BY scope ASC, created_at ASC';
        $rows = Db::all($sql, $args);
        foreach ($rows as &$r) {
            $r['time_window'] = json_decode((string) ($r['time_window_json'] ?? 'null'), true) ?: null;
            $r['summary'] = self::summaryOf($r);
        }
        return $rows;
    }

    public static function get(string $siteId, string $id): ?array
    {
        $r = Db::one('SELECT * FROM auth_rules WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
        if ($r === null) {
            return null;
        }
        $r['time_window'] = json_decode((string) ($r['time_window_json'] ?? 'null'), true) ?: null;
        $r['summary'] = self::summaryOf($r);
        return $r;
    }

    public static function create(string $siteId, array $in): array
    {
        $row = self::normalize($in);
        $id = Str::shortuuid();
        $now = Str::now();
        Db::insert('auth_rules', [
            'id' => $id,
            'site_id' => $siteId,
            'scope' => $row['scope'],
            'user_id' => $row['user_id'],
            'effect' => $row['effect'],
            'country' => $row['country'],
            'region' => $row['region'],
            'city' => $row['city'],
            'ip_cidr' => $row['ip_cidr'],
            'asn' => $row['asn'],
            'time_window_json' => $row['time_window_json'],
            'enabled' => 1,
            'note' => $row['note'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Audit::log('auth.rule.create', $siteId, 'auth_rule', $id, [
            'effect' => $row['effect'],
            'scope' => $row['scope'],
            'fields' => array_keys(array_filter([
                'country' => $row['country'],
                'region' => $row['region'],
                'city' => $row['city'],
                'ip_cidr' => $row['ip_cidr'],
                'asn' => $row['asn'],
                'time_window' => $row['time_window_json'],
            ])),
        ]);
        return self::get($siteId, $id) ?? [];
    }

    public static function toggle(string $siteId, string $id): array
    {
        $row = self::get($siteId, $id);
        if ($row === null) {
            throw new AccessException('规则不存在', 404, 'AUTH_RULE_NOT_FOUND');
        }
        $next = (int) $row['enabled'] === 1 ? 0 : 1;
        Db::update('auth_rules', ['enabled' => $next, 'updated_at' => Str::now()], 'id = :id AND site_id = :sid', ['id' => $id, 'sid' => $siteId]);
        Audit::log('auth.rule.toggle', $siteId, 'auth_rule', $id, ['enabled' => $next]);
        return self::get($siteId, $id) ?? [];
    }

    public static function remove(string $siteId, string $id): void
    {
        $row = self::get($siteId, $id);
        if ($row === null) {
            throw new AccessException('规则不存在', 404, 'AUTH_RULE_NOT_FOUND');
        }
        Db::update('auth_rules', ['deleted_at' => Str::now(), 'updated_at' => Str::now()], 'id = :id AND site_id = :sid', ['id' => $id, 'sid' => $siteId]);
        Audit::log('auth.rule.delete', $siteId, 'auth_rule', $id, ['summary' => (string) $row['summary']], 'ok');
    }

    private static function normalize(array $in): array
    {
        $scope = (string) ($in['scope'] ?? 'site');
        if (!in_array($scope, self::SCOPES, true)) {
            throw new AccessException('规则作用域不合法', 422, 'AUTH_RULE_INVALID');
        }
        $effect = (string) ($in['effect'] ?? 'allow');
        if (!in_array($effect, self::EFFECTS, true)) {
            throw new AccessException('规则效果只支持 allow / deny', 422, 'AUTH_RULE_INVALID');
        }
        $userId = null;
        if ($scope === 'user') {
            $userId = trim((string) ($in['user_id'] ?? ''));
            if ($userId === '') {
                throw new AccessException('按账号限制时必须选择账号', 422, 'AUTH_RULE_INVALID');
            }
        }
        $country = self::normList((string) ($in['country'] ?? ''), true);
        $region = self::normList((string) ($in['region'] ?? ''), false);
        $city = self::normList((string) ($in['city'] ?? ''), false);
        $asn = self::normList((string) ($in['asn'] ?? ''), false);
        $ipCidr = self::normList((string) ($in['ip_cidr'] ?? ''), false);
        if ($country !== null) {
            foreach (explode(',', $country) as $cc) {
                if (!preg_match('/^[A-Z]{2}$/', $cc)) {
                    throw new AccessException('国家/地区请填两位代码，例如 CN、US、JP', 422, 'AUTH_RULE_INVALID');
                }
            }
        }
        if ($ipCidr !== null) {
            foreach (explode(',', $ipCidr) as $one) {
                if (!self::validCidr($one)) {
                    throw new AccessException('IP / 网段格式不对：' . $one, 422, 'AUTH_RULE_INVALID');
                }
            }
        }
        $window = null;
        $from = trim((string) ($in['time_from'] ?? ''));
        $to = trim((string) ($in['time_to'] ?? ''));
        $days = array_values(array_filter(array_map('intval', (array) ($in['days'] ?? []))));
        if ($from !== '' || $to !== '') {
            if (!preg_match('/^\d{2}:\d{2}$/', $from) || !preg_match('/^\d{2}:\d{2}$/', $to)) {
                throw new AccessException('时段请用 HH:MM 格式', 422, 'AUTH_RULE_INVALID');
            }
            if ($from >= $to) {
                throw new AccessException('允许时段的开始时间必须早于结束时间（跨天请拆两条规则）', 422, 'AUTH_RULE_INVALID');
            }
            $window = ['from' => $from, 'to' => $to, 'days' => $days ?: [1, 2, 3, 4, 5, 6, 7]];
        }
        if ($country === null && $region === null && $city === null && $ipCidr === null && $asn === null && $window === null) {
            throw new AccessException('规则至少要填一个条件，否则会命中所有人', 422, 'AUTH_RULE_EMPTY');
        }
        return [
            'scope' => $scope,
            'user_id' => $userId,
            'effect' => $effect,
            'country' => $country,
            'region' => $region,
            'city' => $city,
            'ip_cidr' => $ipCidr,
            'asn' => $asn,
            'time_window_json' => $window === null ? null : json_encode($window, JSON_UNESCAPED_UNICODE),
            'note' => trim((string) ($in['note'] ?? '')),
        ];
    }

    /** 逗号分隔多值规范化；返回 null 表示该字段不参与判定 */
    private static function normList(string $raw, bool $upper): ?string
    {
        $parts = array_values(array_filter(array_map(
            static fn(string $s): string => trim($s),
            preg_split('/[,，]+/u', $raw) ?: []
        ), static fn(string $s): bool => $s !== ''));
        if ($parts === []) {
            return null;
        }
        if ($upper) {
            $parts = array_map('strtoupper', $parts);
        }
        return implode(',', array_values(array_unique($parts)));
    }

    private static function validCidr(string $one): bool
    {
        $one = trim($one);
        if (!str_contains($one, '/')) {
            return @inet_pton($one) !== false;
        }
        [$net, $bits] = explode('/', $one, 2);
        if (@inet_pton($net) === false || !preg_match('/^\d{1,3}$/', $bits)) {
            return false;
        }
        $max = strlen((string) inet_pton($net)) * 8;
        return (int) $bits >= 0 && (int) $bits <= $max;
    }

    public static function summaryOf(array $rule): string
    {
        $parts = [];
        if (!empty($rule['country'])) {
            $parts[] = '国家=' . $rule['country'];
        }
        if (!empty($rule['region'])) {
            $parts[] = '地区=' . $rule['region'];
        }
        if (!empty($rule['city'])) {
            $parts[] = '城市=' . $rule['city'];
        }
        if (!empty($rule['ip_cidr'])) {
            $parts[] = 'IP=' . $rule['ip_cidr'];
        }
        if (!empty($rule['asn'])) {
            $parts[] = 'ASN=' . $rule['asn'];
        }
        $w = $rule['time_window'] ?? null;
        if (is_array($w) && !empty($w['from'])) {
            $days = (array) ($w['days'] ?? []);
            $label = count($days) === 7 ? '每天' : '周' . implode('', array_map(
                static fn(int $d): string => self::WEEKDAYS[($d - 1) % 7] ?? '',
                $days
            ));
            $parts[] = $label . ' ' . $w['from'] . '-' . $w['to'];
        }
        return $parts === [] ? '（无条件，命中所有人）' : implode(' · ', $parts);
    }

    /* ---------------- 判定 ---------------- */

    /**
     * @return array{decision:string,rule:?array,reason:string,hits:array}
     */
    public static function decide(array $ctx, string $ip, array $rules, string $timezone = ''): array
    {
        $usable = array_values(array_filter($rules, static fn(array $r): bool => (int) ($r['enabled'] ?? 1) === 1));
        if ($usable === []) {
            return ['decision' => 'allow', 'rule' => null, 'reason' => '没有启用的规则，直接放行', 'hits' => []];
        }
        // 账号级规则优先：有 user 规则时不看 site 规则
        $userRules = array_values(array_filter($usable, static fn(array $r): bool => (string) $r['scope'] === 'user'));
        $pool = $userRules !== [] ? $userRules : $usable;

        $hits = [];
        foreach ($pool as $r) {
            $res = self::matchRule($r, $ctx, $ip, $timezone);
            if ($res['hit']) {
                $hits[] = ['rule' => $r, 'detail' => $res['detail']];
            }
        }
        $hasAllow = false;
        $allowHit = null;
        $denyHit = null;
        foreach ($pool as $r) {
            if ((string) $r['effect'] === 'allow') {
                $hasAllow = true;
            }
        }
        foreach ($hits as $h) {
            $effect = (string) $h['rule']['effect'];
            if ($effect === 'deny' && $denyHit === null) {
                $denyHit = $h;
            }
            if ($effect === 'allow' && $allowHit === null) {
                $allowHit = $h;
            }
        }
        // 拒绝优先：白名单命中与黑名单命中同时存在时，按更严格的一侧处理
        if ($denyHit !== null) {
            return ['decision' => 'deny', 'rule' => $denyHit['rule'], 'reason' => '命中黑名单：' . (string) $denyHit['rule']['summary'], 'hits' => $hits];
        }
        if ($hasAllow) {
            if ($allowHit !== null) {
                return ['decision' => 'allow', 'rule' => $allowHit['rule'], 'reason' => '命中白名单：' . (string) $allowHit['rule']['summary'], 'hits' => $hits];
            }
            return ['decision' => 'deny', 'rule' => null, 'reason' => '不在白名单内', 'hits' => $hits];
        }
        return ['decision' => 'allow', 'rule' => null, 'reason' => '未命中任何拒绝规则', 'hits' => $hits];
    }

    /** 单条规则：所有非空字段都要匹配（AND），字段内逗号多值（OR） */
    public static function matchRule(array $rule, array $ctx, string $ip, string $timezone = ''): array
    {
        $detail = [];
        $ok = true;
        if (!empty($rule['country'])) {
            $got = strtoupper(trim((string) ($ctx['country'] ?? '')));
            $hit = $got !== '' && in_array($got, explode(',', (string) $rule['country']), true);
            $detail[] = ['field' => 'country', 'want' => $rule['country'], 'got' => $got, 'hit' => $hit];
            $ok = $ok && $hit;
        }
        if (!empty($rule['region'])) {
            $got = mb_strtolower(trim((string) ($ctx['region'] ?? '')));
            $want = array_map('mb_strtolower', explode(',', (string) $rule['region']));
            $hit = $got !== '' && in_array($got, $want, true);
            $detail[] = ['field' => 'region', 'want' => $rule['region'], 'got' => $got, 'hit' => $hit];
            $ok = $ok && $hit;
        }
        if (!empty($rule['city'])) {
            $got = mb_strtolower(trim((string) ($ctx['city'] ?? '')));
            $want = array_map('mb_strtolower', explode(',', (string) $rule['city']));
            $hit = $got !== '' && in_array($got, $want, true);
            $detail[] = ['field' => 'city', 'want' => $rule['city'], 'got' => $got, 'hit' => $hit];
            $ok = $ok && $hit;
        }
        if (!empty($rule['ip_cidr'])) {
            $hit = false;
            foreach (explode(',', (string) $rule['ip_cidr']) as $cidr) {
                if (self::ipInCidr($ip, $cidr)) {
                    $hit = true;
                    break;
                }
            }
            $detail[] = ['field' => 'ip_cidr', 'want' => $rule['ip_cidr'], 'got' => $ip, 'hit' => $hit];
            $ok = $ok && $hit;
        }
        if (!empty($rule['asn'])) {
            $got = trim((string) ($ctx['asn'] ?? ''));
            $hit = $got !== '' && in_array($got, explode(',', (string) $rule['asn']), true);
            $detail[] = ['field' => 'asn', 'want' => $rule['asn'], 'got' => $got, 'hit' => $hit];
            $ok = $ok && $hit;
        }
        if (is_array($rule['time_window'] ?? null) && !empty($rule['time_window']['from'])) {
            $res = self::inWindow($rule['time_window'], $timezone);
            $detail[] = ['field' => 'time_window', 'want' => self::summaryOf($rule), 'got' => $res['now'], 'hit' => $res['hit']];
            $ok = $ok && $res['hit'];
        }
        return ['hit' => $ok, 'detail' => $detail];
    }

    public static function ipInCidr(string $ip, string $cidr): bool
    {
        $cidr = trim($cidr);
        if ($cidr === '' || $ip === '') {
            return false;
        }
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$net, $bits] = explode('/', $cidr, 2);
        $binIp = @inet_pton($ip);
        $binNet = @inet_pton($net);
        if ($binIp === false || $binNet === false || strlen($binIp) !== strlen($binNet)) {
            return false;
        }
        $bits = (int) $bits;
        $max = strlen($binIp) * 8;
        if ($bits < 0 || $bits > $max) {
            return false;
        }
        $full = intdiv($bits, 8);
        $rest = $bits % 8;
        if ($full > 0 && substr($binIp, 0, $full) !== substr($binNet, 0, $full)) {
            return false;
        }
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($binIp[$full]) & $mask) === (ord($binNet[$full]) & $mask);
    }

    /** @return array{hit:bool,now:string} */
    public static function inWindow(array $w, string $timezone = ''): array
    {
        $tz = $timezone !== '' ? $timezone : 'Asia/Shanghai';
        try {
            $now = new DateTimeImmutable('now', new DateTimeZone($tz));
        } catch (Throwable) {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
        $dow = (int) $now->format('N');
        $hhmm = $now->format('H:i');
        $days = array_map('intval', (array) ($w['days'] ?? [1, 2, 3, 4, 5, 6, 7]));
        $hit = in_array($dow, $days, true)
            && $hhmm >= (string) ($w['from'] ?? '00:00')
            && $hhmm <= (string) ($w['to'] ?? '23:59');
        return ['hit' => $hit, 'now' => $now->format('Y-m-d H:i') . ' 周' . (self::WEEKDAYS[$dow - 1] ?? '')];
    }

    /* ---------------- 守卫入口 ---------------- */

    /** 后台访问守卫：进入 /admin/s/{site}/... 前校验。enforce 模式下拒绝即抛 403。 */
    public static function guardSite(string $siteId, array $user): array
    {
        $mode = self::mode($siteId);
        if ($mode === 'off' || self::emergency()) {
            return ['decision' => 'allow', 'mode' => $mode, 'reason' => $mode === 'off' ? '校验已关闭' : '急救开关生效', 'rule' => null, 'hits' => []];
        }
        if (self::roleOf($siteId, (string) $user['id']) === 'owner') {
            // 站点所有者永不被地区规则锁死，避免误配置把站点彻底锁门外
            return ['decision' => 'allow', 'mode' => $mode, 'reason' => '站点所有者不受限制', 'rule' => null, 'hits' => []];
        }
        if (self::hasPass((string) $user['id'])) {
            // 管理员用解锁码进来后的短期通行窗口
            return ['decision' => 'allow', 'mode' => $mode, 'reason' => '解锁码通行中', 'rule' => null, 'hits' => []];
        }
        $rules = self::rulesOf($siteId, (string) $user['id'], true);
        if ($rules === []) {
            return ['decision' => 'allow', 'mode' => $mode, 'reason' => '没有启用中的规则', 'rule' => null, 'hits' => []];
        }
        $ctx = Context::collect();
        $ip = Req::ip();
        $d = self::decide($ctx, $ip, $rules, (string) (Settings::all($siteId)['timezone'] ?? ''));
        $d['mode'] = $mode;
        if ($d['decision'] === 'deny') {
            Audit::log('auth.access.deny', $siteId, 'user', (string) $user['id'], [
                'mode' => $mode,
                'ip' => $ip,
                'country' => (string) ($ctx['country'] ?? ''),
                'region' => (string) ($ctx['region'] ?? ''),
                'reason' => $d['reason'],
            ], $mode === 'enforce' ? 'denied' : 'recorded');
            if ($mode === 'enforce') {
                throw new AccessException('当前地区不允许访问后台，请联系站点管理员解锁。', 403, 'AUTH_REGION_DENIED');
            }
        } else {
            Audit::log('auth.access.pass', $siteId, 'user', (string) $user['id'], [
                'ip' => $ip,
                'reason' => $d['reason'],
            ]);
        }
        return $d;
    }

    /**
     * 登录守卫：登录成功后按账号级（scope=user）规则判定。
     * 站点级规则在进入具体站点后台时再判定，因为登录时还不知道目标站点。
     */
    public static function guardLogin(array $user, string $unlockCode = ''): array
    {
        if (self::emergency()) {
            return ['decision' => 'allow', 'reason' => '急救开关生效'];
        }
        if ($unlockCode !== '' && self::consumeUnlock($unlockCode, (string) $user['id'])) {
            self::grantPass((string) $user['id']);
            Audit::log('auth.access.unlock', null, 'user', (string) $user['id'], ['ip' => Req::ip()]);
            return ['decision' => 'allow', 'reason' => '一次性解锁码放行'];
        }
        if (self::hasPass((string) $user['id'])) {
            return ['decision' => 'allow', 'reason' => '解锁码通行中'];
        }
        $sites = Membership::sitesOf((string) $user['id']);
        if ($sites === []) {
            return ['decision' => 'allow', 'reason' => '无站点，跳过'];
        }
        $ctx = Context::collect();
        $ip = Req::ip();
        $blocked = null;
        foreach ($sites as $s) {
            $siteId = (string) $s['id'];
            if (self::mode($siteId) !== 'enforce') {
                continue;
            }
            $rules = array_values(array_filter(
                self::rulesOf($siteId, (string) $user['id'], true),
                static fn(array $r): bool => (string) $r['scope'] === 'user'
            ));
            if ($rules === []) {
                continue;
            }
            $d = self::decide($ctx, $ip, $rules);
            if ($d['decision'] === 'deny') {
                $blocked = ['site' => $s, 'decision' => $d];
                break;
            }
        }
        if ($blocked !== null) {
            Audit::log('auth.access.deny', (string) $blocked['site']['id'], 'user', (string) $user['id'], [
                'stage' => 'login',
                'ip' => $ip,
                'country' => (string) ($ctx['country'] ?? ''),
                'reason' => (string) $blocked['decision']['reason'],
            ], 'denied');
            throw new AccessException('当前地区不允许登录后台，请联系管理员。', 403, 'AUTH_REGION_DENIED');
        }
        return ['decision' => 'allow', 'reason' => '通过'];
    }

    /* ---------------- 一次性解锁码 ---------------- */

    public static function issueUnlock(string $userId, int $ttl = self::UNLOCK_TTL): array
    {
        $code = strtoupper(bin2hex(random_bytes(6)));
        $hash = hash('sha256', $code);
        $now = Str::now();
        Db::insert('auth_unlocks', [
            'id' => Str::shortuuid(),
            'user_id' => $userId,
            'token_hash' => $hash,
            'expires_at' => date('Y-m-d H:i:s', time() + $ttl),
            'used_at' => null,
            'created_at' => $now,
        ]);
        Audit::log('auth.unlock.issue', null, 'user', $userId, ['ttl' => $ttl]);
        return ['code' => $code, 'expires_at' => date('Y-m-d H:i:s', time() + $ttl), 'ttl' => $ttl];
    }

    public static function consumeUnlock(string $code, string $userId): bool
    {
        $hash = hash('sha256', strtoupper(trim($code)));
        $row = Db::one('SELECT * FROM auth_unlocks WHERE token_hash = ? AND user_id = ? AND used_at IS NULL', [$hash, $userId]);
        if ($row === null) {
            return false;
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            return false;
        }
        Db::update('auth_unlocks', ['used_at' => Str::now()], 'id = :id', ['id' => (string) $row['id']]);
        return true;
    }

    /** 页面展示用：当前请求的位置快照与判定结果 */
    public static function snapshot(string $siteId, array $user): array
    {
        $ctx = Context::collect();
        $ip = Req::ip();
        $rules = self::rulesOf($siteId, (string) $user['id']);
        $enabled = array_values(array_filter($rules, static fn(array $r): bool => (int) $r['enabled'] === 1));
        $d = $enabled === [] ? ['decision' => 'allow', 'reason' => '没有启用中的规则', 'rule' => null] : self::decide($ctx, $ip, $enabled, (string) (Settings::all($siteId)['timezone'] ?? ''));
        return [
            'ip' => $ip,
            'country' => (string) ($ctx['country'] ?? ''),
            'region' => (string) ($ctx['region'] ?? ''),
            'city' => (string) ($ctx['city'] ?? ''),
            'asn' => (string) ($ctx['asn'] ?? ''),
            'decision' => $d,
            'mode' => self::mode($siteId),
            'emergency' => self::emergency(),
        ];
    }
}
