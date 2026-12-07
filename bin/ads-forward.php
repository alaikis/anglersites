<?php
/**
 * 广告转化事件转发（CLI，供 cron 调用）
 *
 * 用法：
 *   php bin/ads-forward.php [--site <siteId>] [--limit N] [--json]
 *
 *   --site <siteId>  只转发该站点的事件；不传则遍历所有有 pending/failed 事件的站点
 *   --limit N        每站点每次最多转发 N 条（默认 50）
 *   --json           单行 JSON 输出，便于 Agent / 监控解析
 *
 * 说明：
 *   只处理 status IN (pending, failed) 的事件，逐条调用 Ads::forwardAndMark 转发到
 *   Meta Conversions API / GA4 Measurement Protocol。成功标 sent，失败标 failed（下次重试）。
 *   建议低频运行（如每 5 分钟），避免对广告平台接口造成压力。
 *
 * 退出码：0 成功（含无待转发）；1 参数错误；2 部分转发失败。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Ads.php';

Env::load($root . '/.env');
if (is_file($root . '/.env')) {
    // .env 已在 Env::load 内处理
}

$asJson = false;
$siteFilter = '';
$limit = 50;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--json') {
        $asJson = true;
    } elseif (str_starts_with($arg, '--site=')) {
        $siteFilter = substr($arg, 7);
    } elseif ($arg === '--site') {
        // 由下一个参数提供值（简单处理）
        $siteFilter = '__next__';
    } elseif ($siteFilter === '__next__') {
        $siteFilter = $arg;
    } elseif (str_starts_with($arg, '--limit=')) {
        $limit = (int) substr($arg, 8);
    }
}

// 收集待处理站点
if ($siteFilter !== '' && $siteFilter !== '__next__') {
    $siteIds = [$siteFilter];
} else {
    $siteIds = array_map(
        static fn(array $r): string => (string) $r['site_id'],
        Db::all('SELECT DISTINCT site_id FROM ads_events WHERE status IN (?, ?)', ['pending', 'failed'])
    );
}

$total = 0;
$sent = 0;
$failed = 0;
foreach ($siteIds as $siteId) {
    if (!Ads::isEnabled($siteId)) {
        continue; // 站点已关闭跟踪则跳过
    }
    foreach (Ads::pending($siteId, $limit) as $row) {
        $total++;
        [$ok] = Ads::forwardAndMark($row);
        if ($ok) {
            $sent++;
        } else {
            $failed++;
        }
    }
}

if ($asJson) {
    fwrite(STDOUT, json_encode([
        'ok' => true,
        'total' => $total,
        'sent' => $sent,
        'failed' => $failed,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} else {
    fwrite(STDOUT, "转发完成：共 {$total} 条，成功 {$sent}，失败 {$failed}" . PHP_EOL);
}

exit($failed > 0 ? 2 : 0);
