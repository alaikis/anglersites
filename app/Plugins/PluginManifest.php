<?php
declare(strict_types=1);

/**
 * 扩展清单：extensions/<vendor>/<name>/plugin.json
 *
 * {
 *   "vendor": "example",
 *   "name": "hello",
 *   "version": "1.0.0",
 *   "title": "示例扩展",
 *   "description": "演示页面/导航/日志/MCP 四个扩展点",
 *   "author": "Fisher",
 *   "requires": ">=1.3.0",
 *   "main": "plugin.php"
 * }
 *
 * id = <vendor>/<name>；main 必须是扩展目录内的相对路径（不许 .. 跳出）。
 */
final class PluginManifest
{
    public const REQUIRED = ['vendor', 'name', 'version', 'title', 'main'];

    public static function load(string $dir): array
    {
        $file = rtrim($dir, '/\\') . '/plugin.json';
        if (!is_file($file)) {
            throw new HttpError('缺少 plugin.json', 422, 'PLUGIN_MANIFEST_MISSING');
        }
        $raw = (string) file_get_contents($file);
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            throw new HttpError('plugin.json 不是合法 JSON', 422, 'PLUGIN_MANIFEST_INVALID');
        }
        return self::parse($json, $dir);
    }

    public static function parse(array $j, string $dir): array
    {
        foreach (self::REQUIRED as $k) {
            if (!isset($j[$k]) || !is_string($j[$k]) || trim($j[$k]) === '') {
                throw new HttpError('plugin.json 缺少字段：' . $k, 422, 'PLUGIN_MANIFEST_INVALID');
            }
        }
        $vendor = self::slug((string) $j['vendor']);
        $name = self::slug((string) $j['name']);
        if ($vendor === '' || $name === '') {
            throw new HttpError('vendor / name 只允许小写字母、数字与 . _ -（2-40 位）', 422, 'PLUGIN_MANIFEST_INVALID');
        }
        $main = trim((string) $j['main']);
        if ($main === '' || str_contains($main, '..') || str_starts_with($main, '/') || str_contains($main, '\\')) {
            throw new HttpError('main 必须是扩展目录内的相对路径', 422, 'PLUGIN_MANIFEST_INVALID');
        }
        if (!is_file(rtrim($dir, '/\\') . '/' . $main)) {
            throw new HttpError('入口文件不存在：' . $main, 422, 'PLUGIN_MANIFEST_INVALID');
        }
        return [
            'id' => $vendor . '/' . $name,
            'vendor' => $vendor,
            'name' => $name,
            'version' => trim((string) $j['version']),
            'title' => mb_substr(trim((string) $j['title']), 0, 80),
            'description' => mb_substr(trim((string) ($j['description'] ?? '')), 0, 300),
            'author' => mb_substr(trim((string) ($j['author'] ?? '')), 0, 80),
            'requires' => trim((string) ($j['requires'] ?? '')),
            'main' => $main,
            'hooks' => is_array($j['hooks'] ?? null) ? array_values(array_filter(array_map('strval', $j['hooks']))) : [],
            'homepage' => trim((string) ($j['homepage'] ?? '')),
            'dir' => rtrim($dir, '/\\'),
        ];
    }

    /** 只支持 ">=x.y.z" 或空（不限制） */
    public static function satisfies(string $requires, string $appVersion): bool
    {
        $requires = trim($requires);
        if ($requires === '') {
            return true;
        }
        if (!preg_match('/^>=\s*([0-9]+(?:\.[0-9]+){0,2})$/', $requires, $m)) {
            return true;
        }
        return version_compare(self::norm($appVersion), self::norm($m[1]), '>=');
    }

    /** 1.3.036 / 1.3.36 / 1.3 → 三段整数，方便比较 */
    public static function norm(string $v): string
    {
        $parts = array_map(static fn($x) => (int) $x, explode('.', trim($v)));
        $parts = array_pad($parts, 3, 0);
        return implode('.', array_slice($parts, 0, 3));
    }

    private static function slug(string $v): string
    {
        $v = strtolower(trim($v));
        return preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/', $v) ? $v : '';
    }
}
