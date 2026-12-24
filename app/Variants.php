<?php
/**
 * 条件变体：同一份内容的另一种呈现。
 *
 * resolve 语义（照设计文档 §3.4 落地）：
 *   1. 只看 status='active' 的变体；
 *   2. priority 降序，并列时 created_at 早的优先（幂等，避免同分随机跳）；
 *   3. 第一个条件全命中的返回；都不命中 → is_fallback=1 的那条；
 *   4. 连 fallback 都没有 → 返回 null，前台 100% 用原条目内容（不做任何改写）。
 *
 * 一次响应只 resolve 一次，结果缓存到 self::$resolved。
 */
declare(strict_types=1);

final class Variants
{
    public const TARGETS = ['entry', 'block', 'tag', 'field', 'menu'];
    public const STATUSES = ['draft', 'active', 'paused'];

    /** @var array<string,array{0:?array,1:string}> */
    private static array $resolved = [];

    // ------------------------------------------------------------ 读取 / 解析

    public static function listOf(string $siteId, ?string $entryId = null, ?string $target = null): array
    {
        $sql = 'SELECT * FROM variants WHERE site_id = ? AND deleted_at IS NULL';
        $args = [$siteId];
        if ($entryId !== null) {
            $sql .= ' AND entry_id = ?';
            $args[] = $entryId;
        }
        if ($target !== null) {
            $sql .= ' AND target = ?';
            $args[] = $target;
        }
        $sql .= ' ORDER BY priority DESC, created_at ASC';
        return Db::all($sql, $args);
    }

    public static function get(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM variants WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$id, $siteId]);
    }

    /**
     * 条目变体解析
     * @return array{0:?array,1:string} [变体|null, variant|fallback|none]
     */
    public static function forEntry(string $siteId, string $entryId, array $ctx): array
    {
        $key = $siteId . '|entry|' . $entryId . '|' . self::ctxKey($ctx);
        if (isset(self::$resolved[$key])) {
            return self::$resolved[$key];
        }
        $rows = array_values(array_filter(
            self::listOf($siteId, $entryId, 'entry'),
            static fn(array $r): bool => (string) $r['status'] === 'active'
        ));
        return self::$resolved[$key] = self::resolve($rows, $ctx);
    }

    /** 块 / 字段变体解析（同一份 entry 下按 target_ref 过滤） */
    public static function forBlock(string $siteId, string $entryId, string $ref, array $ctx): array
    {
        $key = $siteId . '|block|' . $entryId . '|' . $ref . '|' . self::ctxKey($ctx);
        if (isset(self::$resolved[$key])) {
            return self::$resolved[$key];
        }
        $rows = array_values(array_filter(
            self::listOf($siteId, $entryId),
            static fn(array $r): bool => (string) $r['status'] === 'active'
                && (string) $r['target'] !== 'entry'
                && (string) ($r['target_ref'] ?? '') === $ref
        ));
        return self::$resolved[$key] = self::resolve($rows, $ctx);
    }

    /**
     * 标签变体解析（模板标签 [[tag:ref variant=xxx]] 用）。
     * 作用域：entry_id 为空 = 全站通用的标签覆盖；非空 = 只对那一条的页面生效。
     * @return array{0:?array,1:string}
     */
    public static function forTag(string $siteId, string $ref, array $ctx, ?string $entryId = null): array
    {
        $key = $siteId . '|tag|' . ($entryId ?? '-') . '|' . $ref . '|' . self::ctxKey($ctx);
        if (isset(self::$resolved[$key])) {
            return self::$resolved[$key];
        }
        $sql = 'SELECT * FROM variants WHERE site_id = ? AND deleted_at IS NULL AND target = ? AND target_ref = ?'
            . ' AND (entry_id IS NULL';
        $args = [$siteId, 'tag', $ref];
        if ($entryId !== null) {
            $sql .= ' OR entry_id = ?';
            $args[] = $entryId;
        }
        $sql .= ') ORDER BY priority DESC, created_at ASC';
        $rows = array_values(array_filter(
            Db::all($sql, $args),
            static fn(array $r): bool => (string) $r['status'] === 'active'
        ));
        return self::$resolved[$key] = self::resolve($rows, $ctx);
    }

    /**
     * 标签变体的 payload 拆解。
     * 正形：{"attrs":{"alt":"轻量版"},"text":"","html":""}
     * 兼容：直接把标量字段写成扁平结构 {"alt":"轻量版"}。
     * @return array{attrs:array<string,string>,text:string,html:string}
     */
    public static function tagPayload(array $variant): array
    {
        $out = ['attrs' => [], 'text' => '', 'html' => ''];
        $payload = json_decode((string) ($variant['payload_json'] ?? '{}'), true);
        if (!is_array($payload)) {
            return $out;
        }
        if (isset($payload['attrs']) && is_array($payload['attrs'])) {
            foreach ($payload['attrs'] as $k => $v) {
                if (is_string($k) && $k !== '' && is_scalar($v)) {
                    $out['attrs'][$k] = (string) $v;
                }
            }
        } else {
            foreach ($payload as $k => $v) {
                if (!is_string($k) || $k === '' || in_array($k, ['text', 'html'], true)) {
                    continue;
                }
                if (is_scalar($v) && (string) $v !== '') {
                    $out['attrs'][$k] = (string) $v;
                }
            }
        }
        if (isset($payload['text']) && is_scalar($payload['text'])) {
            $out['text'] = trim((string) $payload['text']);
        }
        if (isset($payload['html']) && is_scalar($payload['html'])) {
            $out['html'] = trim((string) $payload['html']);
        }
        return $out;
    }

    /** 上下文指纹：同一请求内上下文稳定，缓存安全；不同上下文（含后台上下文模拟）必须分开算 */
    private static function ctxKey(array $ctx): string
    {
        ksort($ctx);
        return substr(md5((string) json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 12);
    }

    /** 变体被改写后调用，避免同请求内拿到旧解析结果 */
    public static function flush(): void
    {
        self::$resolved = [];
    }

    /**
     * @param array<int,array> $rows 已按 priority DESC, created_at ASC 排好
     * @return array{0:?array,1:string}
     */
    public static function resolve(array $rows, array $ctx): array
    {
        $fallback = null;
        foreach ($rows as $r) {
            [$conds] = self::conditionsFor($r);
            if ($conds === null) {
                // 受众条件组暂停/删除/跨站：抓不到条件，这个内容变体整体不参与解析。
                // 不能回落成空条件——空条件在 Conditions::matches() 里是"全员命中"，回落等于把内容换给所有人。
                continue;
            }
            if ((int) ($r['is_fallback'] ?? 0) === 1) {
                $fallback ??= $r;
                continue;
            }
            if (Conditions::matches($conds, $ctx)) {
                return [$r, 'variant'];
            }
        }
        if ($fallback !== null) {
            return [$fallback, 'fallback'];
        }
        return [null, 'none'];
    }

    /**
     * 把变体 payload 合进条目数据。变体为空则原样返回条目。
     * body 是整块 HTML（portable text），标题/摘要之类谁在 payload 里就覆盖谁。
     */
    public static function apply(array $entry, ?array $variant): array
    {
        if ($variant === null) {
            return $entry;
        }
        $payload = json_decode((string) ($variant['payload_json'] ?? '{}'), true);
        if (!is_array($payload) || $payload === []) {
            return $entry;
        }
        $orig = is_array($entry['data'] ?? null) ? $entry['data'] : [];
        if (($payload['__mode'] ?? '') === 'snapshot') {
            // 快照：整份替换，inherit 字段取原文
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $inherit = is_array($payload['inherit'] ?? null) ? $payload['inherit'] : [];
            foreach ($inherit as $k) {
                if (is_string($k) && $k !== '' && array_key_exists($k, $orig)) {
                    $data[$k] = $orig[$k];
                }
            }
            $entry['data'] = $data;
        } else {
            // 旧差异：仅覆盖改动字段
            $data = $orig;
            foreach ($payload as $k => $v) {
                if (!is_string($k) || $k === '') {
                    continue;
                }
                $data[$k] = $v;
            }
            $entry['data'] = $data;
        }
        $entry['_variant'] = [
            'id' => (string) $variant['id'],
            'name' => (string) $variant['name'],
        ];
        return $entry;
    }

    /** debug 头用：v_xxx / fallback / none */
    public static function debugTag(array $pair): string
    {
        [$v, $from] = $pair;
        if ($from === 'variant' && $v !== null) {
            return (string) $v['id'];
        }
        return $from;
    }

    /** 聚合计数：只加数，不落任何标识 */
    public static function bump(string $id): void
    {
        if ((string) (Env::get('VARIANT_COUNT_HITS') ?? '1') === '0') {
            return;
        }
        try {
            Db::q('UPDATE variants SET hit_count = hit_count + 1 WHERE id = ?', [$id]);
        } catch (Throwable $e) {
            Log::error('variant_hit_count_failed', ['msg' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------ 写入

    public static function create(string $siteId, array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new HttpError('变体名称不能为空', 422);
        }
        $target = (string) ($in['target'] ?? 'entry');
        if (!in_array($target, self::TARGETS, true)) {
            throw new HttpError('未知变体类型：' . $target, 422);
        }
        $entryId = ($in['entry_id'] ?? null) ?: null;
        $ref = ($in['target_ref'] ?? null) ?: null;
        if ($target === 'entry' && $entryId === null) {
            throw new HttpError('条目变体必须挂在一个条目上', 422);
        }
        if ($target !== 'entry' && $ref === null) {
            throw new HttpError($target . ' 变体必须指定 target_ref', 422);
        }
        if ($entryId !== null && !Db::one('SELECT id FROM entries WHERE id = ? AND site_id = ? AND deleted_at IS NULL', [$entryId, $siteId])) {
            throw new HttpError('条目不存在或不属于本站点', 404);
        }

        $conds = self::decodeJson($in['conditions_json'] ?? '{"all":[]}', '条件表达式');
        Conditions::assert($conds);
        $payload = self::decodeJson($in['payload_json'] ?? '{}', '内容');

        $soulId = trim((string) ($in['soul_id'] ?? '')) ?: null;
        if ($soulId !== null && Souls::get($siteId, $soulId) === null) {
            throw new HttpError('受众条件组不存在或不属于本站点', 404);
        }

        // 引用了受众条件组：条件归组管，自身条件落库统一清成空表达式（soulTakesOver），
        // 渲染时由 conditionsFor 用受众条件组接管。填了自身条件也不保留，避免「组 AND 自身」造成不可满足。

        $row = [
            'id' => Str::shortuuid(),
            'site_id' => $siteId,
            'entry_id' => $entryId,
            'collection_id' => $in['collection_id'] ?? null,
            'target' => $target,
            'target_ref' => $ref,
            'soul_id' => $soulId,
            'name' => mb_substr($name, 0, 120),
            'priority' => max(-1000, min(1000, (int) ($in['priority'] ?? 100))),
            'status' => self::status((string) ($in['status'] ?? 'draft')),
            'is_fallback' => (int) ($in['is_fallback'] ?? 0) === 1 ? 1 : 0,
            // 与 update 路径一致：一旦引用受众条件组，自身条件落库统一清成空表达式，
            // 渲染时由 conditionsFor 用受众条件组接管，避免「组条件 AND 自身条件」造成不可满足。
            'conditions_json' => self::json($soulId !== null
                ? self::soulTakesOver($siteId, (string) $soulId, $conds)
                : $conds),
            'payload_json' => self::json($payload),
            'hit_count' => 0,
        ];
        Db::insert('variants', $row);
        self::flush();
        return self::get($siteId, $row['id']) ?? $row;
    }

    public static function update(string $siteId, string $id, array $in): array
    {
        $cur = self::get($siteId, $id);
        if ($cur === null) {
            throw new HttpError('变体不存在', 404);
        }
        $row = [];
        if (isset($in['name'])) {
            $name = trim((string) $in['name']);
            if ($name === '') {
                throw new HttpError('变体名称不能为空', 422);
            }
            $row['name'] = mb_substr($name, 0, 120);
        }
        if (isset($in['conditions_json'])) {
            $conds = self::decodeJson($in['conditions_json'], '条件表达式');
            Conditions::assert($conds);
            $row['conditions_json'] = self::json($conds);
        }
        if (isset($in['payload_json'])) {
            $row['payload_json'] = self::json(self::decodeJson($in['payload_json'], '内容'));
        }
        if (isset($in['priority'])) {
            $row['priority'] = max(-1000, min(1000, (int) $in['priority']));
        }
        if (isset($in['status'])) {
            $row['status'] = self::status((string) $in['status']);
        }
        if (isset($in['is_fallback'])) {
            $row['is_fallback'] = (int) $in['is_fallback'] === 1 ? 1 : 0;
        }
        if (array_key_exists('soul_id', $in)) {
            $soulId = trim((string) $in['soul_id']) ?: null;
            if ($soulId !== null && Souls::get($siteId, $soulId) === null) {
                throw new HttpError('受众条件组不存在或不属于本站点', 404);
            }
            $row['soul_id'] = $soulId;
        }
        // 最终生效的受众条件组：本次改了就用新的，没改就沿用库里那份
        $finalSoul = array_key_exists('soul_id', $row) ? $row['soul_id'] : ($cur['soul_id'] ?? null);
        if (trim((string) ($finalSoul ?? '')) !== '' && isset($row['conditions_json'])) {
            $row['conditions_json'] = self::json(self::soulTakesOver($siteId, (string) $finalSoul, self::decodeJson($row['conditions_json'], '')));
        }

        if ($row !== []) {
            Db::update('variants', $row, 'id = :id AND site_id = :sid', ['id' => $id, 'sid' => $siteId]);
            self::flush();
        }
        return self::get($siteId, $id) ?? $cur;
    }

    public static function remove(string $siteId, string $id): void
    {
        Db::update('variants', ['deleted_at' => Str::now()], 'id = :id AND site_id = :sid', ['id' => $id, 'sid' => $siteId]);
        self::flush();
    }

    public static function status(string $s): string
    {
        $s = strtolower(trim($s));
        if (!in_array($s, self::STATUSES, true)) {
            throw new HttpError('变体状态只能是 draft / active / paused', 422);
        }
        return $s;
    }

    public static function conditions(array $row): array
    {
        $c = json_decode((string) ($row['conditions_json'] ?? '{"all":[]}'), true);
        return is_array($c) ? $c : ['all' => []];
    }

    /**
     * 真正的判定条件：挂在受众条件组上且组 active → 用组的；否则用变体自己的。
     * 受众条件组暂停/删除一律不参与解析，不做"条件为空就全员命中"的隐式放宽。
     */
    public static function effectiveConditions(array $row): array
    {
        $soulId = trim((string) ($row['soul_id'] ?? ''));
        if ($soulId !== '' && class_exists('Souls', false)) {
            $soul = Souls::conditionsOf((string) ($row['site_id'] ?? ''), $soulId);
            if ($soul !== null) {
                return $soul;
            }
        }
        return self::conditions($row);
    }

    /**
     * 分身此刻的条件来源（三态，唯一入口）。
     *
     * @return array{0:?array,1:string} [条件表达式|null, soul|self|soul_unavailable]
     *   null 表示"这个内容变体不该参与解析"：受众条件组暂停/删除/不属于本站点时，变体整体下线，
     *   而不是退回它自己填的那套条件。理由同 resolve()：空条件是全员命中，回落只会放开。
     */
    public static function conditionsFor(array $row): array
    {
        $soulId = trim((string) ($row['soul_id'] ?? ''));
        if ($soulId === '') {
            return [self::conditions($row), 'self'];
        }
        if (!class_exists('Souls', false)) {
            return [null, 'soul_unavailable'];
        }
        $soul = Souls::conditionsOf((string) ($row['site_id'] ?? ''), $soulId);
        if ($soul === null) {
            return [null, 'soul_unavailable'];
        }
        // 受众条件组接管：只用组那套条件，不 AND 变体自身条件（写入侧已被 soulTakesOver 清成空）。
        // 这样 es 组 + 自身 de 的冲突不会出现，命中完全由受众条件组决定。
        return [$soul, 'soul'];
    }

    /**
     * 写入侧收敛：内容变体一旦引用受众条件组，条件就归组管。
     * 落库统一清成空表达式，填了也不保留——库里躺着"看着有、其实不生效"的条件，比没有更糟。
     */
    private static function soulTakesOver(string $siteId, string $soulId, array $conds): array
    {
        if ($conds !== [] && $conds !== ['all' => []]) {
            try {
                Log::warn('variant.conditions_ignored_by_soul', [
                    'site_id' => $siteId,
                    'soul_id' => $soulId,
                ]);
            } catch (Throwable $e) {
                // 日志写不了不能连累保存，这种"填了被忽略"的事实落地比审计记录更要紧
            }
        }
        return ['all' => []];
    }

    /**
     * 行式表单 → 条件表达式：普通用户填表，不用写 JSON。
     *
     * 每行 field / op / value，字段留空的行整行忽略。
     * in / not_in / between 的值用逗号分隔；exists / is_true / is_false 不收值。
     * 白名单与「机器判定字段不许进条件」的红线统一由 Conditions::assert 兜住。
     */
    public static function conditionsFromRows(array $rows): array
    {
        $all = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $field = trim((string) ($row['field'] ?? ''));
            if ($field === '') {
                continue;
            }
            $op = trim((string) ($row['op'] ?? 'eq'));
            if (!in_array($op, Conditions::OPS, true)) {
                throw new ConditionsException('不支持的操作符：' . $op);
            }
            $one = ['field' => $field, 'op' => $op];
            if (!in_array($op, ['exists', 'is_true', 'is_false'], true)) {
                $raw = $row['value'] ?? '';
                if (in_array($op, ['in', 'not_in', 'between'], true)) {
                    $parts = is_array($raw) ? $raw : (preg_split('/[,，|]+/u', (string) $raw) ?: []);
                    $vals = [];
                    foreach ($parts as $piece) {
                        $piece = trim((string) $piece);
                        if ($piece !== '') {
                            $vals[] = $piece;
                        }
                    }
                    if ($op === 'between' && count($vals) !== 2) {
                        throw new ConditionsException('between 需要两个值，用逗号分隔');
                    }
                    $one['value'] = $vals;
                } else {
                    $one['value'] = is_scalar($raw) ? (string) $raw : '';
                }
            }
            $all[] = $one;
        }
        $conds = ['all' => $all];
        Conditions::assert($conds);
        return $conds;
    }

    /**
     * 表单里填的分身内容 → payload。
     *
     * 只认集合里真实存在的字段；留空的字段不进 payload，等于「这一项仍用原文」。
     * 类型按集合字段声明转换（number 转数字、boolean 转真假、json 解析）。
     */
    public static function payloadFromFields(array $input, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $slug = (string) ($f['slug'] ?? '');
            if ($slug === '' || !array_key_exists($slug, $input)) {
                continue;
            }
            $v = $input[$slug];
            $empty = is_string($v) ? trim($v) === '' : ($v === null || $v === []);
            if ($empty) {
                continue;
            }
            $type = (string) ($f['type'] ?? 'string');
            $out[$slug] = match ($type) {
                'number' => is_numeric($v) ? (str_contains((string) $v, '.') ? (float) $v : (int) $v) : $v,
                'boolean' => in_array($v, ['1', 'true', 'on', 'yes', true], true),
                'json' => is_string($v) ? (json_decode($v, true) ?? $v) : $v,
                default => $v,
            };
        }
        return $out;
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
            return [];
        }
        $v = json_decode($raw, true);
        if (!is_array($v)) {
            throw new HttpError($label . '不是合法 JSON', 422);
        }
        return $v;
    }
}
