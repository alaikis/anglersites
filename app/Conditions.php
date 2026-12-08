<?php
/**
 * 条件表达式（DSL）：单层 all（AND）+ 数组元素（OR）。
 *
 * {
 *   "all": [
 *     {"field":"device","op":"in","value":["mobile","tablet"]},
 *     {"field":"country","op":"in","value":["ES","MX"]},
 *     {"field":"query.app","op":"eq","value":"1"}
 *   ]
 * }
 *
 * 设计取舍：
 * - 只做「比较」，不做「识别」。没有 user_agent_raw / is_reviewer 之类的字段，
 *   也就不存在"按审核员身份切换内容"的写法。
 * - 不引入正则，避免写坏一条正则把整站前台拖死。
 */
declare(strict_types=1);

final class ConditionsException extends RuntimeException
{
}

final class Conditions
{
    /** 支持的操作符 */
    public const OPS = ['eq', 'neq', 'in', 'not_in', 'contains', 'starts_with', 'ends_with', 'between', 'gt', 'gte', 'lt', 'lte', 'exists', 'is_true', 'is_false'];

    /** 顶层允许的键 */
    private const ROOTS = ['all'];

    /**
     * 机器判定字段：只读观测，永久禁止作为条件。
     *
     * 这不是依赖"字段恰好不在白名单"，而是显式拒绝 + 明确报错。
     * 理由：一旦条件能按 is_bot 分流，系统就具备"给爬虫看一套、给真人看另一套"的能力，
     * 那正是广告平台政策里最要命的 cloaking。判定结果可以用来看报表，不能用来决定内容。
     */
    public const MACHINE_FIELDS = [
        'is_bot', 'bot_kind', 'bot_score', 'bot_reason', 'bot_platform',
        'bot_verified', 'is_machine', 'crawl_kind', 'official_crawler',
        // 风险分（009）：同样只读观测，分高只能被看见，不能换来另一套内容
        'risk_score', 'risk_band', 'risk_parts', 'fp_weak',
        'is_reviewer', 'is_auditor',
    ];

    /**
     * 校验表达式结构，返回错误列表（空数组 = 合法）
     * @return string[]
     */
    public static function validate(array $conds): array
    {
        $errs = [];
        foreach (array_keys($conds) as $k) {
            if (!in_array((string) $k, self::ROOTS, true)) {
                $errs[] = '不认识的顶层键：' . $k . '（只支持 all）';
            }
        }
        $list = $conds['all'] ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            $errs[] = 'all 必须是数组';
            return $errs;
        }
        if (count($list) > 30) {
            $errs[] = '条件条数过多（上限 30）';
        }
        foreach ($list as $i => $one) {
            if (!is_array($one)) {
                $errs[] = '第 ' . ($i + 1) . ' 条条件不是对象';
                continue;
            }
            $field = (string) ($one['field'] ?? '');
            if (in_array($field, self::MACHINE_FIELDS, true)) {
                $errs[] = '第 ' . ($i + 1) . ' 条：字段 ' . $field . ' 属于机器判定，只能用于统计剔除与流量排查，不允许作为内容分流条件';
                continue;
            }
            if (!self::knownField($field)) {
                $errs[] = '第 ' . ($i + 1) . ' 条：字段 ' . ($field === '' ? '(空)' : $field) . ' 不在白名单';
            }
            $op = (string) ($one['op'] ?? '');
            if (!in_array($op, self::OPS, true)) {
                $errs[] = '第 ' . ($i + 1) . ' 条：不支持的操作符 ' . ($op === '' ? '(空)' : $op);
            }
            if (in_array($op, ['in', 'not_in', 'between'], true)) {
                if (!isset($one['value']) || !is_array($one['value'])) {
                    $errs[] = '第 ' . ($i + 1) . ' 条：' . $op . ' 需要数组 value';
                } elseif ($op === 'between' && count($one['value']) !== 2) {
                    $errs[] = '第 ' . ($i + 1) . ' 条：between 需要两个端点';
                }
            }
        }
        return $errs;
    }

    public static function assert(array $conds): void
    {
        $errs = self::validate($conds);
        if ($errs !== []) {
            throw new ConditionsException(implode('；', $errs));
        }
    }

    /**
     * 操作符别名：让普通人用大白话写条件，不用记 eq / in 这些词。
     * @return array<string,string>
     */
    private static function opAliases(): array
    {
        return [
            '=' => 'eq', '==' => 'eq', '等于' => 'eq', '是' => 'eq',
            '!=' => 'neq', '<>' => 'neq', '不等于' => 'neq', '不是' => 'neq',
            'in' => 'in', '在' => 'in', '属于' => 'in',
            'not_in' => 'not_in', 'not in' => 'not_in', '不在' => 'not_in', '不属于' => 'not_in',
            'contains' => 'contains', '包含' => 'contains',
            'starts_with' => 'starts_with', '开头是' => 'starts_with', '前缀' => 'starts_with',
            'ends_with' => 'ends_with', '结尾是' => 'ends_with', '后缀' => 'ends_with',
            'between' => 'between', '介于' => 'between',
            '>' => 'gt', '大于' => 'gt',
            '>=' => 'gte', '不小于' => 'gte',
            '<' => 'lt', '小于' => 'lt',
            '<=' => 'lte', '不大于' => 'lte',
            'exists' => 'exists', '存在' => 'exists', '非空' => 'exists',
            'is_true' => 'is_true', '为真' => 'is_true',
            'is_false' => 'is_false', '为假' => 'is_false',
        ];
    }

    /**
     * 「一行一条」文本协议 → 条件数组。
     *
     * 写法（每行一条，空行与 # 开头的行忽略）：
     *   os = android
     *   country in US, CA
     *   device != desktop
     *   utm_source 包含 google
     *   is_new_visitor 为真
     *
     * 校验仍然全部走 validate()，机器判定字段一样会被拒绝。
     * @throws ConditionsException
     */
    public static function fromText(string $text): array
    {
        $aliases = self::opAliases();
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $out = [];
        foreach ($lines as $idx => $raw) {
            $line = trim((string) $raw);
            $no = $idx + 1;
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            // 字段名允许 query.xxx，取第一段
            if (!preg_match('/^([A-Za-z0-9_.\-]{1,40})\s*([\s\S]*)$/', $line, $m)) {
                throw new ConditionsException('第 ' . $no . ' 行：看不懂「' . $line . '」，格式是「字段 操作符 值」');
            }
            $field = $m[1];
            $rest = trim($m[2]);

            // 从长到短匹配操作符，避免 ">" 抢走 ">="
            $op = '';
            $value = '';
            $cands = array_keys($aliases);
            usort($cands, static fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
            foreach ($cands as $alias) {
                $alias = (string) $alias;
                if ($rest === $alias) {
                    $op = $alias;
                    $value = '';
                    break;
                }
                if (str_starts_with($rest, $alias)) {
                    $tail = substr($rest, strlen($alias));
                    // 英文单词型操作符后面必须跟空白，避免 "inside" 被吃成 in
                    if (preg_match('/^[a-z_]+$/', $alias) && $tail !== '' && !preg_match('/^\s/', $tail)) {
                        continue;
                    }
                    $op = $alias;
                    $value = trim($tail);
                    break;
                }
            }

            if ($op === '') {
                // 没写操作符：有逗号当「其中之一」，否则当「等于」
                $value = $rest;
                $op = str_contains($value, ',') || str_contains($value, '，') ? 'in' : 'eq';
            }

            $opCode = $aliases[$op];
            $one = ['field' => $field, 'op' => $opCode];

            if (in_array($opCode, ['exists', 'is_true', 'is_false'], true)) {
                $out[] = $one;
                continue;
            }
            if ($value === '') {
                throw new ConditionsException('第 ' . $no . ' 行：写了「' . $op . '」，但没写值');
            }
            $parts = array_values(array_filter(array_map('trim', preg_split('/[,，]/', $value) ?: []), static fn($x) => $x !== ''));
            if (in_array($opCode, ['in', 'not_in', 'between'], true)) {
                if ($opCode === 'between' && count($parts) !== 2) {
                    throw new ConditionsException('第 ' . $no . ' 行：介于 需要两个值，写成 1, 100');
                }
                $one['value'] = $parts;
            } else {
                $one['value'] = count($parts) > 1 ? implode(',', $parts) : ($parts[0] ?? '');
            }
            $out[] = $one;
        }

        $conds = ['all' => $out];
        self::assert($conds);
        return $conds;
    }

    /** 条件数组 → 「一行一条」文本（回填表单用） */
    public static function toText(array $conds): string
    {
        $alias = [
            'eq' => '=', 'neq' => '!=', 'in' => '在', 'not_in' => '不在',
            'contains' => '包含', 'starts_with' => '开头是', 'ends_with' => '结尾是',
            'between' => '介于', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=',
            'exists' => '存在', 'is_true' => '为真', 'is_false' => '为假',
        ];
        $rows = [];
        foreach (($conds['all'] ?? []) as $one) {
            if (!is_array($one)) {
                continue;
            }
            $op = (string) ($one['op'] ?? 'eq');
            $word = $alias[$op] ?? $op;
            if (in_array($op, ['exists', 'is_true', 'is_false'], true)) {
                $rows[] = (string) ($one['field'] ?? '') . ' ' . $word;
                continue;
            }
            $v = $one['value'] ?? '';
            $vs = is_array($v) ? implode(', ', array_map(static fn($x) => (string) $x, $v)) : (string) $v;
            $rows[] = (string) ($one['field'] ?? '') . ' ' . $word . ' ' . $vs;
        }
        return implode("\n", $rows);
    }

    /**
     * 表单统一入口：优先「一行一条」文本，其次兼容老的 conditions JSON。
     * @throws ConditionsException
     */
    public static function fromRequest(array $in): array
    {
        $text = trim((string) ($in['conditions_text'] ?? ''));
        if ($text !== '') {
            return self::fromText($text);
        }
        $raw = trim((string) ($in['conditions'] ?? ''));
        if ($raw === '') {
            return ['all' => []];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ConditionsException('条件格式不对：一行一条，或直接留空');
        }
        return $decoded;
    }

    public static function knownField(string $field): bool
    {
        // 双保险：别的调用方绕过 validate 直接问，也拿不到机器判定字段
        if (in_array($field, self::MACHINE_FIELDS, true)) {
            return false;
        }
        if (str_starts_with($field, 'query.')) {
            return preg_match('/^query\.[a-z0-9_]{1,32}$/i', $field) === 1;
        }
        return in_array($field, Context::FIELDS, true);
    }

    /** 全部命中才算命中；空条件 = 命中（便于做 fallback 变体） */
    public static function matches(array $conds, array $ctx): bool
    {
        $list = $conds['all'] ?? [];
        if (!is_array($list) || $list === []) {
            return true;
        }
        foreach ($list as $one) {
            if (!is_array($one)) {
                return false;
            }
            if (!self::matchOne($one, $ctx)) {
                return false;
            }
        }
        return true;
    }

    /** 单条条件命中原因，供后台「条件体检」面板用：true/false */
    public static function explain(array $conds, array $ctx): array
    {
        $out = [];
        foreach (($conds['all'] ?? []) as $i => $one) {
            $hit = is_array($one) && self::matchOne($one, $ctx);
            $out[] = [
                'index' => (int) $i,
                'field' => is_array($one) ? (string) ($one['field'] ?? '') : '',
                'op' => is_array($one) ? (string) ($one['op'] ?? '') : '',
                'want' => is_array($one) ? ($one['value'] ?? null) : null,
                'got' => is_array($one) ? self::value($ctx, (string) ($one['field'] ?? '')) : null,
                'hit' => $hit,
            ];
        }
        return $out;
    }

    private static function matchOne(array $one, array $ctx): bool
    {
        $field = (string) ($one['field'] ?? '');
        if (!self::knownField($field)) {
            return false;
        }
        $op = (string) ($one['op'] ?? '');
        $got = self::value($ctx, $field);
        $want = $one['value'] ?? null;

        return match ($op) {
            'eq' => self::eq($got, $want),
            'neq' => !self::eq($got, $want),
            'in' => self::anyEq($got, $want),
            'not_in' => !self::anyEq($got, $want),
            'contains' => self::str($got) !== '' && str_contains(self::low($got), self::low($want)),
            'starts_with' => self::str($got) !== '' && str_starts_with(self::low($got), self::low($want)),
            'ends_with' => self::str($got) !== '' && str_ends_with(self::low($got), self::low($want)),
            'between' => is_array($want) && count($want) === 2 && self::str($got) >= (string) $want[0] && self::str($got) <= (string) $want[1],
            'gt' => self::str($got) > self::str($want),
            'gte' => self::str($got) >= self::str($want),
            'lt' => self::str($got) < self::str($want),
            'lte' => self::str($got) <= self::str($want),
            'exists' => self::str($got) !== '',
            'is_true' => self::truthy($got),
            'is_false' => !self::truthy($got),
            default => false,
        };
    }

    private static function value(array $ctx, string $field): mixed
    {
        if (str_starts_with($field, 'query.')) {
            $k = substr($field, 6);
            $v = $ctx['query'][$k] ?? '';
            return is_string($v) ? $v : '';
        }
        return $ctx[$field] ?? '';
    }

    private static function eq(mixed $a, mixed $b): bool
    {
        // 值给成数组时按「任一命中」处理，等同于 in；后台配多选时不用切操作符
        if (is_array($b)) {
            return self::anyEq($a, $b);
        }
        if (is_bool($a) || is_bool($b)) {
            return self::truthy($a) === self::truthy($b);
        }
        return self::low($a) === self::low($b);
    }

    private static function anyEq(mixed $got, mixed $want): bool
    {
        if (!is_array($want)) {
            return false;
        }
        foreach ($want as $w) {
            if (self::eq($got, $w)) {
                return true;
            }
        }
        return false;
    }

    private static function truthy(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        $s = self::low($v);
        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }

    private static function str(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_scalar($v)) {
            return (string) $v;
        }
        return '';
    }

    private static function low(mixed $v): string
    {
        return strtolower(self::str($v));
    }
}
