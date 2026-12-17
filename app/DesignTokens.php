<?php
declare(strict_types=1);

/* ============================================================
 * 全局样式令牌（DesignTokens）
 *
 * 在 Templates::SLOTS 12 个站点主题令牌基础上增量扩展编辑器令牌，
 * 解析优先级：内置默认 < 当前生效主题模板 tokens < 站点 settings.design.tokens
 * < 文档 settings_json.tokens 覆盖；输出受控 :root CSS 变量。
 * 保留原有令牌键名/默认值，旧站点外观不回归。
 * ============================================================ */

final class DesignTokens
{
    /** 新增令牌定义（与 Templates::SLOTS 取并集，不覆盖原有键） */
    private const EXTRA_SLOTS = [
        'space' => ['label' => '区块间距', 'type' => 'range', 'min' => 0, 'max' => 64, 'step' => 1, 'default' => 16, 'unit' => 'px', 'hint' => '容器与区块默认间距'],
        'heading_font_size' => ['label' => '标题字号', 'type' => 'range', 'min' => 20, 'max' => 72, 'step' => 1, 'default' => 36, 'unit' => 'px', 'hint' => '大标题/首屏标题'],
        'small_font_size' => ['label' => '小字字号', 'type' => 'range', 'min' => 10, 'max' => 18, 'step' => 1, 'default' => 13, 'unit' => 'px', 'hint' => '辅助说明/标签'],
        'shadow' => ['label' => '阴影', 'type' => 'choice', 'options' => ['none' => '无', 'soft' => '轻', 'strong' => '强'], 'default' => 'soft', 'hint' => '卡片/浮层阴影'],
    ];

    /** CSS 变量名映射（未列出的沿用令牌键名） */
    private const VAR_ALIASES = [
        'width' => 'wrap',
        'heading_font_size' => 'heading-size',
        'small_font_size' => 'small-size',
    ];

    public const SITE_SETTINGS_KEY = 'design.tokens';

    public static function slots(): array
    {
        return Templates::SLOTS + self::EXTRA_SLOTS;
    }

    public static function defaults(): array
    {
        $out = [];
        foreach (self::slots() as $k => $s) {
            $out[$k] = $s['default'];
        }
        return $out;
    }

    /**
     * 清洗令牌：仅允许注册表键，非法值回落 $base / 默认值，数值越界钳制。
     */
    public static function sanitize(array $in, array $base = []): array
    {
        $slots = self::slots();
        $out = self::defaults();
        if ($base !== []) {
            foreach ($slots as $k => $s) {
                if (array_key_exists($k, $base)) {
                    $out[$k] = self::cleanValue($s, $base[$k], $out[$k]);
                }
            }
        }
        foreach ($in as $k => $v) {
            $k = (string) $k;
            if (!isset($slots[$k])) {
                continue;
            }
            $out[$k] = self::cleanValue($slots[$k], $v, $out[$k]);
        }
        return $out;
    }

    private static function cleanValue(array $slot, mixed $v, mixed $fallback): mixed
    {
        $type = (string) ($slot['type'] ?? 'text');
        switch ($type) {
            case 'color':
                if (is_string($v)) {
                    $v = trim($v);
                    if (preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $v)) {
                        return strtolower($v);
                    }
                }
                return $fallback;
            case 'range':
                if (is_numeric($v)) {
                    $min = (int) ($slot['min'] ?? 0);
                    $max = (int) ($slot['max'] ?? 999);
                    return max($min, min($max, (int) $v));
                }
                return $fallback;
            case 'choice':
                if (is_string($v) && isset($slot['options'][$v])) {
                    return $v;
                }
                return $fallback;
            case 'text':
            default:
                if (!is_scalar($v)) {
                    return $fallback;
                }
                $v = str_replace(['<', '>'], '', (string) $v);
                return mb_substr(trim($v), 0, 80);
        }
    }

    /**
     * 解析站点/文档生效令牌：默认 < 主题模板 tokens < 站点 design.tokens < 文档 tokens。
     */
    public static function resolve(string $siteId, array $docSettings = [], ?array $themeTokens = null): array
    {
        if ($themeTokens === null) {
            try {
                $active = Templates::active($siteId);
                $themeTokens = is_array($active['tokens'] ?? null) ? $active['tokens'] : [];
            } catch (Throwable) {
                $themeTokens = [];
            }
        }
        $resolved = self::sanitize($themeTokens);

        $settings = [];
        try {
            $settings = Settings::all($siteId);
        } catch (Throwable) {
            $settings = [];
        }
        $global = $settings[self::SITE_SETTINGS_KEY] ?? null;
        if (is_string($global) && $global !== '') {
            $decoded = json_decode($global, true);
            $global = is_array($decoded) ? $decoded : null;
        }
        if (is_array($global) && $global !== []) {
            $resolved = self::sanitize($global, $resolved);
        }

        $docTokens = is_array($docSettings['tokens'] ?? null) ? $docSettings['tokens'] : [];
        if ($docTokens !== []) {
            $resolved = self::sanitize($docTokens, $resolved);
        }
        return $resolved;
    }

    /** 受控 CSS 变量输出（全部值来自清洗后的令牌） */
    public static function css(array $tokens): string
    {
        $t = self::sanitize($tokens);
        $parts = [];
        foreach (self::slots() as $key => $slot) {
            if (!array_key_exists($key, $t)) {
                continue;
            }
            $val = $t[$key];
            $var = self::VAR_ALIASES[$key] ?? $key;
            switch ((string) ($slot['type'] ?? 'text')) {
                case 'color':
                    if (is_string($val) && preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $val)) {
                        $parts[] = '--t-' . $var . ':' . strtolower($val);
                    }
                    break;
                case 'range':
                    if (is_numeric($val)) {
                        $unit = (string) ($slot['unit'] ?? '');
                        $parts[] = '--t-' . $var . ':' . (int) $val . $unit;
                    }
                    break;
                case 'choice':
                    if (is_string($val) && isset($slot['options'][$val])) {
                        $parts[] = '--t-' . $var . ':' . $val;
                    }
                    break;
                case 'text':
                default:
                    if (is_string($val)) {
                        $text = str_replace(["\r\n", "\r", "\n"], ' ', $val);
                        $text = str_replace(['\\', "'"], ['\\\\', "\\'"], $text);
                        $parts[] = '--t-' . $var . ":'" . $text . "'";
                    }
                    break;
            }
        }
        if ($parts === []) {
            return '';
        }
        return ':root{' . implode(';', $parts) . '}';
    }
}
