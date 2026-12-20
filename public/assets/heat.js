/* ============================================================
 * 页面热点信标（heat.js）：采集点击 / 滚动 / 停留，POST /_c。
 * 无 PII：只有归一化坐标、元素 id/类型、路径；无 IP、无 UA、无用户标识。
 * 依赖 window.__HEAT = { path, entrySlug, designId, device }（由站点模板注入）。
 * ============================================================ */
(function () {
  'use strict';
  if (typeof navigator === 'undefined' || !navigator.sendBeacon) return;

  var cfg = window.__HEAT || {};
  var path = cfg.path || (location.pathname || '/');
  var entrySlug = cfg.entrySlug || '';
  var designId = cfg.designId || '';
  var device = cfg.device || (/Mobi|Android|iPhone/i.test(navigator.userAgent || '') ? 'mobile' : 'desktop');

  var queue = [];
  var timer = null;
  var maxScroll = 0;
  var startedAt = Date.now();
  var dwellFlushed = false;

  // 最近的带 [data-el-id] / [data-blkref] 的元素
  function elOf(x, y) {
    var els = document.elementsFromPoint ? document.elementsFromPoint(x, y) : [document.elementFromPoint(x, y)];
    for (var i = 0; i < els.length; i++) {
      var e = els[i];
      if (!e || e.nodeType !== 1) continue;
      var id = e.getAttribute('data-el-id') || e.getAttribute('data-blkref') || '';
      if (id) {
        return { id: id, type: e.getAttribute('data-node-type') || e.getAttribute('data-blktype') || '' };
      }
    }
    return { id: '', type: '' };
  }

  function flush() {
    timer = null;
    if (!queue.length) return;
    var items = queue;
    queue = [];
    var blob;
    try {
      blob = new Blob([JSON.stringify({ items: items })], { type: 'application/json' });
    } catch (e) { return; }
    navigator.sendBeacon('/_c', blob);
  }

  function push(ev) {
    ev.path = path;
    ev.entry_slug = entrySlug;
    ev.design_id = designId;
    ev.device = device;
    ev.referer = document.referrer || '';
    queue.push(ev);
    if (queue.length >= 20) { flush(); return; }
    if (!timer) { timer = setTimeout(flush, 4000); }
  }

  document.addEventListener('click', function (ev) {
    var vw = document.documentElement.clientWidth || 1;
    var vh = document.documentElement.clientHeight || 1;
    var t = elOf(ev.clientX, ev.clientY);
    push({
      ev_type: 'click',
      el_id: t.id,
      el_type: t.type,
      x: Math.round((ev.clientX / vw) * 1000) / 1000,
      y: Math.round((ev.clientY / vh) * 1000) / 1000
    });
  }, { passive: true });

  document.addEventListener('scroll', function () {
    var h = document.documentElement.scrollHeight - document.documentElement.clientHeight;
    var d = h > 0 ? Math.min(1, (window.scrollY || 0) / h) : 1;
    if (d > maxScroll) {
      maxScroll = d;
      push({ ev_type: 'scroll', el_id: '', el_type: '', scroll_depth: Math.round(d * 1000) / 1000 });
    }
  }, { passive: true });

  function sendDwell() {
    if (dwellFlushed) return;
    dwellFlushed = true;
    push({ ev_type: 'dwell', el_id: '', el_type: '', dwell_ms: Date.now() - startedAt, scroll_depth: Math.round(maxScroll * 1000) / 1000 });
  }

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') { sendDwell(); }
  });
  window.addEventListener('pagehide', sendDwell);
  window.addEventListener('beforeunload', sendDwell);
})();
