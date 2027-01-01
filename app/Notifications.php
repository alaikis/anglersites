<?php
declare(strict_types=1);

/**
 * 通知体系（框架通用能力）。
 *
 * 渠道（站点级，notification_channels）：
 *   - email    : 发到配置的收件邮箱，走系统级 SMTP（settings site_id='0' 的 smtp_*）
 *   - webhook  : POST JSON 到自定义 URL；可选 secret 做 HMAC-SHA256 签名（X-Notify-Signature）
 *   - telegram : 通过 Bot API sendMessage 发到 chat_id
 *
 * 事件（EVENTS）：contact.submitted（联系表单提交）/ notify.test（渠道测试）。
 * dispatch(siteId, event, payload) 同步投递，逐条写入 notification_deliveries（成功/失败+错误），
 * 失败可在后台/MCP 重试。出站 HTTP / SMTP 支持测试注入 transport，离线可测。
 */
final class Notifications
{
    public const KINDS = ['email', 'webhook', 'telegram', 'shop_email'];

    public const EVENTS = [
        'contact.submitted' => '联系表单提交',
        'notify.test' => '测试通知',
        'shop.order.created' => '商城新订单（待收款）',
        'shop.order.paid' => '商城订单已收款',
        'shop.order.shipped' => '商城订单已发货',
        'shop.order.refunded' => '商城订单已退款',
        'shop.cart.abandoned' => '商城弃单挽回',
        'shop.wishlist.price_drop' => '商城心愿单降价/补货',
    ];

    /** 面向买家的商城事务事件：收件人取自 payload.order.buyer_email */
    public const SHOP_EMAIL_EVENTS = [
        'shop.order.created',
        'shop.order.shipped',
        'shop.order.refunded',
        'shop.cart.abandoned',
        'shop.wishlist.price_drop',
    ];

    /** 测试注入：['http' => fn(url, body, headers, timeout): [code, resp], 'smtp' => fn(cfg, mail): [ok, err]] */
    private static ?array $transport = null;

    public static function setTransport(?array $transport): void
    {
        self::$transport = $transport;
    }

    /* ================= 系统级 SMTP 配置（settings site_id='0'） ================= */

    public static function smtpConfig(): array
    {
        $g = Settings::all('0');
        $enc = strtolower(trim((string) ($g['smtp_encryption'] ?? 'tls')));
        if (!in_array($enc, ['none', 'tls', 'ssl'], true)) {
            $enc = 'tls';
        }
        $port = (int) ($g['smtp_port'] ?? 0);
        if ($port < 1 || $port > 65535) {
            $port = $enc === 'ssl' ? 465 : 587;
        }
        return [
            'enabled' => (string) ($g['smtp_enabled'] ?? '0') === '1',
            'host' => trim((string) ($g['smtp_host'] ?? '')),
            'port' => $port,
            'encryption' => $enc,
            'username' => trim((string) ($g['smtp_username'] ?? '')),
            'password' => (string) ($g['smtp_password'] ?? ''),
            'from_email' => trim((string) ($g['smtp_from_email'] ?? '')),
            'from_name' => trim((string) ($g['smtp_from_name'] ?? '')),
            'timeout' => max(3, min(30, (int) ($g['smtp_timeout'] ?? 10))),
        ];
    }

    public static function smtpReady(?array $cfg = null): bool
    {
        $c = $cfg ?? self::smtpConfig();
        return !empty($c['enabled'])
            && trim((string) $c['host']) !== ''
            && filter_var((string) $c['from_email'], FILTER_VALIDATE_EMAIL) !== false;
    }

    /** 对外展示用（密码打码）；列表/后台/MCP 用 */
    public static function smtpMasked(): array
    {
        $c = self::smtpConfig();
        $c['password'] = $c['password'] !== '' ? '********' : '';
        return $c;
    }

    /** 保存系统级 SMTP 设置；密码留空/回显占位符 = 保持原值 */
    public static function setSmtp(array $in): array
    {
        $prev = self::smtpConfig();
        $host = trim((string) ($in['host'] ?? $prev['host']));
        if ($host !== '' && !preg_match('/^[A-Za-z0-9._\-]+$/', $host)) {
            throw new HttpError('SMTP 主机名无效', 422, 'SMTP_HOST_INVALID');
        }
        $enc = strtolower(trim((string) ($in['encryption'] ?? $prev['encryption'])));
        if (!in_array($enc, ['none', 'tls', 'ssl'], true)) {
            $enc = 'tls';
        }
        $port = (int) ($in['port'] ?? $prev['port']);
        if ($port < 1 || $port > 65535) {
            $port = $enc === 'ssl' ? 465 : 587;
        }
        $from = trim((string) ($in['from_email'] ?? $prev['from_email']));
        if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpError('发件邮箱格式无效', 422, 'SMTP_FROM_INVALID');
        }
        $enabled = array_key_exists('enabled', $in)
            ? in_array($in['enabled'], [true, 1, '1', 'true', 'on', 'yes'], true)
            : $prev['enabled'];
        if ($enabled && ($host === '' || $from === '')) {
            throw new HttpError('启用 SMTP 需要填写主机与发件邮箱', 422, 'SMTP_INCOMPLETE');
        }
        $password = array_key_exists('password', $in) ? (string) $in['password'] : '';
        if ($password === '' || $password === '********') {
            $password = $prev['password'];
        }
        $vals = [
            'smtp_enabled' => $enabled ? '1' : '0',
            'smtp_host' => $host,
            'smtp_port' => $port,
            'smtp_encryption' => $enc,
            'smtp_username' => mb_substr(trim((string) ($in['username'] ?? $prev['username'])), 0, 120),
            'smtp_password' => mb_substr($password, 0, 300),
            'smtp_from_email' => $from,
            'smtp_from_name' => mb_substr(trim((string) ($in['from_name'] ?? $prev['from_name'])), 0, 80),
            'smtp_timeout' => max(3, min(30, (int) ($in['timeout'] ?? $prev['timeout']))),
        ];
        foreach ($vals as $k => $v) {
            Settings::set('0', $k, $v);
        }
        return self::smtpConfig();
    }

    /* ================= 渠道元数据 / 校验 ================= */

    /** @return array<string,array{label:string,fields:array<string,string>,secrets:array<int,string>}> */
    public static function kindMeta(): array
    {
        return [
            'email' => [
                'label' => '邮件（SMTP）',
                'fields' => ['to' => '收件邮箱（多个用逗号分隔）', 'subject_prefix' => '主题前缀（可选）'],
                'secrets' => [],
            ],
            'webhook' => [
                'label' => 'Webhook',
                'fields' => ['url' => '接收 URL（http/https）', 'secret' => '签名密钥（可选，HMAC-SHA256）'],
                'secrets' => ['secret'],
            ],
            'telegram' => [
                'label' => 'Telegram',
                'fields' => ['bot_token' => 'Bot Token', 'chat_id' => 'Chat ID（数字或 @channel）'],
                'secrets' => ['bot_token'],
            ],
            'shop_email' => [
                'label' => '商城买家邮件（订单/发货/退款）',
                'fields' => ['subject_prefix' => '主题前缀（可选）'],
                'secrets' => [],
            ],
        ];
    }

    public static function eventLabel(string $event): string
    {
        return self::EVENTS[$event] ?? $event;
    }

    /** @return array<int,string> */
    public static function parseEmails(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($raw)) ?: [] as $e) {
            $e = trim((string) $e);
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) !== false) {
                $out[strtolower($e)] = $e;
            }
        }
        return array_values($out);
    }

    private static function sanitizeConfig(string $kind, array $cfg, array $prev = []): array
    {
        $out = [];
        switch ($kind) {
            case 'email':
                $to = self::parseEmails((string) ($cfg['to'] ?? ''));
                if ($to === []) {
                    throw new HttpError('邮件渠道需要至少一个有效的收件邮箱', 422, 'NOTIFY_CONFIG_INVALID');
                }
                $out['to'] = implode(', ', $to);
                $out['subject_prefix'] = mb_substr(trim((string) ($cfg['subject_prefix'] ?? '')), 0, 80);
                break;
            case 'webhook':
                $url = trim((string) ($cfg['url'] ?? ''));
                if ($url === '' || !preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                    throw new HttpError('Webhook URL 必须是 http/https 地址', 422, 'NOTIFY_CONFIG_INVALID');
                }
                $out['url'] = mb_substr($url, 0, 500);
                $secret = trim((string) ($cfg['secret'] ?? ''));
                if ($secret === '' || $secret === '********') {
                    $secret = (string) ($prev['secret'] ?? '');
                }
                $out['secret'] = mb_substr($secret, 0, 200);
                break;
            case 'telegram':
                $token = trim((string) ($cfg['bot_token'] ?? ''));
                if ($token === '' || $token === '********') {
                    $token = (string) ($prev['bot_token'] ?? '');
                }
                if (!preg_match('/^\d{5,}:[A-Za-z0-9_-]{20,}$/', $token)) {
                    throw new HttpError('Telegram Bot Token 格式无效', 422, 'NOTIFY_CONFIG_INVALID');
                }
                $chat = trim((string) ($cfg['chat_id'] ?? ''));
                if (!preg_match('/^(-?\d{3,}|@[A-Za-z0-9_]{4,})$/', $chat)) {
                    throw new HttpError('Telegram Chat ID 格式无效', 422, 'NOTIFY_CONFIG_INVALID');
                }
                $out['bot_token'] = $token;
                $out['chat_id'] = $chat;
                break;
            case 'shop_email':
                // 买家邮件：收件人取自事件 payload.order.buyer_email，无需静态收件箱
                $out['subject_prefix'] = mb_substr(trim((string) ($cfg['subject_prefix'] ?? '')), 0, 80);
                break;
            default:
                throw new HttpError('渠道类型必须是 email / webhook / telegram', 422, 'NOTIFY_KIND_INVALID');
        }
        return $out;
    }

    /** @return array<int,string> */
    private static function sanitizeEvents(mixed $events): array
    {
        if (is_string($events)) {
            $events = array_filter(array_map('trim', explode(',', $events)));
        }
        if (!is_array($events)) {
            $events = [];
        }
        $out = [];
        foreach ($events as $ev) {
            $ev = trim((string) $ev);
            if ($ev === '') {
                continue;
            }
            if ($ev === '*' || isset(self::EVENTS[$ev])) {
                $out[] = $ev;
            }
        }
        $out = array_values(array_unique($out));
        return $out === [] ? ['contact.submitted'] : $out;
    }

    private static function maskConfig(string $kind, array $cfg): array
    {
        foreach ((self::kindMeta()[$kind]['secrets'] ?? []) as $k) {
            if (isset($cfg[$k]) && (string) $cfg[$k] !== '') {
                $cfg[$k] = '********';
            }
        }
        return $cfg;
    }

    private static function normalizeRow(array $row, bool $mask = true): array
    {
        $kind = (string) ($row['kind'] ?? '');
        $cfg = json_decode((string) ($row['config_json'] ?? '{}'), true);
        $cfg = is_array($cfg) ? $cfg : [];
        $events = json_decode((string) ($row['events_json'] ?? '[]'), true);
        $events = is_array($events) ? $events : ['contact.submitted'];
        return [
            'id' => (string) ($row['id'] ?? ''),
            'site_id' => (string) ($row['site_id'] ?? ''),
            'kind' => $kind,
            'name' => (string) ($row['name'] ?? ''),
            'config' => $mask ? self::maskConfig($kind, $cfg) : $cfg,
            'events' => array_values(array_map('strval', $events)),
            'enabled' => (int) ($row['enabled'] ?? 0) === 1,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /* ================= 渠道 CRUD ================= */

    /** @return array<int,array> */
    public static function listChannels(string $siteId, bool $mask = true): array
    {
        $rows = Db::all(
            'SELECT * FROM notification_channels WHERE site_id = ? AND deleted_at IS NULL ORDER BY created_at DESC',
            [$siteId]
        );
        return array_map(static fn(array $r): array => self::normalizeRow($r, $mask), $rows);
    }

    public static function channel(string $siteId, string $id): ?array
    {
        $row = Db::one(
            'SELECT * FROM notification_channels WHERE id = ? AND site_id = ? AND deleted_at IS NULL',
            [$id, $siteId]
        );
        return $row === null ? null : self::normalizeRow($row, false);
    }

    public static function createChannel(string $siteId, array $data): array
    {
        $kind = strtolower(trim((string) ($data['kind'] ?? '')));
        if (!in_array($kind, self::KINDS, true)) {
            throw new HttpError('渠道类型必须是 email / webhook / telegram', 422, 'NOTIFY_KIND_INVALID');
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $name = self::kindMeta()[$kind]['label'];
        }
        $name = mb_substr($name, 0, 60);
        $cfgIn = is_array($data['config'] ?? null) ? $data['config'] : (is_array($data['config_json'] ?? null) ? $data['config_json'] : []);
        $cfg = self::sanitizeConfig($kind, $cfgIn, []);
        $events = self::sanitizeEvents($data['events'] ?? null);
        $enabled = array_key_exists('enabled', $data)
            ? in_array($data['enabled'], [true, 1, '1', 'true', 'on', 'yes'], true)
            : true;
        $id = 'nc_' . bin2hex(random_bytes(6));
        $now = Str::now();
        Db::insert('notification_channels', [
            'id' => $id,
            'site_id' => $siteId,
            'kind' => $kind,
            'name' => $name,
            'config_json' => json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'events_json' => json_encode($events, JSON_UNESCAPED_UNICODE),
            'enabled' => $enabled ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ch = self::channel($siteId, $id) ?? [];
        if ($ch !== []) {
            $ch['config'] = self::maskConfig($kind, is_array($ch['config'] ?? null) ? $ch['config'] : []);
        }
        return $ch;
    }

    public static function updateChannel(string $siteId, string $id, array $data, bool $returnMasked = true): array
    {
        $raw = Db::one('SELECT * FROM notification_channels WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
        if ($raw === null) {
            throw new HttpError('通知渠道不存在', 404, 'NOTIFY_CHANNEL_NOT_FOUND');
        }
        $kind = (string) $raw['kind'];
        $prevCfg = json_decode((string) $raw['config_json'], true);
        $prevCfg = is_array($prevCfg) ? $prevCfg : [];
        $cfgIn = is_array($data['config'] ?? null) ? $data['config'] : (is_array($data['config_json'] ?? null) ? $data['config_json'] : []);
        $merged = array_merge($prevCfg, $cfgIn);
        $cfg = self::sanitizeConfig($kind, $merged, $prevCfg);

        $name = array_key_exists('name', $data) && trim((string) $data['name']) !== ''
            ? mb_substr(trim((string) $data['name']), 0, 60)
            : (string) $raw['name'];
        $events = array_key_exists('events', $data)
            ? self::sanitizeEvents($data['events'])
            : (json_decode((string) $raw['events_json'], true) ?: ['contact.submitted']);
        $enabled = array_key_exists('enabled', $data)
            ? (in_array($data['enabled'], [true, 1, '1', 'true', 'on', 'yes'], true) ? 1 : 0)
            : (int) $raw['enabled'];

        Db::q(
            'UPDATE notification_channels SET name = ?, config_json = ?, events_json = ?, enabled = ?, updated_at = ? WHERE id = ? AND site_id = ?',
            [
                $name,
                json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode(array_values(array_map('strval', $events)), JSON_UNESCAPED_UNICODE),
                $enabled,
                Str::now(),
                $id,
                $siteId,
            ]
        );
        $ch = self::channel($siteId, $id) ?? [];
        if ($returnMasked) {
            $ch['config'] = self::maskConfig($kind, is_array($ch['config'] ?? null) ? $ch['config'] : []);
        }
        return $ch;
    }

    public static function deleteChannel(string $siteId, string $id): void
    {
        $now = Str::now();
        Db::q(
            'UPDATE notification_channels SET deleted_at = ?, updated_at = ? WHERE id = ? AND site_id = ? AND deleted_at IS NULL',
            [$now, $now, $id, $siteId]
        );
    }

    /* ================= 投递 ================= */

    /** @return array<int,array> */
    public static function channelsForEvent(string $siteId, string $event, ?string $onlyChannelId = null): array
    {
        $all = self::listChannels($siteId, false);
        $out = [];
        foreach ($all as $ch) {
            if ($onlyChannelId !== null && $ch['id'] !== $onlyChannelId) {
                continue;
            }
            if (!$ch['enabled'] && $onlyChannelId === null) {
                continue;
            }
            $events = $ch['events'];
            if (in_array('*', $events, true) || in_array($event, $events, true)) {
                $out[] = $ch;
            }
        }
        return $out;
    }

    /**
     * 触发事件：对订阅该事件的启用的渠道逐个投递并记日志。
     * $gates 形如 ['shop_email' => true|false]：为 false 时跳过该 kind 渠道（门控买家邮件开关）。
     * @return array<int,array{id:string,channel_id:string,channel:string,kind:string,status:string,error:string}>
     */
    public static function dispatch(string $siteId, string $event, array $payload, array $opts = [], array $gates = []): array
    {
        $only = isset($opts['channel_id']) ? (string) $opts['channel_id'] : null;
        $channels = self::channelsForEvent($siteId, $event, $only);
        $results = [];
        foreach ($channels as $ch) {
            $kind = (string) ($ch['kind'] ?? '');
            if (isset($gates[$kind]) && !$gates[$kind]) {
                continue;
            }
            $results[] = self::deliver($siteId, $ch, $event, $payload);
        }
        return $results;
    }

    private static function deliver(string $siteId, array $ch, string $event, array $payload): array
    {
        $id = 'nd_' . bin2hex(random_bytes(6));
        Db::insert('notification_deliveries', [
            'id' => $id,
            'site_id' => $siteId,
            'channel_id' => (string) ($ch['id'] ?? ''),
            'event' => $event,
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => '',
            'created_at' => Str::now(),
            'sent_at' => null,
        ]);
        return self::attemptDelivery($siteId, $id, $ch, $event, $payload);
    }

    private static function attemptDelivery(string $siteId, string $deliveryId, array $ch, string $event, array $payload): array
    {
        $r = self::sendOnce($siteId, $ch, $event, $payload);
        $ok = !empty($r['ok']);
        $err = (string) ($r['error'] ?? '');
        Db::q(
            'UPDATE notification_deliveries SET status = ?, attempts = attempts + 1, last_error = ?, sent_at = ? WHERE id = ?',
            [$ok ? 'sent' : 'failed', $ok ? '' : mb_substr($err, 0, 500), $ok ? Str::now() : null, $deliveryId]
        );
        return [
            'id' => $deliveryId,
            'channel_id' => (string) ($ch['id'] ?? ''),
            'channel' => (string) ($ch['name'] ?? ''),
            'kind' => (string) ($ch['kind'] ?? ''),
            'status' => $ok ? 'sent' : 'failed',
            'error' => $ok ? '' : $err,
        ];
    }

    /** 渠道测试：向指定渠道发送 notify.test（可覆盖部分配置，如临时收件邮箱/chat_id） */
    public static function testChannel(string $siteId, string $id, array $configOverrides = []): array
    {
        $ch = self::channel($siteId, $id);
        if ($ch === null) {
            throw new HttpError('通知渠道不存在', 404, 'NOTIFY_CHANNEL_NOT_FOUND');
        }
        if ($configOverrides !== []) {
            $ch['config'] = array_merge((array) $ch['config'], $configOverrides);
        }
        $res = self::deliver($siteId, $ch, 'notify.test', ['message' => 'This is a test notification from the notification center.']);
        return ['ok' => $res['status'] === 'sent', 'delivery' => $res];
    }

    public static function deliveries(string $siteId, int $limit = 50, ?string $status = null): array
    {
        $limit = max(1, min(200, $limit));
        $sql = 'SELECT d.*, c.name AS channel_name, c.kind AS channel_kind
                  FROM notification_deliveries d
                  LEFT JOIN notification_channels c ON c.id = d.channel_id
                 WHERE d.site_id = ?';
        $params = [$siteId];
        if ($status !== null && $status !== '') {
            $sql .= ' AND d.status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY d.created_at DESC LIMIT ' . $limit;
        return Db::all($sql, $params);
    }

    /** 重发一条失败投递 */
    public static function retryDelivery(string $siteId, string $deliveryId): array
    {
        $row = Db::one('SELECT * FROM notification_deliveries WHERE id = ? AND site_id = ?', [$deliveryId, $siteId]);
        if ($row === null) {
            throw new HttpError('投递记录不存在', 404, 'NOTIFY_DELIVERY_NOT_FOUND');
        }
        $ch = self::channel($siteId, (string) $row['channel_id']);
        if ($ch === null) {
            Db::q('UPDATE notification_deliveries SET status = ?, last_error = ? WHERE id = ?', ['failed', '渠道已删除', $deliveryId]);
            return ['id' => $deliveryId, 'channel_id' => (string) $row['channel_id'], 'channel' => '', 'kind' => '', 'status' => 'failed', 'error' => '渠道已删除'];
        }
        $payload = json_decode((string) $row['payload_json'], true);
        return self::attemptDelivery($siteId, $deliveryId, $ch, (string) $row['event'], is_array($payload) ? $payload : []);
    }

    private static function buildMessage(string $siteId, string $event, array $payload): array
    {
        $siteName = (string) (Db::val('SELECT name FROM sites WHERE id = ?', [$siteId]) ?: 'Website');
        if ($event === 'contact.submitted') {
            $c = is_array($payload['contact'] ?? null) ? $payload['contact'] : $payload;
            $name = trim((string) ($c['name'] ?? ''));
            $email = trim((string) ($c['email'] ?? ''));
            $subject = trim((string) ($c['subject'] ?? ''));
            $message = trim((string) ($c['message'] ?? ''));
            $page = trim((string) ($c['page'] ?? ''));
            $subjectLine = $subject !== '' ? $subject : ($name !== '' ? 'Message from ' . $name : 'New message');
            $text = "New contact message — {$siteName}\n"
                . "From: {$name} <{$email}>\n"
                . 'Subject: ' . ($subject !== '' ? $subject : '(none)') . "\n"
                . ($page !== '' ? "Page: {$page}\n" : '')
                . "\n{$message}\n";
            return ['subject' => 'Contact form: ' . $subjectLine, 'text' => $text, 'site_name' => $siteName];
        }
        if ($event === 'notify.test') {
            $note = trim((string) ($payload['message'] ?? ''));
            $text = "Test notification from {$siteName} — your notification channel is working." . ($note !== '' ? "\n\n{$note}" : '');
            return ['subject' => 'Test notification', 'text' => $text, 'site_name' => $siteName];
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return [
            'subject' => 'Notification: ' . $event,
            'text' => "[{$siteName}] {$event}\n" . (string) $json,
            'site_name' => $siteName,
        ];
    }

    /** 面向买家的商城事务邮件正文（订单号/商品/金额/物流或退款/收件）。 */
    private static function buildShopEmailMessage(string $siteId, string $event, array $payload): array
    {
        $siteName = (string) (Db::val('SELECT name FROM sites WHERE id = ?', [$siteId]) ?: 'Website');
        $o = is_array($payload['order'] ?? null) ? $payload['order'] : $payload;
        $orderNo = trim((string) ($o['order_no'] ?? ''));
        $total = (int) ($o['total_cents'] ?? 0);
        $currency = trim((string) ($o['currency'] ?? ''));
        $money = $total > 0 ? (number_format($total / 100, 2) . ($currency !== '' ? ' ' . $currency : '')) : '';
        $lines = [];
        if ($event === 'shop.order.created') {
            $label = '订单确认';
            $subject = "{$siteName} 订单 {$orderNo} 已收到";
            $lines[] = "{$siteName} 已收到您的订单 {$orderNo}，感谢下单。";
            if ($money !== '') {
                $lines[] = '订单金额：' . $money;
            }
            $lines[] = '我们会尽快安排发货，发货后将通过邮件通知物流信息。';
        } elseif ($event === 'shop.order.shipped') {
            $label = '发货通知';
            $tracking = trim((string) ($o['tracking'] ?? ''));
            $subject = "{$siteName} 订单 {$orderNo} 已发货";
            $lines[] = "您的订单 {$orderNo} 已发货。";
            if ($tracking !== '') {
                $lines[] = '物流单号：' . $tracking;
            }
            if ($money !== '') {
                $lines[] = '订单金额：' . $money;
            }
        } elseif ($event === 'shop.order.refunded') {
            $label = '退款通知';
            $refund = (int) ($o['refund_cents'] ?? 0);
            $reason = trim((string) ($o['reason'] ?? ''));
            $subject = "{$siteName} 订单 {$orderNo} 退款";
            $lines[] = "您的订单 {$orderNo} 已退款。";
            if ($refund > 0) {
                $lines[] = '退款金额：' . number_format($refund / 100, 2) . ($currency !== '' ? ' ' . $currency : '');
            }
            if ($reason !== '') {
                $lines[] = '原因：' . $reason;
            }
        } elseif ($event === 'shop.cart.abandoned') {
            $label = '弃单提醒';
            $cnt = (int) ($o['count'] ?? 0);
            $subject = "{$siteName}：您有商品还在购物车里";
            $lines[] = "您的购物车里还有 " . ($cnt > 0 ? $cnt . ' 件商品' : '商品') . '未完成结算。';
            if ($money !== '') {
                $lines[] = '合计：' . $money;
            }
            $lines[] = '库存有限，尽快结算以免错过。';
        } elseif ($event === 'shop.wishlist.price_drop') {
            $label = '心愿单降价提醒';
            $pname = trim((string) ($o['product_name'] ?? ''));
            $slug = trim((string) ($o['product_slug'] ?? ''));
            $subject = "{$siteName}：您心愿单里的「{$pname}」降价了";
            $lines[] = "您收藏的商品「{$pname}」当前价格" . ($money !== '' ? ' ' . $money : '') . '，已更新。';
            if ($slug !== '') {
                $lines[] = '查看商品：/shop/' . $slug;
            }
        } else {
            $label = '订单通知';
            $subject = "{$siteName} 订单 {$orderNo}";
            $lines[] = "{$siteName} 订单 {$orderNo}：{$event}";
        }
        $text = "{$siteName} {$label}\n\n" . implode("\n", $lines) . "\n\n如有疑问，请回复本邮件或联系 {$siteName} 客服。\n";
        return ['subject' => $subject, 'text' => $text, 'site_name' => $siteName];
    }

    /** @return array{ok:bool,error:string} */
    private static function sendOnce(string $siteId, array $ch, string $event, array $payload): array
    {
        $kind = (string) ($ch['kind'] ?? '');
        $cfg = is_array($ch['config'] ?? null) ? $ch['config'] : [];
        $msg = self::buildMessage($siteId, $event, $payload);
        try {
            switch ($kind) {
                case 'email':
                    $smtp = self::smtpConfig();
                    if (!self::smtpReady($smtp)) {
                        return ['ok' => false, 'error' => 'SMTP 未配置或未启用（设置 → 通知）'];
                    }
                    $to = self::parseEmails((string) ($cfg['to'] ?? ''));
                    if ($to === []) {
                        return ['ok' => false, 'error' => '收件邮箱为空'];
                    }
                    $prefix = trim((string) ($cfg['subject_prefix'] ?? ''));
                    $subject = ($prefix !== '' ? $prefix . ' ' : '') . $msg['subject'];
                    return self::mailSend($smtp, $to, $subject, $msg['text']);
                case 'webhook':
                    $url = trim((string) ($cfg['url'] ?? ''));
                    if ($url === '') {
                        return ['ok' => false, 'error' => 'Webhook URL 为空'];
                    }
                    $body = (string) json_encode([
                        'event' => $event,
                        'site_id' => $siteId,
                        'site_name' => $msg['site_name'],
                        'sent_at' => gmdate('c'),
                        'data' => $payload,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $headers = [
                        'Content-Type: application/json',
                        'User-Agent: AnglerSites-Notify/1.0',
                        'X-Notify-Event: ' . $event,
                    ];
                    $secret = (string) ($cfg['secret'] ?? '');
                    if ($secret !== '') {
                        $headers[] = 'X-Notify-Signature: sha256=' . hash_hmac('sha256', $body, $secret);
                    }
                    [$code, $resp] = self::httpPost($url, $body, $headers);
                    if ($code >= 200 && $code < 300) {
                        return ['ok' => true, 'error' => ''];
                    }
                    return ['ok' => false, 'error' => 'HTTP ' . $code . ($resp !== '' ? ' ' . mb_substr(trim($resp), 0, 160) : '')];
                case 'telegram':
                    $token = (string) ($cfg['bot_token'] ?? '');
                    $chat = (string) ($cfg['chat_id'] ?? '');
                    if ($token === '' || $chat === '') {
                        return ['ok' => false, 'error' => 'Telegram 配置缺失'];
                    }
                    $url = 'https://api.telegram.org/bot' . $token . '/sendMessage';
                    $body = http_build_query([
                        'chat_id' => $chat,
                        'text' => mb_substr($msg['text'], 0, 4000),
                        'disable_web_page_preview' => 'true',
                    ]);
                    [$code, $resp] = self::httpPost($url, $body, [
                        'Content-Type: application/x-www-form-urlencoded',
                        'User-Agent: AnglerSites-Notify/1.0',
                    ]);
                    $j = json_decode($resp, true);
                    if ($code >= 200 && $code < 300 && is_array($j) && !empty($j['ok'])) {
                        return ['ok' => true, 'error' => ''];
                    }
                    $desc = is_array($j) ? (string) ($j['description'] ?? '') : '';
                    return ['ok' => false, 'error' => 'Telegram 发送失败：' . ($desc !== '' ? $desc : 'HTTP ' . $code)];
                case 'shop_email':
                    $smtp = self::smtpConfig();
                    if (!self::smtpReady($smtp)) {
                        return ['ok' => false, 'error' => 'SMTP 未配置或未启用（设置 → 通知）'];
                    }
                    $order = is_array($payload['order'] ?? null) ? $payload['order'] : $payload;
                    $to = self::parseEmails((string) ($order['buyer_email'] ?? ''));
                    if ($to === []) {
                        return ['ok' => false, 'error' => '收件邮箱为空（订单无买家邮箱）'];
                    }
                    $smsg = self::buildShopEmailMessage($siteId, $event, $payload);
                    $prefix = trim((string) ($cfg['subject_prefix'] ?? ''));
                    $subject = ($prefix !== '' ? $prefix . ' ' : '') . $smsg['subject'];
                    return self::mailSend($smtp, $to, $subject, $smsg['text']);
                default:
                    return ['ok' => false, 'error' => '未知渠道类型：' . $kind];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /* ================= 出站 HTTP / SMTP ================= */

    /** @return array{0:int,1:string} */
    private static function httpPost(string $url, string $body, array $headers, int $timeout = 8): array
    {
        if (isset(self::$transport['http']) && is_callable(self::$transport['http'])) {
            $r = (self::$transport['http'])($url, $body, $headers, $timeout);
            if (is_array($r) && count($r) >= 2) {
                return [(int) $r[0], (string) $r[1]];
            }
            return [0, ''];
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return [$code, $resp === false ? $err : (string) $resp];
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => $timeout,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $code = (int) $m[1];
            }
        }
        return [$code, (string) $resp];
    }

    /** @return array{ok:bool,error:string} */
    private static function mailSend(array $smtp, array $to, string $subject, string $text): array
    {
        $mail = [
            'to' => $to,
            'subject' => $subject,
            'text' => $text,
            'from_email' => (string) $smtp['from_email'],
            'from_name' => (string) $smtp['from_name'],
        ];
        if (isset(self::$transport['smtp']) && is_callable(self::$transport['smtp'])) {
            $r = (self::$transport['smtp'])($smtp, $mail);
            if (is_array($r)) {
                $ok = array_key_exists('ok', $r) ? (bool) $r['ok'] : (bool) ($r[0] ?? false);
                $err = (string) ($r['error'] ?? $r[1] ?? '');
                return ['ok' => $ok, 'error' => $ok ? '' : ($err !== '' ? $err : 'smtp transport failed')];
            }
            return ['ok' => (bool) $r, 'error' => $r ? '' : 'smtp transport failed'];
        }
        return self::smtpTransaction($smtp, $mail);
    }

    /** @return array{ok:bool,error:string} */
    private static function smtpTransaction(array $smtp, array $mail): array
    {
        $host = (string) $smtp['host'];
        $port = (int) $smtp['port'];
        $enc = (string) $smtp['encryption'];
        $timeout = max(3, (int) $smtp['timeout']);
        $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return ['ok' => false, 'error' => 'SMTP 连接失败：' . ($errstr !== '' ? $errstr : 'socket error ' . $errno)];
        }
        stream_set_timeout($fp, $timeout);

        $read = static function () use ($fp): array {
            $code = 0;
            $all = '';
            while (($line = fgets($fp, 515)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($code === 0) {
                    $code = (int) substr($line, 0, 3);
                }
                $all .= ($all === '' ? '' : ' ') . $line;
                if (strlen($line) < 4 || $line[3] !== '-') {
                    break;
                }
            }
            return [$code, $all];
        };
        $cmd = static function (string $line) use ($fp, $read): array {
            fwrite($fp, $line . "\r\n");
            return $read();
        };
        $fail = static function (string $msg) use ($fp): array {
            @fwrite($fp, "QUIT\r\n");
            @fclose($fp);
            return ['ok' => false, 'error' => mb_substr($msg, 0, 300)];
        };

        [$c, $l] = $read();
        if ($c !== 220) {
            return $fail('SMTP 欢迎响应异常：' . $l);
        }
        $helo = 'anglersites.local';
        [$c, $l] = $cmd('EHLO ' . $helo);
        if ($c !== 250) {
            return $fail('SMTP EHLO 失败：' . $l);
        }
        if ($enc === 'tls') {
            [$c, $l] = $cmd('STARTTLS');
            if ($c !== 220) {
                return $fail('SMTP STARTTLS 失败：' . $l);
            }
            $crypto = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($crypto !== true) {
                return $fail('SMTP TLS 握手失败');
            }
            [$c, $l] = $cmd('EHLO ' . $helo);
            if ($c !== 250) {
                return $fail('SMTP TLS 后 EHLO 失败：' . $l);
            }
        }
        $user = (string) $smtp['username'];
        if ($user !== '') {
            [$c, $l] = $cmd('AUTH LOGIN');
            if ($c !== 334) {
                return $fail('SMTP AUTH LOGIN 不支持：' . $l);
            }
            [$c, $l] = $cmd(base64_encode($user));
            if ($c !== 334) {
                return $fail('SMTP 用户名被拒：' . $l);
            }
            [$c, $l] = $cmd(base64_encode((string) $smtp['password']));
            if ($c !== 235) {
                return $fail('SMTP 认证失败：' . $l);
            }
        }
        $from = (string) $smtp['from_email'];
        [$c, $l] = $cmd('MAIL FROM:<' . $from . '>');
        if ($c !== 250) {
            return $fail('SMTP MAIL FROM 被拒：' . $l);
        }
        foreach ($mail['to'] as $rcpt) {
            [$c, $l] = $cmd('RCPT TO:<' . $rcpt . '>');
            if ($c !== 250 && $c !== 251) {
                return $fail('SMTP RCPT TO 被拒（' . $rcpt . '）：' . $l);
            }
        }
        [$c, $l] = $cmd('DATA');
        if ($c !== 354) {
            return $fail('SMTP DATA 被拒：' . $l);
        }
        $clean = static fn(string $s): string => trim(str_replace(["\r", "\n"], ' ', $s));
        $subject = $clean($mail['subject']);
        $fromName = $clean((string) $mail['from_name']);
        $msgId = bin2hex(random_bytes(12));
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1) ?: 'localhost';
        $headers = [
            'Date: ' . date('r'),
            'From: ' . ($fromName !== '' ? '=?UTF-8?B?' . base64_encode($fromName) . '?= ' : '') . '<' . $from . '>',
            'To: ' . implode(', ', $mail['to']),
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: <' . $msgId . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        $text = str_replace(["\r\n", "\r"], "\n", (string) $mail['text']);
        $text = preg_replace('/^\./m', '..', $text) ?? $text;
        $data = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $text) . "\r\n.\r\n";
        fwrite($fp, $data);
        [$c, $l] = $read();
        if ($c !== 250) {
            return $fail('SMTP 发送被拒：' . $l);
        }
        @fwrite($fp, "QUIT\r\n");
        @fclose($fp);
        return ['ok' => true, 'error' => ''];
    }
}
