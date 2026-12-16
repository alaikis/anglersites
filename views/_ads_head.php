<?php
/**
 * 广告跟踪加载器（同意门控）。
 * 仅当站点 ads_tracking_enabled 开启时由 site.php 引入。
 * ads_require_consent=true 时：未同意只注册事件队列，同意后才注入 Meta Pixel / gtag 并回放。
 * 输出的所有站点 ID 均经 Str::h 转义（注入到 JS 字符串字面量）。
 *
 * @var array $ads   Ads::config() 结果
 * @var array $site
 */
if (empty($ads['enabled'])) {
    return; // 总开关关闭：不输出任何跟踪代码
}
$cfgJs = [
    'enabled' => !empty($ads['enabled']),
    'requireConsent' => !empty($ads['require_consent']),
    'metaPixelId' => (string) ($ads['meta_pixel_id'] ?? ''),
    'ga4Id' => (string) ($ads['ga4_id'] ?? ''),
    'googleAdsId' => (string) ($ads['google_ads_id'] ?? ''),
    'googleAdsLabel' => (string) ($ads['google_ads_label'] ?? ''),
];
$cfgJson = json_encode($cfgJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<script>
(function () {
  'use strict';
  var CFG = <?= $cfgJson ?>;
  var Q = window.AdsQ = window.AdsQ || [];
  var loaded = false;

  function consented() {
    if (!CFG.requireConsent) { return true; }
    return /(?:^|;\s*)ads_consent=1(?:;|$)/.test(document.cookie);
  }

  function inject(src) {
    var s = document.createElement('script');
    s.async = true; s.src = src;
    document.head.appendChild(s);
  }

  function cookie(name) {
    var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : '';
  }

  // Meta 点击标识：优先 _fbc cookie，否则从 fbclid 参数按 Meta 规范格式生成并落 cookie
  function readFbc() {
    var c = cookie('_fbc');
    if (c) { return c; }
    var m = location.search.match(/[?&]fbclid=([^&#]+)/);
    if (!m) { return ''; }
    var val = 'fb.1.' + Date.now() + '.' + decodeURIComponent(m[1]);
    document.cookie = '_fbc=' + val + '; max-age=' + (90 * 86400) + '; path=/; SameSite=Lax';
    return val;
  }

  function initPixels() {
    if (loaded) { return; }
    loaded = true;
    // Meta Pixel
    if (CFG.metaPixelId) {
      if (!window.fbq) {
        var fbq = function () { fbq.queue.push(arguments); };
        fbq.queue = []; fbq.loaded = true; fbq.version = '2.0'; fbq.push = fbq;
        window.fbq = fbq;
        inject('https://connect.facebook.net/en_US/fbevents.js');
      }
      window.fbq('init', CFG.metaPixelId);
      window.fbq('track', 'PageView');
    }
    // Google (GA4 + Google Ads) via gtag
    if (CFG.ga4Id || CFG.googleAdsId) {
      window.dataLayer = window.dataLayer || [];
      window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
      window.gtag('js', new Date());
      inject('https://www.googletagmanager.com/gtag/js?id=' + (CFG.ga4Id || CFG.googleAdsId));
      if (CFG.ga4Id) { window.gtag('config', CFG.ga4Id); }
      if (CFG.googleAdsId) { window.gtag('config', CFG.googleAdsId); }
    }
  }

  // 触发一条转化：客户端像素 + 第一方收集端点（服务端 CAPI/MP），共用 event_id 去重
  function fire(name, params) {
    params = params || {};
    var eventId = name + '-' + (window.crypto && crypto.randomUUID ? crypto.randomUUID() : Date.now() + '-' + Math.random().toString(36).slice(2));
    var siteId = document.body.getAttribute('data-site-id') || '';
    if (loaded) {
      if (window.fbq && CFG.metaPixelId) { window.fbq('track', name, params, { eventID: eventId }); }
      if (window.gtag && CFG.googleAdsId && CFG.googleAdsLabel) {
        window.gtag('event', 'conversion', { send_to: CFG.googleAdsId + '/' + CFG.googleAdsLabel, event_id: eventId, value: params.value, currency: params.currency });
      } else if (window.gtag && CFG.ga4Id) {
        window.gtag('event', name, Object.assign({}, params, { event_id: eventId }));
      }
    }
    try {
      var user = {};
      var fbp = cookie('_fbp');
      if (fbp) { user.fbp = fbp; }
      var fbc = readFbc();
      if (fbc) { user.fbc = fbc; }
      var payload = JSON.stringify({
        event_name: name,
        event_id: eventId,
        params: params,
        client_id: (window.gtag && window.dataLayer) ? undefined : eventId,
        user: user,
        event_source_url: location.href
      });
      var url = '/ads/collect';
      if (navigator.sendBeacon) {
        navigator.sendBeacon(url, new Blob([payload], { type: 'application/json' }));
      } else {
        var x = new XMLHttpRequest();
        x.open('POST', url, true); x.setRequestHeader('Content-Type', 'application/json');
        x.send(payload);
      }
    } catch (e) { /* 收集失败不影响页面 */ }
  }

  window.Ads = {
    track: function (name, params) {
      if (consented() && loaded) { fire(name, params); }
      else { Q.push([name, params]); }
    },
    consent: function () {
      var d = new Date(); d.setTime(d.getTime() + 180 * 864e5);
      document.cookie = 'ads_consent=1; expires=' + d.toUTCString() + '; path=/; SameSite=Lax';
      initPixels();
      while (Q.length) { var it = Q.shift(); fire(it[0], it[1]); }
      var b = document.getElementById('ads-consent'); if (b) { b.remove(); }
    },
    decline: function () {
      var d = new Date(); d.setTime(d.getTime() + 180 * 864e5);
      document.cookie = 'ads_consent=0; expires=' + d.toUTCString() + '; path=/; SameSite=Lax';
      var b = document.getElementById('ads-consent'); if (b) { b.remove(); }
    },
    consented: consented,
    _init: initPixels
  };

  if (consented()) { initPixels(); }
})();
</script>
