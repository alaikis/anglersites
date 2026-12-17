<?php
/**
 * 灵魂 = 可复用的分身条件组。
 *
 * 定位：分身（variants）决定"这条内容对谁换成什么"，灵魂只决定"对谁"。
 * 一组条件（比如 西语区 + 移动端）抽出来叫灵魂，多个分身引用同一灵魂，
 * 改一处就全站生效，不用每条内容各抄一遍 JSON。
 *
 * 边界（和 009 一致）：条件只看访客来源环境，不看机器判定。
 * is_bot / risk_score / is_reviewer 这些字段由 Conditions::MACHINE_FIELDS 硬拒绝，
 * 灵魂也不会给它们开后门。
 */
declare(strict_types=1);

final class Souls
{
    public const STATUSES = ['active', 'paused'];

    /** @return array<int,array> 按优先级无关，新的在前 */
    public static function listOf(string $siteId): array
    {
        return Db::all(
            'SELECT * FROM variant_souls WHERE site_id = ? AND deleted_at IS NULL ORDER BY created_at DESC',
            [$siteId]
        );
    }

    /** @return array<string,array> id => 行，给视图按 soul_id 取名字用 */
    public static function keyed(string $siteId): array
    {
        $out = [];
        foreach (self::listOf($siteId) as $row) {
            $out[(string) $row['id']] = $row;
        }
        return $out;
    }

    public static function get(string $siteId, string $id): ?array
    {
        return Db::one(
            'SELECT * FROM variant_souls WHERE id = ? AND site_id = ? AND deleted_at IS NULL',
            [$id, $siteId]
        );
    }

    public static function create(string $siteId, array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('灵魂名称不能为空', 422);
        }
        $conds = self::decodeJson($in['conditions_json'] ?? '{"all":[]}', '条件表达式');
        Conditions::assert($conds);

        $row = [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'name' => mb_substr($name, 0, 120),
            'conditions_json' => self::json($conds),
            'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 500),
            'status' => self::status((string) ($in['status'] ?? 'active')),
        ];
        Db::insert('variant_souls', $row);
        Variants::flush();
        return self::get($siteId, (string) $row['id']) ?? $row;
    }

    public static function update(string $siteId, string $id, array $in): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('灵魂不存在', 404);
        }
        $row = [];
        if (isset($in['name'])) {
            $name = trim((string) $in['name']);
            if ($name === '') {
                throw new HttpError('灵魂名称不能为空', 422);
            }
            $row['name'] = mb_substr($name, 0, 120);
        }
        if (isset($in['conditions_json'])) {
            $conds = self::decodeJson($in['conditions_json'], '条件表达式');
            Conditions::assert($conds);
            $row['conditions_json'] = self::json($conds);
        }
        if (isset($in['note'])) {
            $row['note'] = mb_substr(trim((string) $in['note']), 0, 500);
        }
        if (isset($in['status'])) {
            $row['status'] = self::status((string) $in['status']);
        }
        if ($row !== []) {
            Db::update('variant_souls', $row, 'id = :id AND site_id = :sid', ['id' => $id, 'sid' => $siteId]);
            Variants::flush();
        }
        return self::get($siteId, $id) ?? $cur;
    }

    public static function toggle(string $siteId, string $id): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('灵魂不存在', 404);
        }
        $next = (string) $cur['status'] === 'active' ? 'paused' : 'active';
        return self::update($siteId, $id, ['status' => $next]);
    }

    public static function remove(string $siteId, string $id): void
    {
        $used = self::usageOf($siteId, $id);
        if ($used !== []) {
            throw new HttpError(
                '这个灵魂还被 ' . count($used) . ' 个分身引用，先把它们改成别处灵魂或不引用，再删。'
                . '（引用方：' . implode('、', array_slice(array_map(static fn (array $v): string => (string) ($v['name'] ?? ''), $used), 0, 3)) . '）',
                422
            );
        }
        Db::update(
            'variant_souls',
            ['deleted_at' => Str::now(), 'status' => 'paused'],
            'id = :id AND site_id = :sid',
            ['id' => $id, 'sid' => $siteId]
        );
        // 引用它的分身保留 soul_id，但解析时会因找不到灵魂而回落到自身条件，不静默放宽
        Variants::flush();
    }

    /**
     * 谁在用这个灵魂：返回未删除、引用它的分身。
     * 后台拿它显示"被 N 个分身使用"，删除前拿它做护栏。
     *
     * @return array<int,array>
     */
    public static function usageOf(string $siteId, string $soulId): array
    {
        if ($soulId === '') {
            return [];
        }
        return Db::all(
            'SELECT id, name, target, target_ref, status FROM variants'
            . ' WHERE site_id = ? AND soul_id = ? AND deleted_at IS NULL'
            . ' ORDER BY created_at ASC',
            [$siteId, $soulId]
        );
    }

    public static function conditionsOf(string $siteId, string $soulId): ?array
    {
        if ($soulId === '') {
            return null;
        }
        $row = self::get($siteId, $soulId);
        if ($row === null || (string) $row['status'] !== 'active') {
            return null;
        }
        $c = json_decode((string) $row['conditions_json'], true);
        return is_array($c) ? $c : null;
    }

    /** 按名称（或 id）取活动灵魂的条件，供模板 when="soul:xxx" 引用 */
    public static function conditionsByName(string $siteId, string $name): ?array
    {
        $name = trim($name);
        if ($siteId === '' || $name === '') {
            return null;
        }
        $row = Db::one(
            'SELECT * FROM variant_souls WHERE site_id = ? AND (name = ? OR id = ?) AND deleted_at IS NULL AND status = ? LIMIT 1',
            [$siteId, $name, $name, 'active']
        );
        if ($row === null) {
            return null;
        }
        $c = json_decode((string) $row['conditions_json'], true);
        return is_array($c) ? $c : null;
    }

    public static function status(string $s): string
    {
        $s = strtolower(trim($s));
        if (!in_array($s, self::STATUSES, true)) {
            throw new HttpError('灵魂状态只能是 active / paused', 422);
        }
        return $s;
    }

    /** 给视图用的一句话摘要：西语区 + 移动端 */
    public static function summary(array $row): string
    {
        $conds = json_decode((string) ($row['conditions_json'] ?? '{"all":[]}'), true);
        if (!is_array($conds) || empty($conds['all'])) {
            return '所有人';
        }
        $parts = [];
        foreach ($conds['all'] as $c) {
            if (!is_array($c)) {
                continue;
            }
            $field = (string) ($c['field'] ?? '');
            $op = (string) ($c['op'] ?? '');
            $val = $c['value'] ?? '';
            if (is_array($val)) {
                $val = implode('/', array_map('strval', $val));
            }
            $parts[] = $field . ' ' . $op . ' ' . (string) $val;
        }
        return $parts === [] ? '所有人' : implode('，', $parts);
    }

    private static function json(array $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function decodeJson(mixed $raw, string $label): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $raw = trim((string) $raw);
        if ($raw === '') {
            return ['all' => []];
        }
        $v = json_decode($raw, true);
        if (!is_array($v)) {
            throw new HttpError($label . '不是合法 JSON', 422);
        }
        return $v;
    }
}
