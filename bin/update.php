<?php
/**
 * 版本检测 / 自动更新（CLI，供 cron 调用）
 *
 * 用法：
 *   php bin/update.php                仅检查并打印版本状态（默认，只读）
 *   php bin/update.php --check        同上
 *   php bin/update.php --json         以 JSON 输出检查结果，便于监控采集
 *   php bin/update.php --apply        手动安装最新版（人工显式操作，需 --yes 或交互确认）
 *   php bin/update.php --auto         供 cron 使用：仅当 .env 中 UPDATE_AUTO_INSTALL=true 时才安装
 *   php bin/update.php --force        允许安装与当前相同的版本（配合 --apply/--auto）
 *
 * 退出码：0 正常（含「无更新」「自动安装未开启」）；1 执行失败；2 有新版本但本次未安装
 *
 * 安全说明：安装会覆盖程序文件（保留 .env 与 data/），执行前自动备份代码并校验 SHA256，
 *          迁移失败自动回滚代码；数据库结构变更不会自动回退。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Update.php';

Env::load($root . '/.env');

$argvList = $argv ?? [];
$flags = array_values(array_filter(array_slice($argvList, 1), static fn ($a) => str_starts_with((string) $a, '-')));
$has = static fn (string $f): bool => in_array($f, $flags, true);

$asJson = $has('--json');
$apply = $has('--apply');
$auto = $has('--auto');
$force = $has('--force');
$yes = $has('--yes') || $has('-y') || $has('--non-interactive');
// --url / --sha-url：把安装包的下载源指向本地/内网/已签名 zip（写进 UPDATE_ZIP_URL / UPDATE_SHA_URL）
foreach (['--url' => 'UPDATE_ZIP_URL', '--sha-url' => 'UPDATE_SHA_URL'] as $flag => $envKey) {
    $i = array_search($flag, $argvList, true);
    if ($i !== false && isset($argvList[$i + 1])) {
        putenv($envKey . '=' . $argvList[$i + 1]);
    }
}

$say = static function (string $line) use ($asJson): void {
    if (!$asJson) {
        fwrite(STDOUT, $line . PHP_EOL);
    }
};

$say('当前版本：v' . Update::current());

/* ---------- cron 模式：自动安装未开启时只做检查 ---------- */
if ($auto && !Update::autoInstallEnabled()) {
    $info = Update::check(true);
    if (!$info['ok']) {
        $say('检查更新失败：' . (string) ($info['error'] ?? ''));
        echo $asJson ? json_encode(['ok' => false, 'error' => (string) ($info['error'] ?? '')], JSON_UNESCAPED_UNICODE) . PHP_EOL : '';
        exit(1);
    }
    $say('最新版本：v' . (string) $info['latest'] . (!empty($info['update_available']) ? '（有新版本可用）' : '（已是最新）'));
    $say('自动安装：已关闭（默认）。如需启用，请在 .env 设置 UPDATE_AUTO_INSTALL=true 后重跑。');
    if ($asJson) {
        echo json_encode([
            'ok' => true,
            'mode' => 'auto-disabled',
            'current' => $info['current'],
            'latest' => $info['latest'],
            'update_available' => (bool) $info['update_available'],
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
    exit(!empty($info['update_available']) ? 2 : 0);
}

/* ---------- 只检查 ---------- */
if (!$apply && !$auto) {
    $info = Update::check(true);
    if ($asJson) {
        echo json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(!empty($info['ok']) ? 0 : 1);
    }
    if (!$info['ok']) {
        $say('检查更新失败：' . (string) ($info['error'] ?? ''));
        exit(1);
    }
    $say('最新版本：v' . (string) $info['latest'] . '（发布于 ' . (string) ($info['published_at'] ?? '未知') . '）');
    $say(!empty($info['update_available']) ? '状态：有新版本可用' : '状态：已是最新');
    if (!empty($info['notes'])) {
        $say('');
        $say('本次变更：');
        $say((string) $info['notes']);
    }
    $say('');
    $say('安装命令（手动）：php bin/update.php --apply --yes');
    $say('cron 自动安装：需在 .env 设置 UPDATE_AUTO_INSTALL=true，然后 php bin/update.php --auto');
    exit(!empty($info['update_available']) ? 2 : 0);
}

/* ---------- 安装 ---------- */
$info = Update::check(true);
if (!$info['ok']) {
    $say('检查更新失败：' . (string) ($info['error'] ?? ''));
    exit(1);
}
if (empty($info['update_available']) && !$force) {
    $say('当前已是最新版本（v' . (string) $info['current'] . '），无需安装。');
    exit(0);
}

if (!$yes && !$auto) {
    $isTty = function_exists('posix_isatty') ? @posix_isatty(STDIN) : (function_exists('stream_isatty') ? @stream_isatty(STDIN) : false);
    if ($isTty) {
        fwrite(STDOUT, '即将把 v' . (string) $info['current'] . ' 覆盖升级到 v' . (string) $info['latest']
            . '，程序文件会被覆盖（保留 .env 与 data/）。输入 yes 确认：');
        $answer = trim((string) fgets(STDIN));
        if ($answer !== 'yes') {
            $say('已取消。');
            exit(1);
        }
    } else {
        $say('非交互环境需要显式加 --yes 才会执行安装，已退出。');
        exit(1);
    }
}

$say('开始安装 v' . (string) $info['latest'] . ' …');
$result = Update::apply($info, $force);

foreach ((array) ($result['steps'] ?? []) as $i => $step) {
    $say('  [' . ($i + 1) . '] ' . (string) $step);
}

if ($asJson) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    if (!empty($result['migrate'])) {
        $say('');
        $say('迁移输出：');
        $say((string) $result['migrate']);
    }
    $say('');
    $say(($result['ok'] ? '[成功] ' : '[失败] ') . (string) ($result['message'] ?? ''));
    if (!empty($result['backup'])) {
        $say('代码备份：' . (string) $result['backup']);
    }
}

exit($result['ok'] ? 0 : 1);
