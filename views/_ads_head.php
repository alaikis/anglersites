<?php
/**
 * 广告跟踪加载器（同意门控 + 多账户）。
 * 仅当站点 ads_tracking_enabled 开启时由 site.php 引入。
 * ads_require_consent=true 时：未同意只注册事件队列，同意后才注入各账户像素/gtag 并回放。
 * 输出的所有站点 ID 均经 Str::h 转义（注入到 JS 字符串字面量）。
 *
 * 多账户：$ads['accounts'] 是启用账户列表（meta/ga4/google_ads），逐账户 init/config；
 * 旧单值键（meta_pixel_id 等）保留作为首个账户的回退。
 *
 * @var array $ads   Ads::config() 结果
 * @var array $site
 */
if (empty($ads['enabled'])) {
    return; // 总开关关闭：不输出任何跟踪代码
}
// 归一账户列表：服务端多账户优先，旧单值键兜底
$__accts = [];
if (!empty($ads['accounts']) && is_array($ads['accounts'])) {
    foreach ($ads['accounts'] as $__a) {
        $__p = (string) ($__a['platform'] ?? '');
        $__c = (array) ($__a['config'] ?? []);
        if ($__p === 'meta' && trim((string) ($__c['pixel_id'] ?? '')) !== '') {
            $__accts['meta'][] = ['pixel_id' => (string) $__c['pixel_id']];
        }
        if ($__p === 'ga4' && trim((string) ($__c['ga4_id'] ?? '')) !== '') {
            $__accts['ga4'][] = ['ga4_id' => (string) $__c['ga4_id']];
        }
        if ($__p === 'google_ads' && trim((string) ($__c['customer_id'] ?? '')) !== '') {
            $__accts['google_ads'][] = [
                'customer_id' => (string) $__c['customer_id'],
                'label' => (string) ($__c['conversion_label'] ?? ''),
            ];
        }
    }
}
if ((!isset($__accts['meta']) || $__accts['meta'] === []) && trim((string) ($ads['meta_pixel_id'] ?? '')) !== '') {
    $__accts['meta'][] = ['pixel_id' => (string) $ads['meta_pixel_id']];
}
if ((!isset($__accts['ga4']) || $__accts['ga4'] === []) && trim((string) ($ads['ga4_id'] ?? '')) !== '') {
    $__accts['ga4'][] = ['ga4_id' => (string) $ads['ga4_id']];
}
if ((!isset($__accts['google_ads']) || $__accts['google_ads'] === []) && trim((string) ($ads['google_ads_id'] ?? '')) !== '') {
    $__accts['google_ads'][] = ['customer_id' => (string) $ads['google_ads_id'], 'label' => (string) ($ads['google_ads_label'] ?? '')];
}
// 旧单值键仅当无多账户时保留（避免重复 init 同一像素）
$useLegacy = (isset($__accts['meta']) && $__accts['meta'] === [])
    && (isset($__accts['ga4']) && $__accts['ga4'] === [])
    && (isset($__accts['google_ads']) && $__accts['google_ads'] === []);
$__legacyMeta = $useLegacy ? trim((string) ($ads['meta_pixel_id'] ?? '')) : '';
$__legacyGa4 = $useLegacy ? trim((string) ($ads['ga4_id'] ?? '')) : '';
$__legacyAw = $useLegacy ? trim((string) ($ads['google_ads_id'] ?? '')) : '';
$metaList = array_merge($__accts['meta'] ?? [], $__legacyMeta !== '' ? [['pixel_id' => $__legacyMeta]] : []);
$ga4List = array_merge($__accts['ga4'] ?? [], $__legacyGa4 !== '' ? [['ga4_id' => $__legacyGa4]] : []);
$awList = array_merge($__accts['google_ads'] ?? [], $__legacyAw !== '' ? [['customer_id' => $__legacyAw, 'label' => trim((string) ($ads['google_ads_label'] ?? ''))]] : []);
$cfgJs = [
    'enabled' => !empty($ads['enabled']),
    'requireConsent' => !empty($ads['require_consent']),
    'meta' => $metaList,
    'ga4' => $ga4List,
    'googleAds' => $awList,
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
    return /(?:^|;\s*)ads_consent=(?:granted|1)(?:;|$)/.test(document.cookie);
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
    // Meta 多像素：每个像素各 init 一次
    for (var i = 0; i < CFG.meta.length; i++) {
      var px = CFG.meta[i].pixelId;
      if (!px) { continue; }
      if (!window.fbq) {
        var fbq = function () { fbq.queue.push(arguments); };
        fbq.queue = []; fbq.loaded = true; fbq.version = '2.0'; fbq.push = fbq;
        window.fbq = fbq;
        inject('https://connect.facebook.net/en_US/fbevents.js');
      }
      window.fbq('init', px);
      if (i === 0) { window.fbq('track', 'PageView'); }
    }
    // Google 多账户（GA4 + Google Ads）via gtag
    if (CFG.ga4.length || CFG.googleAds.length) {
      window.dataLayer = window.dataLayer || [];
      window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
      window.gtag('js', new Date());
      inject('https://www.googletagmanager.com/gtag/js?id=' + (CFG.ga4[0] ? CFG.ga4[0].ga4Id : (CFG.googleAds[0] ? CFG.googleAds[0].customerId : '')));
      for (var g = 0; g < CFG.ga4.length; g++) {
        if (CFG.ga4[g].ga4Id) { window.gtag('config', CFG.ga4[g].ga4Id); }
      }
      for (var w = 0; w < CFG.googleAds.length; w++) {
        if (CFG.googleAds[w].customerId) { window.gtag('config', CFG.googleAds[w].customerId); }
      }
    }
  }

  // 触发一条转化：各账户客户端像素 + 第一方收集端点（服务端 CAPI/MP），共用 event_id 去重
  function fire(name, params) {
    params = params || {};
    var eventId = name + '-' + (window.crypto && crypto.randomUUID ? crypto.randomUUID() : Date.now() + '-' + Math.random().toString(36).slice(2));
    if (loaded) {
      for (var i = 0; i < CFG.meta.length; i++) {
        if (CFG.meta[i].pixelId && window.fbq) { window.fbq('track', name, params, { eventID: eventId }); }
      }
      var hasAw = false;
      for (var w = 0; w < CFG.googleAds.length; w++) {
        if (CFG.googleAds[w].customerId && window.gtag) {
          var sendTo = CFG.googleAds[w].customerId + (CFG.googleAds[w].label ? '/' + CFG.googleAds[w].label : '');
          window.gtag('event', 'conversion', { send_to: sendTo, event_id: eventId, value: params.value, currency: params.currency });
          hasAw = true;
        }
      }
      if (!hasAw) {
        for (var g = 0; g < CFG.ga4.length; g++) {
          if (CFG.ga4[g].ga4Id && window.gtag) {
            window.gtag('event', name, Object.assign({}, params, { event_id: eventId }));
          }
        }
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

  function setConsentCookie(val) {
    var d = new Date(); d.setTime(d.getTime() + 180 * 864e5);
    document.cookie = 'ads_consent=' + val + '; expires=' + d.toUTCString() + '; path=/; SameSite=Lax';
  }

  window.Ads = {
    track: function (name, params) {
      if (consented() && loaded) { fire(name, params); }
      else { Q.push([name, params]); }
    },
    // 完整同意状态机：granted（同意并回放）/ denied（拒绝）/ withdrawn（撤回，清 cookie）
    consent: function () {
      setConsentCookie('granted');
      initPixels();
      while (Q.length) { var it = Q.shift(); fire(it[0], it[1]); }
      var b = document.getElementById('ads-consent'); if (b) { b.remove(); }
    },
    decline: function () {
      setConsentCookie('denied');
      var b = document.getElementById('ads-consent'); if (b) { b.remove(); }
    },
    withdraw: function () {
      setConsentCookie('withdrawn');
      // 撤回：停止已加载像素的后续上报（像素保留但不再 track），清回放队列
      Q.length = 0;
      var b = document.getElementById('ads-consent'); if (b) { b.remove(); }
    },
    consented: function () {
      if (!CFG.requireConsent) { return true; }
      return /(?:^|;\s*)ads_consent=granted(?:;|$)/.test(document.cookie);
    },
    _init: initPixels
  };

  if (consented()) { initPixels(); }
})();
</script>
