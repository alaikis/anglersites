<?php
declare(strict_types=1);

/**
 * 扩展生命周期：扫描 / 启用 / 停用 / 安装 / 启动时加载。
 *
 * 目录约定：extensions/<vendor>/<name>/{plugin.json,plugin.php,...}
 * 启用状态落 plugins 表（迁移 39）；启用的扩展在每次请求启动时 require 入口文件，
 * 入口文件里用 Hooks::on() 注册扩展点。
 */
final class PluginManager
{
    private static bool $booted = false;
    /** @var array<string,string> id => 最近一次加载错误 */
    private static array $errors = [];

    public static function appVersion(string $root): string
    {
        $file = rtrim($root, '/\\') . '/VERSION';
        return is_file($file) ? trim((string) file_get_contents($file)) : '0.0.0';
    }

    public static function extensionsDir(string $root): string
    {
        return rtrim($root, '/\\') . '/extensions';
    }

    /**
     * 扫描全部扩展（含未启用的），返回 id => 元信息。
     * 清单坏掉的扩展也会出现在列表里，error 里写原因，方便后台发现。
     */
    public static function scan(string $root): array
    {
        $base = self::extensionsDir($root);
        $out = [];
        $files = glob($base . '/*/*/plugin.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $dir = dirname($file);
            try {
                $m = PluginManifest::load($dir);
                $m['enabled'] = self::isEnabled((string) $m['id']);
                $m['ok'] = PluginManifest::satisfies((string) $m['requires'], self::appVersion($root));
                $m['error'] = $m['ok'] ? (self::$errors[(string) $m['id']] ?? null) : '需要 App ' . $m['requires'];
                $out[(string) $m['id']] = $m;
            } catch (Throwable $e) {
                $vendor = basename(dirname($dir));
                $name = basename($dir);
                $out['invalid:' . $vendor . '/' . $name] = [
                    'id' => $vendor . '/' . $name,
                    'vendor' => $vendor,
                    'name' => $name,
                    'version' => '',
                    'title' => $vendor . '/' . $name . '（清单无效）',
                    'description' => '',
                    'author' => '',
                    'requires' => '',
                    'main' => '',
                    'hooks' => [],
                    'dir' => $dir,
                    'enabled' => false,
                    'ok' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }
        return $out;
    }

    /** 每个请求启动时调用：只 require 已启用且版本满足的扩展入口 */
    public static function boot(string $root): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        try {
            $rows = Db::all('SELECT id FROM plugins WHERE enabled = 1');
        } catch (Throwable $e) {
            return; // 老库还没跑 39 迁移
        }
        if ($rows === []) {
            return;
        }
        $map = self::scan($root);
        foreach ($rows as $r) {
            $id = (string) ($r['id'] ?? '');
            $m = $map[$id] ?? null;
            if ($m === null || empty($m['ok'])) {
                self::markError($id, '扩展缺失或版本不满足');
                continue;
            }
            $main = (string) $m['dir'] . '/' . (string) $m['main'];
            try {
                require_once $main;
            } catch (Throwable $e) {
                self::markError($id, $e->getMessage());
                if (class_exists('Log', false)) {
                    Log::error('plugin_load_failed', ['id' => $id, 'msg' => $e->getMessage()]);
                }
            }
        }
        Hooks::emit('plugins.booted', ['ids' => array_map(static fn($r) => (string) $r['id'], $rows)]);
    }

    public static function isEnabled(string $id): bool
    {
        try {
            return (int) Db::val('SELECT enabled FROM plugins WHERE id = ?', [$id]) === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function setEnabled(string $root, string $id, bool $on): void
    {
        if (!preg_match('#^[a-z0-9][a-z0-9._-]{1,39}/[a-z0-9][a-z0-9._-]{1,39}$#', $id)) {
            throw new HttpError('扩展标识不合法', 422, 'PLUGIN_ID_INVALID');
        }
        $dir = self::dirOf($root, $id);
        if (!is_dir($dir)) {
            throw new HttpError('扩展不存在：' . $id, 404, 'PLUGIN_NOT_FOUND');
        }
        $m = PluginManifest::load($dir);
        if ($on && !PluginManifest::satisfies((string) $m['requires'], self::appVersion($root))) {
            throw new HttpError('版本不满足：需要 App ' . $m['requires'], 422, 'PLUGIN_VERSION');
        }
        $now = Str::now();
        Db::q(
            'INSERT INTO plugins(id, version, enabled, error, installed_at, updated_at) VALUES(?,?,?,?,?,?)
             ON CONFLICT(id) DO UPDATE SET version = excluded.version, enabled = excluded.enabled,
                error = NULL, updated_at = excluded.updated_at',
            [$id, (string) $m['version'], $on ? 1 : 0, null, $now, $now]
        );
    }

    /** 从目录安装/覆盖：复制到 extensions/<vendor>/<name>，保留原有启用状态 */
    public static function installFrom(string $root, string $srcDir): array
    {
        if (!is_dir($srcDir)) {
            throw new HttpError('源目录不存在：' . $srcDir, 422, 'PLUGIN_SOURCE');
        }
        $m = PluginManifest::load($srcDir);
        $dst = self::dirOf($root, (string) $m['id']);
        if (is_dir($dst) && realpath($dst) === realpath($srcDir)) {
            return $m + ['installed' => false];
        }
        self::copyDir($srcDir, $dst);
        $now = Str::now();
        Db::q(
            'INSERT INTO plugins(id, version, enabled, error, installed_at, updated_at) VALUES(?,?,0,NULL,?,?)
             ON CONFLICT(id) DO UPDATE SET version = excluded.version, updated_at = excluded.updated_at',
            [(string) $m['id'], (string) $m['version'], $now, $now]
        );
        return $m + ['installed' => true];
    }

    public static function dirOf(string $root, string $id): string
    {
        [$vendor, $name] = array_pad(explode('/', $id, 2), 2, '');
        return self::extensionsDir($root) . '/' . $vendor . '/' . $name;
    }

    private static function copyDir(string $src, string $dst): void
    {
        if (!is_dir($dst) && !mkdir($dst, 0775, true) && !is_dir($dst)) {
            throw new HttpError('无法创建目录：' . $dst, 500, 'PLUGIN_INSTALL');
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $target = $dst . '/' . $it->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0775, true);
                }
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }

    private static function markError(string $id, string $msg): void
    {
        self::$errors[$id] = $msg;
        try {
            Db::q('UPDATE plugins SET error = ?, updated_at = ? WHERE id = ?', [mb_substr($msg, 0, 500), Str::now(), $id]);
        } catch (Throwable $e) {
            // 记录失败不影响主流程
        }
    }
}
