<?php
/**
 * 扩展（插件）命令行：php bin/plugin.php <command>
 *
 *   list                        列出已安装扩展与启用状态
 *   scan                        扫描 extensions/，报告清单/版本问题
 *   enable  <vendor/name>       启用
 *   disable <vendor/name>       停用
 *   install --from=<dir>        从目录安装/覆盖（含 plugin.json）
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Plugins/Hooks.php';
require $root . '/app/Plugins/PluginManifest.php';
require $root . '/app/Plugins/PluginManager.php';
require $root . '/app/Migrator.php';

if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
Env::load($root . '/.env');
$dbPath = Env::dbPath();
if (!str_starts_with($dbPath, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dbPath)) {
    $dbPath = $root . '/' . ltrim($dbPath, './');
}
Db::init($dbPath);
try {
    Db::val('SELECT 1 FROM plugins LIMIT 1');
} catch (Throwable $e) {
    (new Migrator($root, $dbPath))->run();
}

$args = array_slice($argv ?? [], 1);
$cmd = strtolower(trim((string) ($args[0] ?? 'list')));
$pos = array_values(array_filter($args, static fn($a) => !str_starts_with((string) $a, '-')));
$id = (string) ($pos[1] ?? '');
$from = '';
foreach ($args as $a) {
    if (str_starts_with((string) $a, '--from=')) {
        $from = substr((string) $a, 7);
    }
}

$out = static function (string $s): void {
    fwrite(STDOUT, $s . "\n");
};

try {
    switch ($cmd) {
        case 'list':
            $list = PluginManager::scan($root);
            if ($list === []) {
                $out('（没有扩展）把扩展放到 extensions/<vendor>/<name>/ 或 php bin/plugin.php install --from=路径');
                break;
            }
            $out(sprintf('%-28s %-10s %-6s %-6s %s', 'ID', 'VERSION', 'STATE', 'OK', 'HOOKS'));
            foreach ($list as $p) {
                $out(sprintf(
                    '%-28s %-10s %-6s %-6s %s',
                    (string) $p['id'],
                    (string) $p['version'],
                    !empty($p['enabled']) ? 'on' : 'off',
                    !empty($p['ok']) ? 'yes' : 'no',
                    implode(',', (array) ($p['hooks'] ?? []))
                ));
                if (!empty($p['error'])) {
                    $out('  ! ' . (string) $p['error']);
                }
            }
            break;

        case 'scan':
            $bad = 0;
            foreach (PluginManager::scan($root) as $p) {
                if (empty($p['ok'])) {
                    $bad++;
                    $out('BAD  ' . (string) $p['id'] . ' — ' . (string) ($p['error'] ?? ''));
                } else {
                    $out('OK   ' . (string) $p['id'] . ' v' . (string) $p['version']);
                }
            }
            exit($bad === 0 ? 0 : 1);

        case 'enable':
        case 'disable':
            if ($id === '') {
                $out('用法：php bin/plugin.php ' . $cmd . ' <vendor/name>');
                exit(2);
            }
            PluginManager::setEnabled($root, $id, $cmd === 'enable');
            $out(($cmd === 'enable' ? '已启用 ' : '已停用 ') . $id . '（下一次请求生效）');
            break;

        case 'install':
            if ($from === '') {
                $out('用法：php bin/plugin.php install --from=/path/to/plugin-dir');
                exit(2);
            }
            $m = PluginManager::installFrom($root, $from);
            $out('已安装 ' . (string) $m['id'] . ' v' . (string) $m['version'] . ' → extensions/' . (string) $m['id']);
            $out('默认停用；用 php bin/plugin.php enable ' . (string) $m['id'] . ' 启用');
            break;

        default:
            $out('用法：php bin/plugin.php [list|scan|enable|disable|install --from=DIR]');
            exit(2);
    }
} catch (HttpError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
