<?php
declare(strict_types=1);

/**
 * 广告转发渠道（DB 化）：站点级转发目标渠道的增删改查与 fan-out。
 *
 * 渠道两类：
 *  - official  直连平台 API（meta / ga4 / google_ads）；auth_header 可空（空=用站点既有凭据）
 *  - app_proxy 转发到中央应用（如 sprites.ai）；endpoint + auth_header（代理令牌）
 *
 * 设计约束：
 *  - 转发凭据一律来自本表（DB），不读 META_APP_ID / META_APP_SECRET 等 .env；
 *    那些 env 只用于 Meta OAuth 授权流程（AdsMeta）。
 *  - fanout() 逐渠道转发，并把每个渠道的成败结果记到 ads_events
 *    （channel_id / channel_type / platform / status），供重试与对账。
 */
final class AdChannels
{
    public const CHANNEL_TYPES = ['official', 'app_proxy'];
    public const PLATFORMS = ['meta', 'ga4', 'google_ads', 'sprites_ai'];

    /** 表是否存在（老库未跑 33 迁移时降级为无渠道） */
    public static function tableExists(): bool
    {
        try {
            Db::q('SELECT 1 FROM ad_forward_channels LIMIT 1', []);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 列出站点渠道。$platform=null 取全部。
     * @return array<int,array<string,mixed>>
     */
    public static function listOf(string $siteId, ?string $platform = null): array
    {
        if (!self::tableExists()) {
            return [];
        }
        $sql = 'SELECT * FROM ad_forward_channels WHERE site_id = ?';
        $args = [$siteId];
        if ($platform !== null) {
            $sql .= ' AND platform = ?';
            $args[] = $platform;
        }
        $sql .= ' ORDER BY priority ASC, created_at ASC';
        $out = [];
        foreach (Db::all($sql, $args) as $row) {
            $out[] = self::shape($row);
        }
        return $out;
    }

    /**
     * 创建渠道。$data 支持：name/channel_type/platform/endpoint/auth_header/
     * payload_json/dedup_key/enabled/priority/status。
     * channel_type 限 official|app_proxy；platform 限 meta|ga4|google_ads|sprites_ai。
     */
    public static function create(string $siteId, array $data): array
    {
        if (!self::tableExists()) {
            throw new RuntimeException('ad_forward_channels 表不存在（未跑 33 迁移）');
        }
        $channelType = (string) ($data['channel_type'] ?? 'official');
        $platform = (string) ($data['platform'] ?? 'meta');
        if (!in_array($channelType, self::CHANNEL_TYPES, true)) {
            throw new InvalidArgumentException('unknown channel_type: ' . $channelType);
        }
        if (!in_array($platform, self::PLATFORMS, true)) {
            throw new InvalidArgumentException('unknown channel platform: ' . $platform);
        }
        $now = Str::now();
        $id = Str::shortuuid();
        Db::insert('ad_forward_channels', [
            'id' => $id,
            'site_id' => $siteId,
            'name' => trim((string) ($data['name'] ?? '')),
            'channel_type' => $channelType,
            'platform' => $platform,
            'endpoint' => isset($data['endpoint']) ? trim((string) $data['endpoint']) : null,
            'auth_header' => isset($data['auth_header']) ? trim((string) $data['auth_header']) : null,
            'payload_json' => self::normalizePayloadJson($data['payload_json'] ?? null),
            'dedup_key' => trim((string) ($data['dedup_key'] ?? '')),
            'enabled' => isset($data['enabled']) ? ((int) $data['enabled'] === 1 ? 1 : 0) : 1,
            'priority' => isset($data['priority']) ? (int) $data['priority'] : 100,
            'status' => trim((string) ($data['status'] ?? 'active')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Audit::log('site.ad_channel.create', $siteId, 'ad_forward_channels', $id, ['platform' => $platform, 'channel_type' => $channelType]);
        return self::find($siteId, $id);
    }

    /** 更新渠道（部分字段；未提供的保持原值）。auth_header 留空保持原值。 */
    public static function update(string $siteId, string $id, array $data): array
    {
        if (!self::tableExists()) {
            throw new RuntimeException('ad_forward_channels 表不存在（未跑 33 迁移）');
        }
        $cur = self::find($siteId, $id);
        if ($cur === null) {
            throw new RuntimeException('ad channel not found: ' . $id);
        }
        $row = [];
        if (isset($data['name'])) {
            $row['name'] = trim((string) $data['name']);
        }
        if (isset($data['channel_type'])) {
            $ct = (string) $data['channel_type'];
            if (!in_array($ct, self::CHANNEL_TYPES, true)) {
                throw new InvalidArgumentException('unknown channel_type: ' . $ct);
            }
            $row['channel_type'] = $ct;
        }
        if (isset($data['platform'])) {
            $pf = (string) $data['platform'];
            if (!in_array($pf, self::PLATFORMS, true)) {
                throw new InvalidArgumentException('unknown channel platform: ' . $pf);
            }
            $row['platform'] = $pf;
        }
        if (isset($data['endpoint'])) {
            $row['endpoint'] = trim((string) $data['endpoint']);
        }
        if (isset($data['auth_header']) && trim((string) $data['auth_header']) !== '') {
            $row['auth_header'] = trim((string) $data['auth_header']);
        }
        if (isset($data['payload_json'])) {
            $row['payload_json'] = self::normalizePayloadJson($data['payload_json']);
        }
        if (isset($data['dedup_key'])) {
            $row['dedup_key'] = trim((string) $data['dedup_key']);
        }
        if (isset($data['enabled'])) {
            $row['enabled'] = ((int) $data['enabled'] === 1) ? 1 : 0;
        }
        if (isset($data['priority'])) {
            $row['priority'] = (int) $data['priority'];
        }
        if (isset($data['status'])) {
            $row['status'] = trim((string) $data['status']);
        }
        $row['updated_at'] = Str::now();
        $sets = implode(',', array_map(static fn(string $k): string => $k . ' = :' . $k, array_keys($row)));
        $args = $row + ['id' => $id, 'site_id' => $siteId];
        Db::q("UPDATE ad_forward_channels SET {$sets} WHERE id = :id AND site_id = :site_id", $args);
        Audit::log('site.ad_channel.update', $siteId, 'ad_forward_channels', $id, ['fields' => array_keys($row)]);
        return self::find($siteId, $id);
    }

    /** 删除渠道 */
    public static function delete(string $siteId, string $id): void
    {
        if (!self::tableExists()) {
            return;
        }
        Db::q('DELETE FROM ad_forward_channels WHERE id = ? AND site_id = ?', [$id, $siteId]);
        Audit::log('site.ad_channel.delete', $siteId, 'ad_forward_channels', $id, []);
    }

    /**
     * 某站点 + 平台的启用渠道（fan-out 目标），按 priority 升序。
     * @return array<int,array<string,mixed>>
     */
    public static function enabledFor(string $siteId, string $platform): array
    {
        if (!self::tableExists()) {
            return [];
        }
        $rows = Db::all(
            'SELECT * FROM ad_forward_channels WHERE site_id = ? AND platform = ? AND enabled = 1 AND status = ? ORDER BY priority ASC, created_at ASC',
            [$siteId, $platform, 'active']
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::shape($row);
        }
        return $out;
    }

    /**
     * fan-out：逐启用渠道转发 $event，每渠道结果（status/channel_id/channel_type/platform）
     * 记入 ads_events。$sendFn(array $channel, array $event): array{ok:bool,code:int,body:string}。
     *
     * @return array<int,array<string,mixed>> 每渠道一条 {channel,ok,code,body,event_id}
     */
    public static function fanout(string $siteId, string $platform, array $event, callable $sendFn): array
    {
        $channels = self::enabledFor($siteId, $platform);
        $results = [];
        foreach ($channels as $ch) {
            $chId = (string) $ch['id'];
            $res = $sendFn($ch, $event);
            $ok = !empty($res['ok']);
            $code = (int) ($res['code'] ?? 0);
            $body = (string) ($res['body'] ?? '');
            $eventId = (string) ($event['event_id'] ?? '');
            $eventName = (string) ($event['event_name'] ?? 'event');
            $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];
            $user = is_array($event['user'] ?? null) ? $event['user'] : [];
            try {
                $rowId = Ads::record(
                    $siteId,
                    $platform,
                    $eventName,
                    $eventId !== '' ? $eventId : Ads::newEventId($eventName),
                    $payload,
                    $user,
                    null,
                    (string) ($event['log_tag'] ?? ''),
                    []
                );
                Db::q(
                    'UPDATE ads_events SET channel_id=?, channel_type=?, platform=? WHERE id=?',
                    [$chId, (string) $ch['channel_type'], $platform, $rowId]
                );
                if ($ok) {
                    Ads::markSent($rowId, $code, $body);
                } else {
                    Ads::markFailed($rowId, $code, $body);
                }
            } catch (Throwable) {
                // ads_events 增强列/表缺失时降级：仅收集结果，不阻断 fan-out
            }
            $results[] = [
                'channel' => $ch,
                'ok' => $ok,
                'code' => $code,
                'body' => substr($body, 0, 500),
                'event_id' => (string) ($event['event_id'] ?? ''),
            ];
        }
        return $results;
    }

    /** 取单条（渠道管理页/测试用） */
    public static function find(string $siteId, string $id): ?array
    {
        if (!self::tableExists()) {
            return null;
        }
        $row = Db::one('SELECT * FROM ad_forward_channels WHERE site_id = ? AND id = ?', [$siteId, $id]);
        return $row === null ? null : self::shape($row);
    }

    private static function shape(array $row): array
    {
        $row['enabled'] = (int) ($row['enabled'] ?? 1) === 1;
        $row['priority'] = (int) ($row['priority'] ?? 100);
        $payload = $row['payload_json'] ?? null;
        if ($payload !== null && $payload !== '') {
            $decoded = json_decode((string) $payload, true);
            $row['payload'] = is_array($decoded) ? $decoded : [];
        } else {
            $row['payload'] = [];
        }
        return $row;
    }

    /** payload_json 归一：字符串直接存；数组 JSON 序列化；空存 null */
    private static function normalizePayloadJson(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v)) {
            $s = trim($v);
            return $s === '' ? null : $s;
        }
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
