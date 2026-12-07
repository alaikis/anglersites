<?php
/**
 * 广告跟踪同意条（合规：未同意不加载像素/gtag）。
 * 仅当站点 ads_tracking_enabled 且 ads_require_consent 且访客尚未作出选择时输出。
 * 同意/拒绝由 _ads_head.php 暴露的 window.Ads.consent()/decline() 处理。
 *
 * @var array $ads   Ads::config() 结果
 * @var array $site
 */
if (empty($ads['enabled']) || empty($ads['require_consent'])) {
    return; // 不要求同意：无同意条
}
// 已作出选择（cookie 存在）则不再显示
if (preg_match('/(?:^|;\s*)ads_consent=(?:1|0)(?:;|$)/', (string) ($_SERVER['HTTP_COOKIE'] ?? ''))) {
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
})();
</script>
