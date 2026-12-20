<?php
/**
 * 广告跟踪同意条（合规：未同意不加载像素/gtag；完整状态机：granted/denied/withdrawn/expired）。
 * 仅当站点 ads_tracking_enabled 且 ads_require_consent 且访客尚未作出「有效」选择时输出。
 * 同意/拒绝/撤回由 _ads_head.php 暴露的 window.Ads.consent()/decline()/withdraw() 处理；
 * 过期（180 天）或撤回后 cookie 不再有效 → 重新弹出同意条。
 *
 * @var array $ads   Ads::config() 结果
 * @var array $site
 */
if (empty($ads['enabled']) || empty($ads['require_consent'])) {
    return; // 不要求同意：无同意条
}
// 已作出有效选择（granted 且未过期；denied/withdrawn 视为未决，重新弹条）则不再显示
$__cookie = (string) ($_SERVER['HTTP_COOKIE'] ?? '');
if (preg_match('/(?:^|;\s*)ads_consent=granted(?:;|$)/', $__cookie)) {
    // 服务端状态机（Consent::state）会处理过期；cookie 有 granted 先放行，服务端 collect 仍会二次门禁
    return;
}
// 文案随站点语言
$loc = strtolower((string) ($site['locale'] ?? 'zh-CN'));
$isJa = str_starts_with($loc, 'ja');
$isEn = str_starts_with($loc, 'en');
$msg = $isJa ? 'このサイトは体験向上と広告効果測定のため Cookie を使用します。'
    : ($isEn ? 'This site uses cookies to improve your experience and measure ad performance.'
            : '本站使用 Cookie 以改善体验并衡量广告效果。');
$accept = $isJa ? '同意' : ($isEn ? 'Accept' : '同意');
$decline = $isJa ? '拒否' : ($isEn ? 'Decline' : '拒绝');
$withdraw = $isJa ? '撤回' : ($isEn ? 'Withdraw' : '撤回');
?>
<div id="ads-consent" role="dialog" aria-live="polite"
     style="position:fixed;left:0;right:0;bottom:0;z-index:9999;background:#111827;color:#f9fafb;
            padding:12px 16px;font:14px/1.5 -apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;
            display:flex;gap:12px;align-items:center;justify-content:center;flex-wrap:wrap">
  <span><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></span>
  <span style="display:flex;gap:8px">
    <button type="button" id="ads-consent-accept"
            style="background:#cc0000;color:#fff;border:0;border-radius:8px;padding:7px 16px;font-weight:600;cursor:pointer">
      <?= htmlspecialchars($accept, ENT_QUOTES, 'UTF-8') ?>
    </button>
    <button type="button" id="ads-consent-decline"
            style="background:transparent;color:#d1d5db;border:1px solid #4b5563;border-radius:8px;padding:7px 16px;cursor:pointer">
      <?= htmlspecialchars($decline, ENT_QUOTES, 'UTF-8') ?>
    </button>
    <button type="button" id="ads-consent-withdraw"
            style="background:transparent;color:#9ca3af;border:1px solid #374151;border-radius:8px;padding:7px 16px;cursor:pointer"
            title="撤销此前已作出的同意">
      <?= htmlspecialchars($withdraw, ENT_QUOTES, 'UTF-8') ?>
    </button>
  </span>
</div>
<script>
(function () {
  function bind(id, fn) {
    var el = document.getElementById(id);
    if (el) { el.addEventListener('click', fn); }
  }
  bind('ads-consent-accept', function () { if (window.Ads) { window.Ads.consent(); } });
  bind('ads-consent-decline', function () { if (window.Ads) { window.Ads.decline(); } });
  bind('ads-consent-withdraw', function () { if (window.Ads) { window.Ads.withdraw(); } });
})();
</script>
