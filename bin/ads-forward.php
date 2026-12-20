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
 *   令牌过期告警（Meta）：
 *   处理完 pending 事件后，扫描该站点 Meta 账户令牌有效期（ads_meta_token_expires_at）：
 *   已过期或 7 天内到期时写一条 audit_logs 记录（ads.meta.token.expired / expiring），
 *   供管理员在审计流水中获知。不自动刷新令牌——需人工重新走一键接入（MCP meta_oauth_start
 *   或后台 /admin/s/{site}/ads/meta/oauth/start）。告警按「站点 + 状态」去重：同一状态
 *   只记一次（用 settings 标记 ads_meta_token_alert_{expired|expiring} 记录上次告警的
 *   到期时间戳；到期时间未变则不重复记），避免每次 cron 刷屏。
 *
 * 退出码：0 成功（含无待转发）；1 参数错误；2 部分转发失败。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/Support.php';
require $root . '/app/Repo.php';
require $root . '/app/Ads.php';
require $root . '/app/AdsMeta.php';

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

/* ----------------------------------------------------------------
 * 令牌过期告警（Meta）：处理完 pending 事件后，扫描每个站点 Meta
 * 账户令牌有效期。已过期 / 7 天内到期时写 audit_logs 记录，供管理
 * 员获知。不自动刷新（需人工重新走一键接入）。
 *
 * 去重：用 settings 键 ads_meta_token_alert_{expired|expiring} 记录上
 * 次告警时读到的「到期 ISO 时间戳」；同一到期时间戳只告警一次，避免
 * cron 每次刷屏。到期时间戳变化（重新接入）则重新告警。
 * ---------------------------------------------------------------- */
$alerts = ['expired' => 0, 'expiring' => 0, 'skipped' => 0];
foreach ($siteIds as $siteId) {
    // 站点完全未接 Meta（无 token 过期时间 + 无 meta 账户）则跳过
    $ts = AdsMeta::tokenState($siteId);
    $scan = AdsMeta::scanTokenExpiry($siteId);
    $hasMetaAccounts = !empty($scan['expired']) || !empty($scan['expiring']);
    if ($ts['expires_at'] === '' && !$hasMetaAccounts) {
        $alerts['skipped']++;
        continue;
    }

    $stateKey = $ts['expired'] ? 'ads_meta_token_alert_expired' : 'ads_meta_token_alert_expiring';
    // 仅在有告警条件时检查（expired 或 expiring），否则清理旧标记并跳过
    $condition = $ts['expired'] ? 'expired' : ($ts['soon'] ? 'expiring' : null);
    if ($condition === null) {
        // 无告警条件：清掉旧标记（若有），避免下次重新触发
        $old = (string) (Settings::all($siteId)[$stateKey] ?? '');
        if ($old !== '' || (string) (Settings::all($siteId)['ads_meta_token_alert_expired'] ?? '') !== ''
            || (string) (Settings::all($siteId)['ads_meta_token_alert_expiring'] ?? '') !== '') {
            Settings::set($siteId, 'ads_meta_token_alert_expired', '');
            Settings::set($siteId, 'ads_meta_token_alert_expiring', '');
        }
        $alerts['skipped']++;
        continue;
    }

    // 去重：上次记录的到期时间戳与当前一致 → 已告警过，跳过
    $prevAlert = trim((string) (Settings::all($siteId)[$stateKey] ?? ''));
    if ($prevAlert !== '' && $prevAlert === $ts['expires_at']) {
        $alerts['skipped']++;
        continue;
    }

    $action = $ts['expired'] ? 'ads.meta.token.expired' : 'ads.meta.token.expiring';
    $diff = [
        'expires_at' => $ts['expires_at'],
        'days_left' => $ts['days_left'],
        'accounts' => $scan['expired'] + $scan['expiring'],
    ];
    Audit::log($action, $siteId, 'settings', $stateKey, $diff);
    Settings::set($siteId, $stateKey, $ts['expires_at']);
    // 清理另一种状态的旧标记
    Settings::set($siteId, $ts['expired'] ? 'ads_meta_token_alert_expiring' : 'ads_meta_token_alert_expired', '');
    $alerts[$condition]++;
}

if ($asJson) {
    fwrite(STDOUT, json_encode([
        'ok' => true,
        'total' => $total,
        'sent' => $sent,
        'failed' => $failed,
        'token_alerts' => $alerts,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} else {
    fwrite(STDOUT, "转发完成：共 {$total} 条，成功 {$sent}，失败 {$failed}" . PHP_EOL);
    $alertMsg = "令牌告警：过期 " . $alerts['expired'] . "，临期 " . $alerts['expiring'] . "，跳过 " . $alerts['skipped'];
    if ($alerts['expired'] > 0 || $alerts['expiring'] > 0) {
        fwrite(STDOUT, $alertMsg . PHP_EOL);
    }
}

exit($failed > 0 ? 2 : 0);
