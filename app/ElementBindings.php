<?php
declare(strict_types=1);

/* ============================================================
 * 组件字段动态绑定（ElementBindings）
 *
 * bindings: {fieldKey: {source, key, args?}}
 * 数据源白名单：entry_field / site_field / term_field / token / template_tag
 * 缺失、空值、非法 source/key 回退组件 data 字面值；结果按字段类型再清洗。
 * loop 内 entry_field 优先读取 loopItem；无条目上下文（header/footer）回退字面值。
 * ============================================================ */

require_once __DIR__ . '/DesignTokens.php';

final class ElementBindings
{
    private const SITE_FIELDS = ['name', 'slug', 'locale', 'id', 'url'];
    private const TERM_FIELDS = ['name', 'slug', 'description', 'id'];

    /**
     * 解析绑定并将结果合并进组件 data（经 Blocks::cleanPayload 按字段类型清洗）。
     * 保留块的 id/type/style/layout/when/responsive/bindings 等字段。
     */
    public static function apply(array $block, array $ctx): array
    {
        $bindings = $block['bindings'] ?? null;
        if (!is_array($bindings) || $bindings === []) {
            return $block;
        }
        $type = (string) ($block['type'] ?? '');
        $def = Blocks::def($type);
        if ($def === null) {
            return $block;
        }
        $allowed = [];
        foreach ($def['fields'] as $f) {
            $allowed[(string) $f['key']] = true;
        }
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        foreach ($bindings as $fieldKey => $binding) {
            $fieldKey = (string) $fieldKey;
            if (!isset($allowed[$fieldKey]) || str_starts_with($fieldKey, '_') || !is_array($binding)) {
                continue;
            }
            $fallback = array_key_exists($fieldKey, $data) ? $data[$fieldKey] : null;
            $value = self::resolveBinding($binding, $ctx, $fallback);
            if ($value !== null) {
                $data[$fieldKey] = $value;
            }
        }
        $cleaned = Blocks::cleanPayload($data, $type);
        unset($cleaned['type']);
        $block['data'] = $cleaned;
        return $block;
    }

    /**
     * 解析单个绑定值；缺失/空值/非法返回 fallback。
     * $ctx 键：site, siteId, ctx, entry, loopItem, term, tokens, locale
     */
    public static function resolveBinding(array $binding, array $ctx, mixed $fallback = null): mixed
    {
        $source = strtolower(trim((string) (is_scalar($binding['source'] ?? null) ? $binding['source'] : '')));
        $key = trim((string) (is_scalar($binding['key'] ?? null) ? $binding['key'] : ''));
        if ($key === '') {
            return $fallback;
        }
        $value = null;

        switch ($source) {
            case 'entry_field':
                if (!self::validEntryKey($key)) {
                    return $fallback;
                }
                $item = (isset($ctx['loopItem']) && is_array($ctx['loopItem']))
                    ? $ctx['loopItem']
                    : (is_array($ctx['entry'] ?? null) ? $ctx['entry'] : null);
                if ($item === null) {
                    return $fallback;
                }
                $data = self::entryData($item);
                if (!array_key_exists($key, $data)) {
                    return $fallback;
                }
                $value = $data[$key];
                break;

            case 'site_field':
                if (!in_array($key, self::SITE_FIELDS, true)) {
                    return $fallback;
                }
                $site = is_array($ctx['site'] ?? null) ? $ctx['site'] : [];
                if ($key === 'url') {
                    $value = trim((string) ($site['url'] ?? ''));
                    $siteId = (string) ($ctx['siteId'] ?? ($site['id'] ?? ''));
                    if ($value === '' && $siteId !== '' && class_exists('Sites')) {
                        try {
                            $value = (string) Sites::baseUrl($siteId);
                        } catch (Throwable) {
                        }
                    }
                } elseif ($key === 'locale') {
                    $value = $site['locale'] ?? ($ctx['locale'] ?? '');
                } else {
                    $value = $site[$key] ?? null;
                }
                break;

            case 'term_field':
                if (!in_array($key, self::TERM_FIELDS, true)) {
                    return $fallback;
                }
                $term = is_array($ctx['term'] ?? null) ? $ctx['term'] : null;
                if ($term === null) {
                    return $fallback;
                }
                $value = $term[$key] ?? null;
                break;

            case 'token':
                if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $key)) {
                    return $fallback;
                }
                $slots = DesignTokens::slots();
                if (!isset($slots[$key])) {
                    return $fallback;
                }
                $tokens = is_array($ctx['tokens'] ?? null) ? $ctx['tokens'] : DesignTokens::defaults();
                $value = $tokens[$key] ?? ($slots[$key]['default'] ?? null);
                break;

            case 'template_tag':
                if (strlen($key) > 100 || !preg_match('/^[a-z][a-z0-9_]*:[^\[\]<>]{1,90}$/i', $key)) {
                    return $fallback;
                }
                $value = self::renderTemplateTag($key, $ctx);
                break;

            default:
                return $fallback;
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $fallback;
        }
        return $value;
    }

    private static function validEntryKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $key) === 1 && !str_starts_with($key, '_');
    }

    private static function entryData(array $entry): array
    {
        if (is_array($entry['data'] ?? null)) {
            return $entry['data'];
        }
        if (is_string($entry['data_json'] ?? null)) {
            $decoded = json_decode($entry['data_json'], true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /** 复用 TemplateTags 展开单个标签表达式（key 形如 field:excerpt limit=80） */
    private static function renderTemplateTag(string $key, array $ctx): ?string
    {
        $site = is_array($ctx['site'] ?? null) ? $ctx['site'] : [];
        $siteId = (string) ($ctx['siteId'] ?? ($site['id'] ?? ''));
        if (!isset($site['id']) && $siteId !== '') {
            $site['id'] = $siteId;
        }
        $conditions = is_array($ctx['ctx'] ?? null)
            ? $ctx['ctx']
            : (is_array($ctx['conditionCtx'] ?? null) ? $ctx['conditionCtx'] : []);
        $entry = (isset($ctx['loopItem']) && is_array($ctx['loopItem']))
            ? $ctx['loopItem']
            : (is_array($ctx['entry'] ?? null) ? $ctx['entry'] : null);
        if ($entry !== null) {
            $entry['data'] = self::entryData($entry);
        }
        $term = is_array($ctx['term'] ?? null) ? $ctx['term'] : null;
        $tokens = is_array($ctx['tokens'] ?? null) ? $ctx['tokens'] : DesignTokens::defaults();
        $locale = (string) ($ctx['locale'] ?? '');
        try {
            return (string) TemplateTags::expand('[[' . $key . ']]', $site, $conditions, $entry, $term, $tokens, $locale);
        } catch (Throwable $e) {
            return null;
        }
    }
}
