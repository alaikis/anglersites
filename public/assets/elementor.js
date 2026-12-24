/* ============================================================
 * Elementor 统一编辑器（Native JS，无构建链）
 * Task 9 核心：state/history/undo-redo/save/409 冲突/画布片段刷新
 * Task 10 扩展：面板/拖拽/导航器/检查器/模板/令牌/预览/变体/AI
 * ============================================================ */
(function () {
  'use strict';

  var cfg = window.__ELEMENTOR || {};
  var MAX_HISTORY = Number(cfg.limits && cfg.limits.history) || 50;
  var RENDER_DEBOUNCE = 250;
  var COALESCE_MS = 700;

  function clone(v) {
    try { return JSON.parse(JSON.stringify(v === undefined ? null : v)); } catch (e) { return v; }
  }

  function normalizeDoc(doc) {
    if (!doc || typeof doc !== 'object') return { version: 2, sections: [] };
    if (Array.isArray(doc)) {
      return {
        version: 2,
        sections: [{ id: 'sec_' + randHex(6), settings: {}, columns: [{ id: 'col_' + randHex(6), width: 1, blocks: doc }] }]
      };
    }
    var out = clone(doc) || {};
    if (!out.version) out.version = 2;
    if (!Array.isArray(out.sections)) out.sections = [];
    return out;
  }

  function randHex(n) {
    var s = '';
    for (var i = 0; i < n; i++) s += Math.floor(Math.random() * 16).toString(16);
    return s;
  }

  function newId(prefix) {
    return (prefix || 'el') + '_' + randHex(12);
  }

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function escAttr(v) { return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
  function escHtml(v) { return escAttr(v).replace(/'/g, '&#39;'); }
  function cssEscape(v) { return String(v || '').replace(/[^A-Za-z0-9_\-]/g, ''); }

  var state = {
    mode: cfg.mode || 'page_design',
    entity: cfg.entity || {},
    doc: normalizeDoc(cfg.doc),
    settings: (cfg.settings && typeof cfg.settings === 'object') ? clone(cfg.settings) : {},
    tokens: (cfg.tokens && typeof cfg.tokens === 'object') ? clone(cfg.tokens) : {},
    rev: Number(cfg.rev) || 0,
    selection: null,
    selectedId: null,
    selectedType: null,
    device: 'desktop',
    zoom: 1,
    dirty: false,
    status: 'saved',
    history: [],
    redoStack: [],
    panelTab: 'content',
    leftTab: 'widgets',
    tokenScope: 'site',
    collapsed: {},
    diagnostics: [],
    config: null,
    lastCoalesceKey: null,
    lastCoalesceAt: 0,
    _drop: null
  };

  var savedSnapshot = { doc: clone(state.doc), settings: clone(state.settings) };
  var saving = false;
  var renderTimer = null;
  var renderSeq = 0;
  var conflictRev = null;

  function currentSnapshot() {
    return {
      doc: clone(state.doc),
      settings: clone(state.settings),
      selection: state.selection ? clone(state.selection) : null
    };
  }

  function restoreSnapshot(snap) {
    if (!snap) return;
    state.doc = clone(snap.doc);
    state.settings = clone(snap.settings);
    state.selection = snap.selection ? clone(snap.selection) : null;
    state.selectedId = state.selection ? state.selection.id : null;
    state.selectedType = state.selection ? state.selection.type : null;
  }

  function setStatus(text, kind) {
    state.status = kind || 'saved';
    var node = document.getElementById('el-status');
    if (node) {
      node.textContent = text;
      node.className = 'el-status el-status--' + (kind || 'saved');
    }
  }

  function toast(message, kind) {
    setStatus(String(message || ''), kind === 'error' ? 'error' : (kind === 'success' ? 'saved' : state.status));
    if (kind === 'error' && window.console && console.warn) console.warn('[Elementor]', message);
  }

  function renderStatus() {
    setStatus(state.dirty ? '未保存修改' : '已保存', state.dirty ? 'dirty' : 'saved');
    updateTopbar();
  }

  function updateTopbar() {
    var undoBtn = $('[data-el-action="undo"]');
    var redoBtn = $('[data-el-action="redo"]');
    if (undoBtn) undoBtn.disabled = state.history.length === 0;
    if (redoBtn) redoBtn.disabled = state.redoStack.length === 0;
    $all('[data-el-action^="device-"]').forEach(function (btn) {
      btn.classList.toggle('is-active', btn.getAttribute('data-device') === state.device);
    });
    var surface = document.getElementById('el-canvas-surface');
    if (surface) {
      surface.setAttribute('data-device', state.device);
      surface.setAttribute('data-zoom', String(state.zoom));
    }
    var app = document.getElementById('el-app');
    if (app) app.setAttribute('data-device', state.device);
    var saveBtn = $('[data-el-action="save"]');
    if (saveBtn) saveBtn.disabled = !!saving;
    renderHistoryList();
  }

  function pushHistory(coalesceKey) {
    var now = Date.now();
    if (coalesceKey && state.lastCoalesceKey === coalesceKey && (now - state.lastCoalesceAt) < COALESCE_MS) {
      state.lastCoalesceAt = now;
      return;
    }
    state.history.push(currentSnapshot());
    if (state.history.length > MAX_HISTORY) state.history.shift();
    state.redoStack = [];
    state.lastCoalesceKey = coalesceKey || null;
    state.lastCoalesceAt = now;
  }

  function mutate(mutator, coalesceKey) {
    pushHistory(coalesceKey);
    mutator(state.doc, state.settings);
    state.dirty = true;
    renderStatus();
    scheduleCanvasRefresh(false);
  }

  function undo() {
    if (state.history.length === 0) return;
    state.redoStack.push(currentSnapshot());
    if (state.redoStack.length > MAX_HISTORY) state.redoStack.shift();
    restoreSnapshot(state.history.pop());
    state.dirty = true;
    state.lastCoalesceKey = null;
    renderStatus();
    scheduleCanvasRefresh(true);
  }

  function redo() {
    if (state.redoStack.length === 0) return;
    state.history.push(currentSnapshot());
    if (state.history.length > MAX_HISTORY) state.history.shift();
    restoreSnapshot(state.redoStack.pop());
    state.dirty = true;
    state.lastCoalesceKey = null;
    renderStatus();
    scheduleCanvasRefresh(true);
  }

  function markClean() {
    state.dirty = false;
    savedSnapshot = { doc: clone(state.doc), settings: clone(state.settings) };
    setStatus('已保存', 'saved');
    updateTopbar();
  }

  function apiPost(url, payload, opts) {
    opts = opts || {};
    var headers = {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-Elementor': '1',
      'X-CSRF-Token': cfg.csrf || ''
    };
    var body = Object.assign({ _csrf: cfg.csrf || '' }, payload || {});
    return fetch(url, {
      method: opts.method || 'POST',
      credentials: 'same-origin',
      keepalive: !!opts.keepalive,
      headers: headers,
      body: JSON.stringify(body)
    }).then(function (res) {
      return res.text().then(function (txt) {
        var data = {};
        try { data = JSON.parse(txt || '{}'); } catch (e) { data = { ok: false, error: '响应解析失败' }; }
        if (typeof data !== 'object' || data === null) data = { ok: false, error: '响应解析失败' };
        return { status: res.status, ok: res.ok && data.ok !== false, data: data };
      });
    });
  }

  function apiGet(url) {
    return fetch(url, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'X-Elementor': '1' }
    }).then(function (res) {
      return res.text().then(function (txt) {
        var data = {};
        try { data = JSON.parse(txt || '{}'); } catch (e) { data = { ok: false, error: '响应解析失败' }; }
        return { status: res.status, ok: res.ok && data.ok !== false, data: data };
      });
    });
  }

  function showConflict(message, serverRev) {
    conflictRev = typeof serverRev === 'number' ? serverRev : null;
    var modal = document.getElementById('el-conflict-modal');
    var txt = document.getElementById('el-conflict-message');
    if (txt) {
      txt.textContent = (message || '版本冲突，请刷新后重试。') + (conflictRev !== null ? '（服务器版本 rev=' + conflictRev + '）' : '');
    }
    if (modal) modal.hidden = false;
    setStatus('版本冲突', 'conflict');
  }

  function closeConflict() {
    var modal = document.getElementById('el-conflict-modal');
    if (modal) modal.hidden = true;
  }

  function discardLocalConflict() {
    restoreSnapshot(savedSnapshot);
    state.dirty = false;
    closeConflict();
    setStatus('已放弃本地修改', 'saved');
    updateTopbar();
    scheduleCanvasRefresh(true);
  }

  function save(opts) {
    opts = opts || {};
    if (saving) return Promise.resolve({ ok: false, error: '正在保存' });
    if (!cfg.saveUrl) {
      toast('未配置保存地址', 'error');
      return Promise.resolve({ ok: false, error: 'missing saveUrl' });
    }
    saving = true;
    setStatus('保存中…', 'saving');
    updateTopbar();
    var metaInfo = collectTemplateMeta();
    if (metaInfo && metaInfo.ok === false) {
      saving = false;
      toast(metaInfo.error || '模板属性不合法', 'error');
      updateTopbar();
      return Promise.resolve({ ok: false, error: metaInfo.error || '模板属性不合法' });
    }
    var payload = {
      doc: state.doc,
      settings: state.settings,
      tokens: state.tokens,
      _rev: state.rev,
      _csrf: cfg.csrf || ''
    };
    if (metaInfo && metaInfo.meta) payload = Object.assign(payload, metaInfo.meta);
    return apiPost(cfg.saveUrl, payload, { keepalive: !!opts.keepalive }).then(function (res) {
      saving = false;
      var d = res.data || {};
      if (res.status === 409 || (d.ok === false && (d.code === 'REV_CONFLICT' || typeof d.rev === 'number'))) {
        showConflict(d.error || d.message || '版本冲突，请刷新后重试', d.rev);
        updateTopbar();
        return { ok: false, conflict: true, status: 409, data: d };
      }
      if (!res.ok || d.ok === false) {
        var msg = d.error || d.message || '保存失败';
        toast(msg, 'error');
        updateTopbar();
        return { ok: false, error: msg, status: res.status, data: d };
      }
      state.rev = typeof d.rev !== 'undefined' ? Number(d.rev) : state.rev + 1;
      markClean();
      if (!opts.silent) toast('已保存', 'success');
      emitChange();
      if (d.redirect) {
        window.location.href = String(d.redirect);
        return { ok: true, rev: state.rev, data: d };
      }
      return { ok: true, rev: state.rev, data: d };
    }).catch(function (err) {
      saving = false;
      toast('保存失败：' + (err && err.message ? err.message : '网络错误'), 'error');
      updateTopbar();
      return { ok: false, error: 'network' };
    });
  }

  function scheduleCanvasRefresh(immediate) {
    if (renderTimer) clearTimeout(renderTimer);
    renderTimer = setTimeout(function () { renderTimer = null; refreshCanvas(); }, immediate ? 0 : RENDER_DEBOUNCE);
  }

  function refreshCanvas() {
    var url = cfg.renderUrl;
    if (!url || state.mode === 'site_theme') return Promise.resolve();
    var seq = ++renderSeq;
    var payload = {
      mode: state.mode,
      doc: state.doc,
      settings: state.settings,
      tokens: state.tokens,
      context: cfg.context || {},
      _csrf: cfg.csrf || ''
    };
    return apiPost(url, payload).then(function (res) {
      if (seq !== renderSeq) return;
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        toast(d.error || d.message || '画布渲染失败', 'error');
        return;
      }
      var surface = document.getElementById('el-canvas-surface');
      if (surface && typeof d.html === 'string') {
        surface.innerHTML = d.html;
        state.diagnostics = Array.isArray(d.diagnostics) ? d.diagnostics : [];
        decorateCanvas();
        autoSizeFreeLayout();
        highlightSelection();
        renderStructurePanel();
        updateNodeToolbar();
      }
    }).catch(function () {
      if (seq === renderSeq) toast('画布渲染失败', 'error');
    });
  }

  function autoSizeFreeLayout() {
    // 自由布局块 h=0（auto 高度）时，服务端只能给固定下限，长内容会溢出容器、
    // 与后续块重叠。这里在画布刷新后实测每个 free 容器里 absolute 块的真实底部，
    // 回写容器 min-height，让画布与前台一致地完整包住内容。
    var surface = document.getElementById('el-canvas-surface');
    if (!surface) return;
    $all('.blk-doc--free, .el-container, .el-template-ref, .el-loop', surface).forEach(function (doc) {
      if (!doc.querySelector('.blk-wrap, .el-template-ref, .el-loop')) return;
      var maxBottom = 0;
      $all('.blk-wrap[style*="position:absolute"], .el-template-ref[style*="position:absolute"], .el-loop[style*="position:absolute"], .el-container[style*="position:absolute"]', doc).forEach(function (blk) {
        var top = parseInt((blk.style.top || '0').replace('px', ''), 10);
        var h = parseInt((blk.style.height || '0').replace('px', ''), 10);
        if (!h) {
          var r = blk.getBoundingClientRect();
          var dr = doc.getBoundingClientRect();
          if (dr.width > 0) h = Math.round(r.height * (1200 / dr.width));
        }
        var bottom = (isNaN(top) ? 0 : top) + h + 24;
        if (bottom > maxBottom) maxBottom = bottom;
      });
      if (maxBottom > 0) {
        var cur = parseInt(doc.style.minHeight || '0', 10);
        if (maxBottom > cur) doc.style.minHeight = maxBottom + 'px';
      }
    });
  }

  function decorateCanvas() {
    var surface = document.getElementById('el-canvas-surface');
    if (!surface) return;
    $all('[data-el-id], [data-blkref]', surface).forEach(function (node) {
      node.classList.add('el-node');
      // 内容块（HTML/组件）禁用原生拖拽，避免抢走文字双击、图片点击与文本选择；
      // 需要移动时用浮动工具条上的上移/下移按钮或导航器。
      var isContentBlock = node.hasAttribute('data-blkref') || node.classList.contains('blk-wrap');
      node.setAttribute('draggable', isContentBlock ? 'false' : 'true');
      var id = node.getAttribute('data-el-id') || node.getAttribute('data-blkref');
      if (id) node.setAttribute('data-el-select', id);
    });
    $all('img, video, source, audio, a', surface).forEach(function (el) {
      el.setAttribute('draggable', 'false');
    });
    if (typeof hideMediaHover === 'function') hideMediaHover();
    $all('.el-canvas-empty', surface).forEach(function (n) { n.remove(); });
  }

  function highlightSelection() {
    var surface = document.getElementById('el-canvas-surface');
    if (!surface) return;
    $all('.is-selected', surface).forEach(function (n) { n.classList.remove('is-selected'); });
    if (!state.selection) return;
    var target = findNodeElement(state.selection.id);
    if (target) target.classList.add('is-selected');
  }

  function findNodeElement(id) {
    if (!id) return null;
    var surface = document.getElementById('el-canvas-surface');
    if (!surface) return null;
    var safe = cssEscape(id);
    return surface.querySelector('[data-el-id="' + safe + '"]') || surface.querySelector('[data-blkref="' + safe + '"]');
  }

  function selectNode(id, type) {
    if (!id) {
      clearSelection();
      return;
    }
    state.selectedId = id;
    state.selectedType = type || null;
    state.selection = { id: id, type: type || null };
    highlightSelection();
    updateNodeToolbar();
    renderInspector();
  }

  function clearSelection() {
    state.selection = null;
    state.selectedId = null;
    state.selectedType = null;
    highlightSelection();
    updateNodeToolbar();
    renderInspector();
  }

  function applyDevice(device) {
    if (['desktop', 'tablet', 'mobile'].indexOf(device) === -1) return;
    state.device = device;
    updateTopbar();
    renderInspector();
  }

  function setZoom(next) {
    var z = Math.max(0.25, Math.min(2, Math.round(next * 100) / 100));
    state.zoom = z;
    var surface = document.getElementById('el-canvas-surface');
    if (surface) {
      surface.style.transformOrigin = 'top center';
      surface.style.transform = z === 1 ? '' : 'scale(' + z + ')';
      surface.setAttribute('data-zoom', String(z));
    }
    var label = document.getElementById('el-zoom-label');
    if (label) label.textContent = Math.round(z * 100) + '%';
  }

  function toggleFullscreen() {
    var app = document.getElementById('el-app');
    if (!app) return;
    app.classList.toggle('is-fullscreen');
    document.documentElement.classList.toggle('el-fullscreen-active', app.classList.contains('is-fullscreen'));
    updateTopbar();
  }

  function openPreview() {
    var box = document.getElementById('el-fp');
    var frame = document.getElementById('el-fp-frame');
    if (!box || !frame) return;
    var url = cfg.previewUrl || (cfg.previewUrls && (cfg.previewUrls[state.device] || cfg.previewUrls.desktop)) || '';
    if (url) frame.src = url;
    box.hidden = false;
  }

  function closePreview() {
    var box = document.getElementById('el-fp');
    if (box) box.hidden = true;
  }

  function openSaveTemplateModal() {
    var modal = document.getElementById('el-save-template-modal');
    if (!modal) return;
    var nameInput = document.getElementById('el-tpl-name');
    if (nameInput && !nameInput.value) nameInput.value = (cfg.title || '未命名模板') + ' 副本';
    var scope = document.getElementById('el-tpl-scope');
    if (scope) scope.value = state.selection ? 'selection' : 'doc';
    modal.hidden = false;
  }

  function closeSaveTemplateModal() {
    var modal = document.getElementById('el-save-template-modal');
    if (modal) modal.hidden = true;
  }

  function renderHistoryList() {
    var box = document.getElementById('el-history-list');
    if (!box) return;
    if (state.history.length === 0) {
      box.innerHTML = '<div class="el-placeholder">暂无本地撤销记录</div>';
      return;
    }
    box.innerHTML = state.history.map(function (snap, idx) {
      return '<button type="button" class="el-history-item" data-history-index="' + idx + '">历史快照 #' + (idx + 1) + '</button>';
    }).join('');
  }

  /* ---------------- 组件图标库（Wix 式图标磁贴 + 悬浮文字提示） ---------------- */
  var WIDGET_ICON_PATHS = {
    hero: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 9h8M7 12h5"/><rect x="15.5" y="9" width="3.5" height="6" rx="1"/>',
    heading: '<path d="M5 4v16M11 4v16M5 12h6"/><path d="M15 7h5M15 12h5M15 17h3"/>',
    text: '<path d="M4 6h16M4 10h16M4 14h12M4 18h8"/>',
    rich: '<path d="M6 4h6a4 4 0 0 1 0 8H6zM6 12h7a4 4 0 0 1 0 8H6z"/>',
    image: '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="M21 16l-5-5-7 9"/>',
    gallery: '<rect x="3" y="5" width="13" height="12" rx="2"/><path d="M8 3h11a2 2 0 0 1 2 2v12"/><path d="M3 14l4-3 4 4"/>',
    video: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M10 9l5 3-5 3z"/>',
    quote: '<path d="M9 7H5v5h4v2a3 3 0 0 1-3 3M19 7h-4v5h4v2a3 3 0 0 1-3 3"/>',
    list: '<path d="M9 6h11M9 12h11M9 18h11"/><circle cx="4.5" cy="6" r="1"/><circle cx="4.5" cy="12" r="1"/><circle cx="4.5" cy="18" r="1"/>',
    table: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M3 15h18M9 4v16M15 4v16"/>',
    cards: '<rect x="3" y="6" width="5" height="12" rx="1.5"/><rect x="9.5" y="4" width="5" height="16" rx="1.5"/><rect x="16" y="6" width="5" height="12" rx="1.5"/>',
    cta: '<rect x="3" y="6" width="18" height="12" rx="3"/><path d="M8 12h7M12.5 9.5L15 12l-2.5 2.5"/>',
    faq: '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 4 2c-.9.6-1.5 1.1-1.5 2M12 17h.01"/>',
    notice: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
    divider: '<path d="M3 12h18"/><path d="M7 8h10M7 16h10" opacity=".35"/>',
    html: '<path d="M9 8l-4 4 4 4M15 8l4 4-4 4M13 5l-2 14"/>',
    button: '<rect x="4" y="7" width="16" height="10" rx="5"/><path d="M9 12h6"/>',
    spacer: '<path d="M12 3v18M8 6l4-3 4 3M8 18l4 3 4-3"/><path d="M4 12h4M16 12h4" opacity=".4"/>',
    icon: '<path d="M12 3l2.7 5.5 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1L3.2 9.4l6.1-.9z"/>',
    image_box: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 13l4-3 4 4 3-2.5 7 5.5"/><path d="M7 8h4"/>',
    icon_box: '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8" cy="9.5" r="2"/><path d="M13 9h5M13 13h5M6 16h12"/>',
    icon_list: '<path d="M8 6l1.5 1.5L12 4.5M8 12l1.5 1.5L12 10.5M8 18l1.5 1.5L12 16.5M14 6h6M14 12h6M14 18h6"/>',
    star_rating: '<path d="M12 3l2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3 6.4 20.2l1.1-6.2L3 9.6l6.2-.9z"/>',
    text_path: '<path d="M4 18c4-12 12-12 16 0"/><path d="M4 6h16"/>',
    menu_anchor: '<circle cx="12" cy="5" r="2"/><path d="M12 7v13M8 12h8M5 16a7 7 0 0 0 14 0"/>',
    progress: '<rect x="3" y="9" width="18" height="6" rx="3"/><rect x="5.5" y="11" width="9" height="2" rx="1" fill="currentColor" stroke="none"/>',
    counter: '<path d="M7 4L5 20M16 4l-2 16M4 9h16M3 15h16"/>',
    accordion: '<rect x="3" y="4" width="18" height="4" rx="1.5"/><rect x="3" y="10" width="18" height="4" rx="1.5"/><rect x="3" y="16" width="18" height="4" rx="1.5"/>',
    toggle: '<rect x="3" y="7" width="18" height="10" rx="5"/><circle cx="15" cy="12" r="3"/>',
    tabs: '<path d="M4 19V7h6l2 2h8v10a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z"/><path d="M4 7V5h6"/>',
    table_of_contents: '<path d="M8 6h12M8 10h9M8 14h11M8 18h7"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="10" r="1"/><circle cx="4" cy="14" r="1"/><circle cx="4" cy="18" r="1"/>',
    image_carousel: '<rect x="6" y="7" width="12" height="10" rx="2"/><path d="M3.5 12h1M19.5 12h1M4.5 8L3 6.5M19.5 8L21 6.5M4.5 16L3 17.5M19.5 16l1.5 1.5"/>',
    slides: '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4M7 13l3-3 3 2 4-4"/>',
    embed: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M8 10l-2 2 2 2M16 10l2 2-2 2M13 9l-2 6"/>',
    google_map: '<path d="M12 21s7-5.2 7-11a7 7 0 1 0-14 0c0 5.8 7 11 7 11z"/><circle cx="12" cy="10" r="2.5"/>',
    price_list: '<path d="M4 6h16M4 11h8M4 16h8"/><circle cx="17" cy="14" r="3"/><path d="M17 12.5v3M15.7 13.3h2.6"/>',
    price_table: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M9 9v11M15 9v11"/><path d="M5.5 6.5h1.5M10.8 6.5h2M16.5 6.5h2"/>',
    testimonial: '<path d="M4 5h16a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1h-7l-4 4v-4H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z"/><path d="M8 9h8M8 12h5"/>',
    team_member: '<circle cx="12" cy="8" r="3.2"/><path d="M5 20a7 7 0 0 1 14 0"/>',
    flip_box: '<rect x="8" y="3" width="12" height="12" rx="2"/><path d="M16 21H6a2 2 0 0 1-2-2V9"/>',
    countdown: '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l3 2M9 2h6"/>',
    share_buttons: '<circle cx="18" cy="5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="M8.2 10.8l7.6-4.4M8.2 13.2l7.6 4.4"/>',
    social_icons: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/>',
    contact_form: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/><path d="M7 17h6"/>',
    shortcode: '<path d="M4 6l-2 6 2 6M20 6l2 6-2 6M9 4l6 16"/>',
    container: '<rect x="3" y="3" width="18" height="18" rx="3" stroke-dasharray="3 2"/><path d="M3 9h18M9 9v12"/>',
    template_ref: '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M4 9h16M8 4v5M12 13h4M12 17h4"/>',
    loop: '<path d="M4 10a6 6 0 0 1 6-6h8M18 4l-3-3M18 4l-3 3"/><path d="M20 14a6 6 0 0 1-6 6H6M6 20l3 3M6 20l3-3"/>',
    section: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18"/><path d="M6 6.5h3"/>',
    column: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M12 4v16"/>',
    _default: '<rect x="4" y="4" width="16" height="16" rx="3"/><path d="M8 9h8M8 13h5"/>'
  };
  function widgetIconSvg(iconKey) {
    var inner = WIDGET_ICON_PATHS[iconKey] || WIDGET_ICON_PATHS._default;
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + inner + '</svg>';
  }
  function widgetCardHtml(type, label, desc, iconKey) {
    var full = label + (desc ? '：' + desc : '');
    return '<button type="button" class="el-widget-card" draggable="true" data-add-widget="' + escAttr(type) + '"'
      + ' data-tip-title="' + escAttr(label) + '" data-tip-desc="' + escAttr(desc || '') + '" aria-label="' + escAttr(full) + '">'
      + '<span class="el-widget-icon">' + widgetIconSvg(iconKey || type) + '</span>'
      + '<span class="el-widget-label">' + escHtml(label) + '</span></button>';
  }
  function bindWidgetTooltips() {
    if (window.__elWidgetTipsBound) return;
    window.__elWidgetTipsBound = true;
    var tip = document.getElementById('el-widget-tip');
    if (!tip) {
      tip = document.createElement('div');
      tip.id = 'el-widget-tip';
      tip.className = 'el-widget-tip';
      tip.setAttribute('role', 'tooltip');
      tip.hidden = true;
      document.body.appendChild(tip);
    }
    var show = function (el) {
      var title = el.getAttribute('data-tip-title') || '';
      var desc = el.getAttribute('data-tip-desc') || '';
      if (!title && !desc) return;
      tip.innerHTML = (title ? '<strong>' + escHtml(title) + '</strong>' : '') + (desc ? '<span>' + escHtml(desc) + '</span>' : '');
      tip.hidden = false;
      var r = el.getBoundingClientRect();
      var tw = tip.offsetWidth || 220;
      var th = tip.offsetHeight || 36;
      var left = r.right + 10;
      if (left + tw > window.innerWidth - 8) left = Math.max(8, r.left - tw - 10);
      var top = r.top + r.height / 2 - th / 2;
      top = Math.max(8, Math.min(top, window.innerHeight - th - 8));
      tip.style.left = left + 'px';
      tip.style.top = top + 'px';
    };
    var hide = function () { tip.hidden = true; };
    var targetOf = function (ev) {
      return ev.target && ev.target.closest ? ev.target.closest('[data-tip-title]') : null;
    };
    document.addEventListener('mouseover', function (ev) { var el = targetOf(ev); if (el) show(el); });
    document.addEventListener('mouseout', function (ev) {
      var el = targetOf(ev);
      if (el && !(ev.relatedTarget && el.contains(ev.relatedTarget))) hide();
    });
    document.addEventListener('focusin', function (ev) { var el = targetOf(ev); if (el) show(el); });
    document.addEventListener('focusout', hide);
    window.addEventListener('scroll', hide, true);
    document.addEventListener('click', hide, true);
  }

  function renderWidgetsPanel() {
    var list = document.getElementById('el-widgets-list');
    if (!list) return;
    var conf = state.config || {};
    var groups = conf.groups;
    var widgets = conf.widgets || {};
    if (!groups) {
      if (state.config === null) {
        list.innerHTML = '<div class="el-placeholder">加载组件目录…</div>';
      } else {
        list.innerHTML = '<div class="el-placeholder">暂无组件</div>';
      }
      return;
    }
    var html = [];
    Object.keys(groups).forEach(function (group) {
      html.push('<div class="el-widget-group"><div class="el-widget-group-title">' + escHtml(group) + '</div><div class="el-widget-grid">');
      (groups[group] || []).forEach(function (item) {
        var type = item.type || '';
        var def = widgets[type] || item;
        html.push(widgetCardHtml(type, def.label || type, def.desc || '', def.icon || type));
      });
      html.push('</div></div>');
    });
    html.push('<div class="el-widget-group"><div class="el-widget-group-title">结构</div><div class="el-widget-grid">'
      + widgetCardHtml('container', '容器', '行 / 列布局与对齐', 'container')
      + widgetCardHtml('template_ref', '模板引用', '复用已保存的模板', 'template_ref')
      + widgetCardHtml('loop', '循环容器', '按内容类型循环渲染内容', 'loop')
      + '</div></div>');
    list.innerHTML = html.join('');
  }

  function renderTemplatesPanel() {
    var box = document.getElementById('el-template-library');
    if (!box) return;
    var conf = state.config || {};
    var presets = Array.isArray(conf.presets) ? conf.presets : [];
    var templates = (conf.templates || []).filter(function (t) { return (t.kind || 'library') === 'library'; });
    if (state.config === null) {
      box.innerHTML = '<div class="el-placeholder">加载模板库…</div>';
      return;
    }
    var html = '<div class="el-template-section"><div class="el-template-section-head"><span class="el-adv-title">常规模板</span><span class="el-template-count">' + presets.length + ' 个预设</span></div>';
    if (presets.length === 0) {
      html += '<div class="el-placeholder">暂无预置模板</div>';
    } else {
      presets.forEach(function (p) {
        html += '<div class="el-template-card el-preset-card" data-preset-id="' + escAttr(p.id) + '">'
          + '<div class="el-template-name">' + escHtml(p.name || p.id) + '</div>'
          + '<div class="el-template-meta">' + escHtml((p.type || 'section') + (p.desc ? ' · ' + p.desc : '')) + '</div>'
          + '<div class="el-template-actions"><button type="button" class="el-mini-btn" data-insert-preset="' + escAttr(p.id) + '">插入画布</button></div>'
          + '</div>';
      });
    }
    html += '</div><div class="el-template-section"><div class="el-template-section-head"><span class="el-adv-title">我的模板</span><a class="el-link" href="' + escAttr(baseUrl('/templates/library')) + '" target="_blank" rel="noopener">管理 / 新建</a></div>';
    if (templates.length === 0) {
      html += '<div class="el-placeholder">暂无自定义模板，可在画布选中节点后「存为模板」。</div>';
    } else {
      templates.forEach(function (t) {
        var tid = String(t.id || '');
        html += '<div class="el-template-card" draggable="true" data-template-id="' + escAttr(tid) + '">'
          + '<div class="el-template-name">' + escHtml(t.name || tid) + '</div>'
          + '<div class="el-template-meta">' + escHtml((t.type || '') + ' · ' + (t.status || 'draft')) + '</div>'
          + '<div class="el-template-actions">'
          + '<button type="button" class="el-mini-btn" data-insert-template="' + escAttr(tid) + '">插入</button>'
          + '<button type="button" class="el-mini-btn" data-detach-template="' + escAttr(tid) + '">分离展开</button>'
          + '<a class="el-mini-btn" href="' + escAttr(baseUrl('/templates/library/' + encodeURIComponent(tid) + '/edit')) + '" target="_blank" rel="noopener">编辑</a>'
          + '<a class="el-mini-btn" href="' + escAttr(baseUrl('/templates/library/' + encodeURIComponent(tid) + '/preview')) + '" target="_blank" rel="noopener">预览</a>'
          + '<button type="button" class="el-mini-btn el-mini-btn--danger" data-delete-template="' + escAttr(tid) + '">删除</button>'
          + '</div></div>';
      });
    }
    html += '</div>';
    box.innerHTML = html;
  }

  function navActionsHtml(id) {
    var safe = escAttr(id || '');
    return '<span class="el-nav-actions">'
      + '<button type="button" class="el-nav-btn" data-nav-action="up" title="上移">↑</button>'
      + '<button type="button" class="el-nav-btn" data-nav-action="down" title="下移">↓</button>'
      + '<button type="button" class="el-nav-btn" data-nav-action="duplicate" title="复制">⧉</button>'
      + '<button type="button" class="el-nav-btn" data-nav-action="delete" title="删除">✕</button>'
      + '</span>';
  }

  function renderStructurePanel() {
    var box = document.getElementById('el-navigator');
    if (!box) return;
    var doc = state.doc || {};
    var sections = Array.isArray(doc.sections) ? doc.sections : [];
    if (sections.length === 0) {
      box.innerHTML = '<div class="el-placeholder">暂无结构</div>';
      return;
    }
    var html = [];
    sections.forEach(function (sec) {
      var secId = sec.id || '';
      var secCollapsed = !!state.collapsed[secId];
      html.push('<div class="el-nav-item el-nav-section" data-el-select="' + escAttr(secId) + '" data-nav-id="' + escAttr(secId) + '" data-nav-kind="section" style="padding-left:0">'
        + '<button type="button" class="el-nav-toggle" data-nav-action="toggle" aria-label="展开/折叠">' + (secCollapsed ? '▸' : '▾') + '</button>'
        + '<span class="el-nav-ico">' + widgetIconSvg('section') + '</span>'
        + '<span class="el-nav-label">区块 ' + escHtml(shortId(secId)) + '</span>' + navActionsHtml(secId) + '</div>');
      if (secCollapsed) return;
      (Array.isArray(sec.columns) ? sec.columns : []).forEach(function (col) {
        var colId = col.id || '';
        html.push('<div class="el-nav-item el-nav-col" data-el-select="' + escAttr(colId) + '" data-nav-id="' + escAttr(colId) + '" style="padding-left:16px">'
          + '<span class="el-nav-ico">' + widgetIconSvg('column') + '</span>'
          + '<span class="el-nav-label">列 ' + escHtml(String(col.width || 1)) + '</span>' + navActionsHtml(colId) + '</div>');
        (Array.isArray(col.blocks) ? col.blocks : []).forEach(function (blk) {
          html.push(navNodeHtml(blk, 24));
        });
      });
    });
    box.innerHTML = html.join('');
  }

  function navNodeHtml(node, depth) {
    if (!node || typeof node !== 'object') return '';
    var type = node.type || '';
    var label = type;
    if (state.config && state.config.widgets && state.config.widgets[type]) label = state.config.widgets[type].label || type;
    var children = (type === 'container' || type === 'loop') && Array.isArray(node.blocks) ? node.blocks : [];
    var collapsible = children.length > 0;
    var collapsed = !!state.collapsed[node.id];
    var pad = depth * 12;
    var def = state.config && state.config.widgets ? state.config.widgets[type] : null;
    var iconKey = (def && def.icon) ? def.icon : type;
    var html = '<div class="el-nav-item el-nav-' + escAttr(type) + '" data-el-select="' + escAttr(node.id || '') + '" data-nav-id="' + escAttr(node.id || '') + '" style="padding-left:' + pad + 'px">'
      + (collapsible ? '<button type="button" class="el-nav-toggle" data-nav-action="toggle" aria-label="展开/折叠">' + (collapsed ? '▸' : '▾') + '</button>' : '<span class="el-nav-spacer"></span>')
      + '<span class="el-nav-ico">' + widgetIconSvg(iconKey) + '</span>'
      + '<span class="el-nav-label">' + escHtml(label) + '</span>' + navActionsHtml(node.id) + '</div>';
    if (collapsible && !collapsed) {
      children.forEach(function (child) { html += navNodeHtml(child, depth + 1); });
    }
    return html;
  }

  function shortId(id) { return String(id || '').slice(0, 12); }

  /* renderInspector 在下方「检查器/交互扩展」实现（函数声明提升） */

  function loadConfig() {
    if (!cfg.configUrl) return Promise.resolve();
    return apiGet(cfg.configUrl).then(function (res) {
      if (!res.ok || !res.data || res.data.ok === false) return;
      state.config = res.data;
      renderWidgetsPanel();
      renderStructurePanel();
      renderTemplatesPanel();
      renderInspector();
    }).catch(function () { /* 静默：配置失败仍可保存 */ });
  }

  function emitChange() {
    try {
      window.dispatchEvent(new CustomEvent('elementor:change', { detail: { state: state } }));
    } catch (e) { /* ignore */ }
  }

  var actions = {
    setDevice: applyDevice,
    selectNode: selectNode,
    clearSelection: clearSelection,
    undo: undo,
    redo: redo,
    save: save,
    refreshCanvas: refreshCanvas,
    scheduleCanvasRefresh: scheduleCanvasRefresh,
    toggleFullscreen: toggleFullscreen,
    openPreview: openPreview,
    closePreview: closePreview,
    openSaveTemplate: openSaveTemplateModal,
    closeSaveTemplate: closeSaveTemplateModal,
    setZoom: setZoom,
    openHistory: function () {
      var d = document.getElementById('el-history-drawer');
      if (d) d.hidden = false;
      renderHistoryList();
    },
    closeHistory: function () {
      var d = document.getElementById('el-history-drawer');
      if (d) d.hidden = true;
    }
  };

  function bindEvents() {
    var app = document.getElementById('el-app');
    if (!app) return;

    app.addEventListener('click', function (ev) {
      var actionEl = ev.target.closest ? ev.target.closest('[data-el-action]') : null;
      if (actionEl) {
        var action = actionEl.getAttribute('data-el-action');
        if (action === 'undo') { ev.preventDefault(); undo(); return; }
        if (action === 'redo') { ev.preventDefault(); redo(); return; }
        if (action === 'save') { ev.preventDefault(); save(); return; }
        if (action === 'publish') { ev.preventDefault(); actions.publish(); return; }
        if (action === 'preview') { ev.preventDefault(); openPreview(); return; }
        if (action === 'preview-close') { ev.preventDefault(); closePreview(); return; }
        if (action === 'fullscreen') { ev.preventDefault(); toggleFullscreen(); return; }
        if (action === 'save-template') { ev.preventDefault(); openSaveTemplateModal(); return; }
        if (action === 'save-template-cancel') { ev.preventDefault(); closeSaveTemplateModal(); return; }
        if (action === 'save-template-confirm') { ev.preventDefault(); actions.confirmSaveTemplate(); return; }
        if (action === 'conflict-reload') { ev.preventDefault(); window.location.reload(); return; }
        if (action === 'conflict-discard') { ev.preventDefault(); discardLocalConflict(); return; }
        if (action === 'history-close') { ev.preventDefault(); actions.closeHistory(); return; }
        if (action === 'zoom-in') { ev.preventDefault(); setZoom(state.zoom + 0.1); return; }
        if (action === 'zoom-out') { ev.preventDefault(); setZoom(state.zoom - 0.1); return; }
        if (action === 'zoom-reset') { ev.preventDefault(); setZoom(1); return; }
        if (action.indexOf('device-') === 0) { ev.preventDefault(); applyDevice(action.slice(7)); return; }
      }
      var panelEl = ev.target.closest ? ev.target.closest('[data-el-panel]') : null;
      if (panelEl) {
        var pane = panelEl.getAttribute('data-el-panel');
        state.leftTab = pane;
        $all('[data-el-panel]', app).forEach(function (b) { b.classList.toggle('is-active', b.getAttribute('data-el-panel') === pane); });
        $all('[data-el-panel-pane]', app).forEach(function (p) { p.hidden = p.getAttribute('data-el-panel-pane') !== pane; });
        return;
      }
      var tabEl = ev.target.closest ? ev.target.closest('[data-el-tab]') : null;
      if (tabEl) {
        state.panelTab = tabEl.getAttribute('data-el-tab');
        $all('[data-el-tab]', app).forEach(function (b) { b.classList.toggle('is-active', b.getAttribute('data-el-tab') === state.panelTab); });
        renderInspector();
        return;
      }
      var histEl = ev.target.closest ? ev.target.closest('[data-history-index]') : null;
      if (histEl) {
        var idx = Number(histEl.getAttribute('data-history-index'));
        if (!isNaN(idx) && state.history[idx]) {
          state.redoStack.push(currentSnapshot());
          restoreSnapshot(state.history[idx]);
          state.history = state.history.slice(0, idx);
          state.dirty = true;
          renderStatus();
          scheduleCanvasRefresh(true);
        }
        return;
      }
      var canvasNode = ev.target.closest ? ev.target.closest('[data-el-select], [data-el-id], [data-blkref]') : null;
      if (canvasNode && app.querySelector('#el-canvas') && app.querySelector('#el-canvas').contains(canvasNode)) {
        var id = canvasNode.getAttribute('data-el-id') || canvasNode.getAttribute('data-blkref') || canvasNode.getAttribute('data-el-select');
        var type = canvasNode.getAttribute('data-node-type') || null;
        selectNode(id, type);
        return;
      }
      var navEl = ev.target.closest ? ev.target.closest('[data-nav-id]') : null;
      if (navEl) {
        selectNode(navEl.getAttribute('data-nav-id'), null);
        var target = findNodeElement(navEl.getAttribute('data-nav-id'));
        if (target && target.scrollIntoView) target.scrollIntoView({ block: 'center', behavior: 'smooth' });
      }
    });

    document.addEventListener('keydown', function (ev) {
      var mod = ev.ctrlKey || ev.metaKey;
      if (mod && ev.key && ev.key.toLowerCase() === 's') { ev.preventDefault(); save(); return; }
      if (mod && ev.key && ev.key.toLowerCase() === 'z') {
        ev.preventDefault();
        if (ev.shiftKey) redo(); else undo();
        return;
      }
      if (mod && ev.key && ev.key.toLowerCase() === 'y') { ev.preventDefault(); redo(); return; }
      if (ev.key === 'Escape') {
        closePreview();
        closeSaveTemplateModal();
        closeConflict();
      }
    });

    window.addEventListener('beforeunload', function (ev) {
      if (!state.dirty) return;
      ev.preventDefault();
      ev.returnValue = '';
      return '';
    });
  }

  // Task 10 占位动作：后续任务在 ElementorEditor.actions 上完善实现
  actions.publish = function () {
    if (!cfg.canPublish) return;
    if (cfg.publishUrl) {
      apiPost(cfg.publishUrl, { status: 'published', _rev: state.rev, _csrf: cfg.csrf || '' }).then(function (res) {
        if (res.ok && res.data && res.data.ok !== false) {
          toast('已发布', 'success');
          if (typeof res.data.rev !== 'undefined') state.rev = Number(res.data.rev);
        } else {
          toast((res.data && (res.data.error || res.data.message)) || '发布失败', 'error');
        }
      }).catch(function () { toast('发布失败', 'error'); });
    } else {
      save({ silent: true }).then(function (r) {
        if (r.ok) toast('已保存，请在内容列表完成发布', 'saved');
      });
    }
  };
  actions.confirmSaveTemplate = function () {
    // Task 10/11 接入模板创建端点；当前关闭弹窗并提示
    closeSaveTemplateModal();
    toast('模板保存功能将在模板库面板中提供', 'saved');
  };
  actions.addNode = function () { /* Task 10 */ };
  actions.moveNode = function () { /* Task 10 */ };
  actions.removeNode = function () { /* Task 10 */ };
  actions.duplicateNode = function () { /* Task 10 */ };
  actions.applyField = function () { /* Task 10 */ };
  actions.insertTemplate = function () { /* Task 10 */ };
  actions.saveAsTemplate = function () { /* Task 10 */ };

  /* ============================================================
   * Task 10 交互扩展：树遍历 / 节点操作 / 检查器 / 拖拽 / 模板 / 令牌 / 变体 / AI
   * ============================================================ */

  var STRUCTURAL_TYPES = ['container', 'template_ref', 'loop'];
  var STRUCTURE_PARENT_KINDS = ['section', 'column', 'container', 'loop'];

  function siteBase() {
    var slug = cfg.site && cfg.site.slug ? String(cfg.site.slug) : '';
    return slug ? '/admin/s/' + encodeURIComponent(slug) : '';
  }

  function baseUrl(path) {
    return siteBase() + path;
  }

  function entryId() {
    if (state.mode !== 'entry_blocks') return '';
    return String((state.entity && state.entity.id) || cfg.entryId || (cfg.context && cfg.context.entry_id) || '');
  }

  function isWidgetType(type) {
    return !!(state.config && state.config.widgets && state.config.widgets[type]);
  }

  function isStructural(type) {
    return STRUCTURAL_TYPES.indexOf(type) !== -1;
  }

  function nodeTypeLabel(type) {
    if (state.config) {
      if (state.config.widgets && state.config.widgets[type]) return state.config.widgets[type].label || type;
      if (state.config.structures && state.config.structures[type]) return state.config.structures[type].label || type;
    }
    var fallback = { section: '区块', column: '列', container: '容器', template_ref: '模板引用', loop: '循环容器' };
    return fallback[type] || type || '节点';
  }

  function findInBlocks(blocks, id, ctx) {
    if (!Array.isArray(blocks)) return null;
    for (var i = 0; i < blocks.length; i++) {
      var n = blocks[i];
      if (!n || typeof n !== 'object') continue;
      if (n.id === id) {
        return { node: n, kind: n.type, list: blocks, index: i, parentId: ctx.parentId, parentKind: ctx.parentKind, section: ctx.section, column: ctx.column };
      }
      if (Array.isArray(n.blocks)) {
        var found = findInBlocks(n.blocks, id, { section: ctx.section, column: ctx.column, parentId: n.id, parentKind: n.type });
        if (found) return found;
      }
      if (n.type === 'loop' && Array.isArray(n.empty_blocks)) {
        var foundEmpty = findInBlocks(n.empty_blocks, id, { section: ctx.section, column: ctx.column, parentId: n.id, parentKind: n.type });
        if (foundEmpty) return foundEmpty;
      }
    }
    return null;
  }

  function findNodeLocation(doc, id) {
    if (!doc || !id) return null;
    var sections = Array.isArray(doc.sections) ? doc.sections : [];
    for (var si = 0; si < sections.length; si++) {
      var sec = sections[si];
      if (sec.id === id) {
        return { node: sec, kind: 'section', list: sections, index: si, parentId: null, parentKind: 'root', section: sec, column: null };
      }
      var cols = Array.isArray(sec.columns) ? sec.columns : [];
      for (var ci = 0; ci < cols.length; ci++) {
        var col = cols[ci];
        if (col.id === id) {
          return { node: col, kind: 'column', list: cols, index: ci, parentId: sec.id, parentKind: 'section', section: sec, column: col };
        }
        var found = findInBlocks(col.blocks, id, { section: sec, column: col, parentId: col.id, parentKind: 'column' });
        if (found) return found;
      }
    }
    return null;
  }

  function ensureTargetList(doc, parentId) {
    if (!parentId || parentId === 'root') {
      if (!Array.isArray(doc.sections)) doc.sections = [];
      if (doc.sections.length === 0) {
        doc.sections.push({ id: newId('sec'), settings: {}, columns: [{ id: newId('col'), width: 1, blocks: [] }] });
      }
      var sec0 = doc.sections[0];
      if (!Array.isArray(sec0.columns) || sec0.columns.length === 0) {
        sec0.columns = [{ id: newId('col'), width: 1, blocks: [] }];
      }
      if (!Array.isArray(sec0.columns[0].blocks)) sec0.columns[0].blocks = [];
      return sec0.columns[0].blocks;
    }
    var loc = findNodeLocation(doc, parentId);
    if (!loc) return ensureTargetList(doc, null);
    if (loc.kind === 'section') {
      var sec = loc.node;
      if (!Array.isArray(sec.columns) || sec.columns.length === 0) {
        sec.columns = [{ id: newId('col'), width: 1, blocks: [] }];
      }
      if (!Array.isArray(sec.columns[0].blocks)) sec.columns[0].blocks = [];
      return sec.columns[0].blocks;
    }
    if (loc.kind === 'column' || loc.kind === 'container' || loc.kind === 'loop') {
      var node = loc.node;
      if (!Array.isArray(node.blocks)) node.blocks = [];
      return node.blocks;
    }
    return loc.list;
  }

  function containsNode(node, targetId) {
    if (!node || !targetId) return false;
    if (node.id === targetId) return true;
    if (Array.isArray(node.blocks)) {
      for (var i = 0; i < node.blocks.length; i++) {
        if (containsNode(node.blocks[i], targetId)) return true;
      }
    }
    if (Array.isArray(node.empty_blocks)) {
      for (var j = 0; j < node.empty_blocks.length; j++) {
        if (containsNode(node.empty_blocks[j], targetId)) return true;
      }
    }
    if (Array.isArray(node.columns)) {
      for (var k = 0; k < node.columns.length; k++) {
        if (containsNode(node.columns[k], targetId)) return true;
      }
    }
    return false;
  }

  function autoInsertTarget() {
    if (state.selection) {
      var loc = findNodeLocation(state.doc, state.selectedId);
      if (loc) {
        if (STRUCTURE_PARENT_KINDS.indexOf(loc.kind) !== -1) return { parentId: loc.node.id, index: null };
        if (loc.parentId) return { parentId: loc.parentId, index: loc.index + 1 };
      }
    }
    return { parentId: null, index: null };
  }

  function regenerateNodeIds(node) {
    if (!node || typeof node !== 'object') return node;
    node.id = newId(isStructural(node.type) ? 'el' : 'blk');
    if (Array.isArray(node.blocks)) node.blocks.forEach(regenerateNodeIds);
    if (Array.isArray(node.empty_blocks)) node.empty_blocks.forEach(regenerateNodeIds);
    return node;
  }

  function regenerateColumnIds(col) {
    if (!col || typeof col !== 'object') return col;
    col.id = newId('col');
    if (Array.isArray(col.blocks)) col.blocks.forEach(regenerateNodeIds);
    return col;
  }

  function regenerateSectionIds(sec) {
    if (!sec || typeof sec !== 'object') return sec;
    sec.id = newId('sec');
    if (Array.isArray(sec.columns)) sec.columns.forEach(regenerateColumnIds);
    return sec;
  }

  function setNested(target, segments, value) {
    var cur = target;
    for (var i = 0; i < segments.length - 1; i++) {
      var k = segments[i];
      if (!cur[k] || typeof cur[k] !== 'object') cur[k] = {};
      cur = cur[k];
    }
    var last = segments[segments.length - 1];
    if (value === undefined || value === null) delete cur[last];
    else cur[last] = value;
  }

  function parsePath(path) {
    if (Array.isArray(path)) return path.map(String);
    if (typeof path === 'string') return path.split('.').filter(Boolean);
    return [];
  }

  function resolveNodeForPath(doc, segments) {
    if (!segments.length) return null;
    if (segments[0] === 'doc') return { node: null, root: true, segments: segments.slice(1) };
    var loc = findNodeLocation(doc, segments[0]);
    if (loc) return { node: loc.node, root: false, segments: segments.slice(1) };
    if (state.selectedId) {
      var sloc = findNodeLocation(doc, state.selectedId);
      if (sloc) return { node: sloc.node, root: false, segments: segments };
    }
    return null;
  }

  function applyField(path, value, opts) {
    opts = opts || {};
    var segments = parsePath(path);
    if (!segments.length) return;
    var coalesce = opts.coalesceKey === undefined ? (state.selectedId || 'doc') + '|' + segments.join('.') : opts.coalesceKey;
    mutate(function (doc, settings) {
      var resolved = resolveNodeForPath(doc, segments);
      if (!resolved) {
        if (segments[0] === 'settings') setNested(settings, segments.slice(1), value);
        return;
      }
      if (resolved.root) {
        setNested(doc, resolved.segments, value);
        return;
      }
      var node = resolved.node;
      var segs = resolved.segments.slice();
      if (!segs.length) return;
      var special = ['data', 'style', 'responsive', 'settings', 'when', 'bindings', 'template_id', 'layout', 'width', 'id', 'type'];
      if (special.indexOf(segs[0]) === -1) segs.unshift(isWidgetType(node.type) ? 'data' : 'settings');
      var head = segs[0];
      if (head === 'style') {
        var key = segs[1];
        if (!key) return;
        if (value === '' || value === null || value === undefined) {
          if (node.style && typeof node.style === 'object') delete node.style[key];
        } else {
          if (!node.style || typeof node.style !== 'object') node.style = {};
          node.style[key] = value;
        }
        return;
      }
      if (head === 'responsive') {
        var device = segs[1];
        var rkey = segs[2];
        if (device !== 'tablet' && device !== 'mobile') return;
        if (!node.responsive || typeof node.responsive !== 'object') node.responsive = {};
        if (!node.responsive[device] || typeof node.responsive[device] !== 'object') node.responsive[device] = {};
        if (value === '' || value === null || value === undefined) {
          delete node.responsive[device][rkey];
          if (Object.keys(node.responsive[device]).length === 0) delete node.responsive[device];
          if (Object.keys(node.responsive).length === 0) delete node.responsive;
        } else if (rkey) {
          node.responsive[device][rkey] = value;
        }
        return;
      }
      if (head === 'when' || head === 'bindings' || head === 'template_id' || head === 'width') {
        if (value === '' || value === null || value === undefined) {
          if (head === 'width') node.width = 1;
          else delete node[head];
        } else if (head === 'width') {
          node.width = Math.max(1, Math.min(4, Number(value) || 1));
        } else {
          node[head] = value;
        }
        return;
      }
      if (head === 'data' || head === 'settings' || head === 'layout') {
        var fieldKey = segs[1];
        if (!fieldKey) return;
        if (!node[head] || typeof node[head] !== 'object') node[head] = {};
        if (segs.length === 2) {
          if (value === null || value === undefined) delete node[head][fieldKey];
          else node[head][fieldKey] = value;
        } else {
          setNested(node[head], segs.slice(1), value);
        }
        return;
      }
    }, coalesce);
    if (!opts.skipInspector) renderInspector();
  }

  function makeNodeForType(type) {
    if (!type) return null;
    if (type === 'container') {
      return { id: newId('el'), type: 'container', settings: { direction: 'column', gap: 16, align: 'stretch', justify: 'flex-start' }, blocks: [] };
    }
    if (type === 'loop') {
      return { id: newId('el'), type: 'loop', settings: { collection: 'posts', limit: 10, offset: 0, order: 'recent' }, blocks: [], empty_blocks: [] };
    }
    if (type === 'template_ref') {
      var tpls = (state.config && state.config.templates) || [];
      if (!tpls.length) {
        toast('请先在模板库创建，或使用「存为模板」保存一个模板', 'error');
        return null;
      }
      return { id: newId('el'), type: 'template_ref', template_id: String(tpls[0].id) };
    }
    var def = state.config && state.config.widgets ? state.config.widgets[type] : null;
    var data = {};
    if (def && Array.isArray(def.fields)) {
      def.fields.forEach(function (f) {
        if (f.type === 'select' && f.options) {
          var keys = Object.keys(f.options);
          if (keys.length) data[f.key] = keys[0];
        } else if (f.type === 'boolean') {
          data[f.key] = false;
        }
      });
      var first = def.fields.filter(function (f) { return ['text', 'textarea', 'richtext', 'html'].indexOf(f.type) !== -1; })[0];
      if (first && !data[first.key]) data[first.key] = first.label ? String(first.label) : '新内容';
    }
    if (type === 'heading' && !data.text) data.text = '新标题';
    if (type === 'paragraph' && !data.text) data.text = '段落文本';
    if (type === 'hero' && !data.title) data.title = '首屏标题';
    return { id: newId('blk'), type: type, data: data, style: {} };
  }

  function addNode(parentId, node, index) {
    if (!node || typeof node !== 'object' || !node.type) node = { type: 'paragraph', data: { text: '段落文本' } };
    var copy = clone(node);
    if (!copy.id) copy.id = newId(isStructural(copy.type) ? 'el' : 'blk');
    if (!isStructural(copy.type) && (!copy.data || typeof copy.data !== 'object')) copy.data = {};
    if (!copy.style || typeof copy.style !== 'object') copy.style = {};
    var targetParent = parentId;
    var insertIndex = (typeof index === 'number' && !isNaN(index)) ? index : null;
    mutate(function (doc) {
      if (targetParent) {
        var ploc = findNodeLocation(doc, targetParent);
        if (ploc && (ploc.kind === 'widget' || ploc.kind === 'template_ref' || (!STRUCTURE_PARENT_KINDS.includes(ploc.kind) && ploc.kind !== 'column'))) {
          if (insertIndex === null) insertIndex = ploc.index + 1;
          targetParent = ploc.parentId;
        }
      }
      var list = ensureTargetList(doc, targetParent || null);
      var at = insertIndex === null ? list.length : Math.max(0, Math.min(insertIndex, list.length));
      list.splice(at, 0, copy);
    }, null);
    selectNode(copy.id, copy.type);
    return copy.id;
  }

  function removeNode(id) {
    if (!id) return;
    var loc = findNodeLocation(state.doc, id);
    if (!loc) return;
    mutate(function (doc) {
      var l = findNodeLocation(doc, id);
      if (!l) return;
      var list = l.kind === 'section' ? doc.sections : (l.kind === 'column' ? l.section.columns : l.list);
      list.splice(l.index, 1);
    }, null);
    if (state.selection && state.selection.id === id) clearSelection();
    renderInspector();
  }

  function duplicateNode(id) {
    if (!id) return;
    var loc = findNodeLocation(state.doc, id);
    if (!loc) return;
    var copy = clone(loc.node);
    if (loc.kind === 'section') regenerateSectionIds(copy);
    else if (loc.kind === 'column') regenerateColumnIds(copy);
    else regenerateNodeIds(copy);
    mutate(function (doc) {
      var l = findNodeLocation(doc, id);
      if (!l) return;
      var list = l.kind === 'section' ? doc.sections : (l.kind === 'column' ? l.section.columns : l.list);
      list.splice(l.index + 1, 0, copy);
    }, null);
    selectNode(copy.id, loc.kind);
  }

  function moveRelative(id, delta) {
    if (!id) return;
    var loc = findNodeLocation(state.doc, id);
    if (!loc) return;
    var list = loc.kind === 'section' ? state.doc.sections : (loc.kind === 'column' ? loc.section.columns : loc.list);
    var targetIndex = loc.index + delta;
    if (targetIndex < 0 || targetIndex >= list.length) return;
    mutate(function (doc) {
      var l = findNodeLocation(doc, id);
      if (!l) return;
      var arr = l.kind === 'section' ? doc.sections : (l.kind === 'column' ? l.section.columns : l.list);
      var to = l.index + delta;
      if (to < 0 || to >= arr.length) return;
      var tmp = arr[to];
      arr[to] = l.node;
      arr[l.index] = tmp;
    }, null);
    selectNode(id, loc.kind);
  }

  function moveNode(id, parentId, index) {
    if (!id) return;
    var startLoc = findNodeLocation(state.doc, id);
    if (!startLoc) return;
    if (parentId && containsNode(startLoc.node, parentId)) {
      toast('不能移动到自身内部', 'error');
      return;
    }
    mutate(function (doc) {
      var loc = findNodeLocation(doc, id);
      if (!loc) return;
      var node = loc.node;
      var targetList = null;
      var targetIndex = (typeof index === 'number' && !isNaN(index)) ? index : null;
      if (loc.kind === 'section') {
        targetList = doc.sections;
        if (targetIndex === null) targetIndex = doc.sections.length;
      } else if (loc.kind === 'column') {
        var targetSec = loc.section;
        if (parentId) {
          var ploc = findNodeLocation(doc, parentId);
          if (ploc) {
            if (ploc.kind === 'section') targetSec = ploc.node;
            else if (ploc.section) targetSec = ploc.section;
          }
        }
        if (!Array.isArray(targetSec.columns)) targetSec.columns = [];
        targetList = targetSec.columns;
        if (targetIndex === null) targetIndex = targetList.length;
      } else {
        var targetParent = parentId;
        if (targetParent !== null && targetParent !== undefined && targetParent !== '') {
          var tloc = findNodeLocation(doc, targetParent);
          if (tloc && (tloc.kind === 'widget' || tloc.kind === 'template_ref' || (!STRUCTURE_PARENT_KINDS.includes(tloc.kind) && tloc.kind !== 'column'))) {
            if (targetIndex === null) targetIndex = tloc.index + 1;
            targetParent = tloc.parentId;
          }
          targetList = ensureTargetList(doc, targetParent);
        } else {
          targetList = ensureTargetList(doc, null);
        }
        if (targetIndex === null) targetIndex = targetList.length;
      }
      var sameList = targetList === loc.list;
      var fromIndex = loc.index;
      loc.list.splice(fromIndex, 1);
      var insertAt = Number(targetIndex) || 0;
      if (sameList && fromIndex < insertAt) insertAt--;
      insertAt = Math.max(0, Math.min(insertAt, targetList.length));
      targetList.splice(insertAt, 0, node);
    }, null);
    selectNode(id, startLoc.kind);
  }

  /* ---------------- 模板库 / 令牌 / 变体 / AI ---------------- */

  function buildTemplateDoc(scope) {
    if (scope !== 'selection' || !state.selection) return clone(state.doc);
    var loc = findNodeLocation(state.doc, state.selectedId);
    if (!loc) return clone(state.doc);
    if (loc.kind === 'section') return { version: 2, sections: [clone(loc.node)] };
    if (loc.kind === 'column') return { version: 2, sections: [{ id: newId('sec'), settings: {}, columns: [clone(loc.node)] }] };
    return { version: 2, sections: [{ id: newId('sec'), settings: {}, columns: [{ id: newId('col'), width: 1, blocks: [clone(loc.node)] }] }] };
  }

  function saveAsTemplate(payload) {
    payload = payload || {};
    var name = String(payload.name || '').trim();
    if (!name) return Promise.resolve({ ok: false, error: '请填写模板名称' });
    var type = payload.type || 'section';
    var scope = payload.scope || (state.selection ? 'selection' : 'doc');
    var doc = buildTemplateDoc(scope);
    var url = payload.url || cfg.templateSaveUrl || baseUrl('/templates/library/save');
    if (!url) {
      toast('未配置模板保存地址', 'error');
      return Promise.resolve({ ok: false, error: 'missing templateSaveUrl' });
    }
    return apiPost(url, {
      name: name,
      kind: 'library',
      type: type,
      doc: doc,
      settings: {},
      conditions: {},
      _csrf: cfg.csrf || ''
    }).then(function (res) {
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        var msg = d.error || d.message || '保存模板失败';
        toast(msg, 'error');
        return { ok: false, error: msg, data: d };
      }
      var tpl = d.template || d.item || d;
      if (tpl && tpl.id) {
        state.config = state.config || {};
        if (!Array.isArray(state.config.templates)) state.config.templates = [];
        state.config.templates.unshift({
          id: String(tpl.id), kind: tpl.kind || 'library', type: tpl.type || type,
          name: tpl.name || name, status: tpl.status || 'draft', priority: tpl.priority || 100,
          doc: tpl.doc || doc
        });
        renderTemplatesPanel();
      }
      toast('已存为模板', 'success');
      return { ok: true, template: tpl, data: d };
    }).catch(function () {
      toast('保存模板失败', 'error');
      return { ok: false, error: 'network' };
    });
  }

  function findTemplate(id) {
    var list = (state.config && state.config.templates) || [];
    for (var i = 0; i < list.length; i++) {
      if (String(list[i].id) === String(id)) return list[i];
    }
    return null;
  }

  function findPreset(id) {
    var list = (state.config && state.config.presets) || [];
    for (var i = 0; i < list.length; i++) {
      if (String(list[i].id) === String(id)) return list[i];
    }
    return null;
  }

  function insertPreset(id) {
    var preset = findPreset(id);
    if (!preset || !preset.doc) {
      toast('常规模板不存在', 'error');
      return null;
    }
    var pdoc = normalizeDoc(clone(preset.doc));
    if (state.mode === 'entry_blocks') {
      var blocks = [];
      (pdoc.sections || []).forEach(function (sec) {
        (sec.columns || []).forEach(function (col) {
          (col.blocks || []).forEach(function (node) {
            var copy = clone(node);
            regenerateNodeIds(copy);
            blocks.push(copy);
          });
        });
      });
      if (!blocks.length) {
        toast('模板内容为空', 'error');
        return null;
      }
      var target = autoInsertTarget();
      mutate(function (rootDoc) {
        var parent = target.parentId;
        var at = target.index;
        if (parent) {
          var ploc = findNodeLocation(rootDoc, parent);
          if (ploc && (ploc.kind === 'widget' || ploc.kind === 'template_ref' || (!STRUCTURE_PARENT_KINDS.includes(ploc.kind) && ploc.kind !== 'column'))) {
            if (at === null) at = ploc.index + 1;
            parent = ploc.parentId;
          }
        }
        var list = ensureTargetList(rootDoc, parent || null);
        var pos = at === null ? list.length : Math.max(0, Math.min(Number(at) || 0, list.length));
        Array.prototype.splice.apply(list, [pos, 0].concat(blocks));
      }, null);
      selectNode(blocks[0].id, blocks[0].type);
      toast('已插入常规模板：' + (preset.name || id), 'success');
      return blocks[0].id;
    }
    var addSections = clone(pdoc.sections || []);
    addSections.forEach(function (sec) { regenerateSectionIds(sec); });
    if (!addSections.length) {
      toast('模板内容为空', 'error');
      return null;
    }
    mutate(function (rootDoc) {
      if (!Array.isArray(rootDoc.sections)) rootDoc.sections = [];
      var idx = rootDoc.sections.length;
      if (state.selection) {
        var sloc = findNodeLocation(rootDoc, state.selection.id);
        if (sloc && sloc.section) {
          var at = rootDoc.sections.indexOf(sloc.section);
          if (at !== -1) idx = at + 1;
        }
      }
      Array.prototype.splice.apply(rootDoc.sections, [idx, 0].concat(addSections));
    }, null);
    selectNode(addSections[0].id, 'section');
    toast('已插入常规模板：' + (preset.name || id), 'success');
    return addSections[0].id;
  }

  function deleteTemplateFromLibrary(id) {
    if (!id) return;
    if (!window.confirm('确认删除这个模板？')) return;
    var url = baseUrl('/templates/library/' + encodeURIComponent(id) + '/delete');
    apiPost(url, { _csrf: cfg.csrf || '' }).then(function (res) {
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        toast(d.error || '删除模板失败', 'error');
        return;
      }
      state.config = state.config || {};
      state.config.templates = (state.config.templates || []).filter(function (t) { return String(t.id) !== String(id); });
      renderTemplatesPanel();
      toast('模板已删除', 'success');
    }).catch(function () {
      toast('删除模板失败', 'error');
    });
  }

  function insertTemplate(id, detach, target) {
    var tpl = findTemplate(id);
    if (!tpl) {
      toast('模板不存在或尚未加载', 'error');
      return null;
    }
    target = target || autoInsertTarget();
    if (!detach) {
      return addNode(target.parentId, { id: newId('el'), type: 'template_ref', template_id: String(id) }, target.index);
    }
    var doc = normalizeDoc(tpl.doc);
    var blocks = [];
    (doc.sections || []).forEach(function (sec) {
      (sec.columns || []).forEach(function (col) {
        (col.blocks || []).forEach(function (node) {
          var copy = clone(node);
          regenerateNodeIds(copy);
          blocks.push(copy);
        });
      });
    });
    if (!blocks.length) {
      toast('模板内容为空', 'error');
      return null;
    }
    var insertParent = target.parentId;
    var insertIndex = target.index;
    mutate(function (rootDoc) {
      if (insertParent) {
        var ploc = findNodeLocation(rootDoc, insertParent);
        if (ploc && (ploc.kind === 'widget' || ploc.kind === 'template_ref' || (!STRUCTURE_PARENT_KINDS.includes(ploc.kind) && ploc.kind !== 'column'))) {
          if (insertIndex === null) insertIndex = ploc.index + 1;
          insertParent = ploc.parentId;
        }
      }
      var list = ensureTargetList(rootDoc, insertParent || null);
      var at = insertIndex === null ? list.length : Math.max(0, Math.min(Number(insertIndex) || 0, list.length));
      Array.prototype.splice.apply(list, [at, 0].concat(blocks));
    }, null);
    selectNode(blocks[0].id, blocks[0].type);
    return blocks[0].id;
  }

  function renderTokensPanel() {
    var box = document.getElementById('el-tokens-panel');
    if (!box) return;
    var slots = (state.config && state.config.tokens) || {};
    var keys = Object.keys(slots);
    if (!keys.length) {
      box.innerHTML = '<div class="el-placeholder">加载全局样式令牌…</div>';
      return;
    }
    var scope = state.tokenScope || 'site';
    var html = '<div class="el-tokens-head"><span class="el-adv-title">全局样式令牌</span>'
      + '<select id="el-token-scope" class="el-input" data-el-token-scope>'
      + '<option value="site"' + (scope === 'site' ? ' selected' : '') + '>站点全局</option>'
      + '<option value="doc"' + (scope === 'doc' ? ' selected' : '') + '>当前文档覆盖</option>'
      + '</select></div>';
    if (scope === 'doc') html += '<div class="el-hint">文档级覆盖只影响当前设计；留空表示继承站点/默认令牌。</div>';
    keys.forEach(function (key) {
      var slot = slots[key] || {};
      var value;
      if (scope === 'doc') {
        value = (state.settings && state.settings.tokens && state.settings.tokens[key] !== undefined) ? state.settings.tokens[key] : '';
      } else {
        value = state.tokens && state.tokens[key] !== undefined ? state.tokens[key] : (slot.default !== undefined ? slot.default : '');
      }
      var attrs = ' data-token-key="' + escAttr(key) + '" data-token-type="' + escAttr(slot.type || 'text') + '"';
      var control;
      if (slot.type === 'color') {
        control = renderColorDropdown(value, attrs);
      } else if (slot.type === 'choice' && slot.options) {
        control = '<select class="el-input"' + attrs + '>';
        if (scope === 'doc') control += '<option value="">继承</option>';
        Object.keys(slot.options).forEach(function (opt) {
          control += '<option value="' + escAttr(opt) + '"' + (String(value) === String(opt) ? ' selected' : '') + '>' + escHtml(slot.options[opt]) + '</option>';
        });
        control += '</select>';
      } else if (slot.type === 'range' || slot.type === 'number') {
        control = '<input type="number" class="el-input"' + attrs + ' value="' + escAttr(value) + '" min="' + escAttr(slot.min !== undefined ? slot.min : '') + '" max="' + escAttr(slot.max !== undefined ? slot.max : '') + '" placeholder="' + escAttr(slot.default !== undefined ? slot.default : '') + '">';
      } else {
        control = '<input type="text" class="el-input"' + attrs + ' value="' + escAttr(value) + '" placeholder="' + escAttr(slot.default !== undefined ? slot.default : '') + '" maxlength="80">';
      }
      html += '<label class="el-field-label">' + escHtml(slot.label || key) + '</label>' + control;
    });
    html += '<div class="el-modal-actions"><button type="button" class="el-btn el-btn-primary" data-el-action="save-tokens">保存样式令牌</button></div>';
    box.innerHTML = html;
  }

  function saveTokensPanel() {
    var box = document.getElementById('el-tokens-panel');
    if (!box) return;
    var values = {};
    $all('[data-token-key]', box).forEach(function (inp) {
      var key = inp.getAttribute('data-token-key');
      var type = inp.getAttribute('data-token-type') || 'text';
      var value = inp.type === 'checkbox' ? inp.checked : inp.value;
      if ((type === 'range' || type === 'number') && value !== '') value = Number(value);
      values[key] = value;
    });
    var scope = state.tokenScope || 'site';
    if (scope === 'doc') {
      mutate(function (doc, settings) {
        if (!settings.tokens || typeof settings.tokens !== 'object') settings.tokens = {};
        Object.keys(values).forEach(function (k) {
          var v = values[k];
          if (v === '' || v === null || v === undefined) delete settings.tokens[k];
          else settings.tokens[k] = v;
        });
      }, null);
      renderTokensPanel();
      save({ silent: true });
      return;
    }
    var url = cfg.tokensUrl || baseUrl('/design/tokens');
    if (!url) {
      toast('未配置令牌保存地址', 'error');
      return;
    }
    apiPost(url, { tokens: values }).then(function (res) {
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        toast(d.error || d.message || '保存全局样式失败', 'error');
        return;
      }
      if (d.tokens && typeof d.tokens === 'object') state.tokens = d.tokens;
      else Object.assign(state.tokens, values);
      toast('全局样式已保存', 'success');
      renderTokensPanel();
      scheduleCanvasRefresh(true);
    }).catch(function () {
      toast('保存全局样式失败', 'error');
    });
  }

  function previewVariants(ref) {
    ref = ref || state.selectedId;
    var box = document.getElementById('el-variant-preview-result');
    if (!ref) {
      toast('请先选中一个组件', 'error');
      return;
    }
    fetch(baseUrl('/blocks/variants/preview?ref=' + encodeURIComponent(ref)), {
      credentials: 'same-origin', headers: { 'Accept': 'application/json' }
    }).then(function (res) { return res.json(); }).then(function (data) {
      var list = Array.isArray(data.variants) ? data.variants : [];
      if (!box) return;
      if (!list.length) {
        box.innerHTML = '<div class="el-placeholder">暂无变体</div>';
        return;
      }
      box.innerHTML = list.map(function (v) {
        return '<div class="el-variant-row"><span class="el-badge">' + escHtml(v.name || v.id) + '</span>'
          + '<span class="el-variant-meta">' + escHtml(v.status || '') + (v.conditional ? ' · 条件' : '') + ' · ' + (v.matched ? '命中' : '未命中') + '</span></div>';
      }).join('');
    }).catch(function () {
      if (box) box.innerHTML = '<div class="el-placeholder">变体命中预览失败</div>';
      toast('变体命中预览失败', 'error');
    });
  }

  function openVariantModal() {
    var existing = document.getElementById('el-variant-modal');
    if (existing) existing.remove();
    var eid = entryId();
    var ref = state.selectedId;
    if (!eid || !ref) {
      toast('先选中一个组件', 'error');
      return;
    }
    var modal = document.createElement('div');
    modal.id = 'el-variant-modal';
    modal.className = 'el-modal';
    modal.innerHTML = '<div class="el-modal-card">'
      + '<h2 class="el-modal-title">新建组件变体</h2>'
      + '<form method="post" action="' + escAttr(baseUrl('/blocks/variants/save')) + '" class="el-variant-form">'
      + '<input type="hidden" name="_csrf" value="' + escAttr(cfg.csrf || '') + '">'
      + '<input type="hidden" name="entry_id" value="' + escAttr(eid) + '">'
      + '<input type="hidden" name="target_ref" value="' + escAttr(ref) + '">'
      + '<input type="hidden" name="back" value="/entries/' + escAttr(encodeURIComponent(eid)) + '/blocks">'
      + '<label class="el-field-label">名称</label><input type="text" class="el-input" name="name" value="新变体" maxlength="60">'
      + '<label class="el-field-label">替换字段（每行 k=v，例如 text=限时五折）</label><textarea class="el-input" name="payload_text" rows="3"></textarea>'
      + '<label class="el-field-label">条件字段（可空）</label><input type="text" class="el-input" name="cond[0][field]" placeholder="device">'
      + '<div class="el-row2"><select class="el-input" name="cond[0][op]"><option value="eq">等于</option><option value="neq">不等于</option><option value="in">属于</option><option value="contains">包含</option></select>'
      + '<input type="text" class="el-input" name="cond[0][value]" placeholder="mobile"></div>'
      + '<div class="el-modal-actions"><button type="button" class="el-btn" data-el-action="variant-cancel">取消</button><button type="submit" class="el-btn el-btn-primary">创建变体</button></div>'
      + '</form></div>';
    var app = document.getElementById('el-app');
    if (app) app.appendChild(modal);
    modal.addEventListener('click', function (ev) {
      if (ev.target === modal || (ev.target.closest && ev.target.closest('[data-el-action="variant-cancel"]'))) modal.remove();
    });
  }

  function postNoParse(url, payload) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'text/html,application/json' },
      body: JSON.stringify(Object.assign({ _csrf: cfg.csrf || '' }, payload || {}))
    });
  }

  function runAiRewrite(action) {
    var eid = entryId();
    if (!eid || !state.selectedId) {
      toast('请先选中一个组件', 'error');
      return;
    }
    postNoParse(baseUrl('/blocks/ai/rewrite'), {
      entry_id: eid,
      block_id: state.selectedId,
      action: action || 'polish',
      back: '/entries/' + encodeURIComponent(eid) + '/blocks'
    }).then(function (res) {
      if (!res.ok) {
        toast('AI 改写请求失败', 'error');
        return;
      }
      toast('AI 改写建议已生成', 'saved');
      setTimeout(function () { window.location.reload(); }, 700);
    }).catch(function () {
      toast('AI 改写请求失败', 'error');
    });
  }

  function runAiGenerate() {
    var eid = entryId();
    if (!eid) {
      toast('仅文章内容编辑支持 AI 生成', 'error');
      return;
    }
    var promptInput = document.getElementById('el-ai-prompt');
    var prompt = promptInput ? String(promptInput.value || '').trim() : '';
    if (!prompt) {
      toast('请填写想生成的组件描述', 'error');
      return;
    }
    var loc = state.selection ? findNodeLocation(state.doc, state.selectedId) : null;
    var type = (loc && isWidgetType(loc.kind)) ? loc.kind : 'paragraph';
    var url = baseUrl('/entries/' + encodeURIComponent(eid) + '/blocks/ai/generate');
    apiPost(url, { type: type, prompt: prompt, entry_id: eid, _csrf: cfg.csrf || '' }).then(function (res) {
      var d = res.data || {};
      if (!res.ok || d.ok === false || !d.block) {
        toast(d.error || d.message || 'AI 生成失败', 'error');
        return;
      }
      var block = d.block;
      if (!block.id) block.id = newId('blk');
      var target = autoInsertTarget();
      addNode(target.parentId, block, target.index);
      toast('AI 组件已插入', 'success');
    }).catch(function () {
      toast('AI 生成失败', 'error');
    });
  }

  /* ---------------- 检查器渲染 ---------------- */

  function optionsPairs(options) {
    var out = [];
    if (!options) return out;
    if (Array.isArray(options)) {
      options.forEach(function (o) {
        if (Array.isArray(o)) out.push([String(o[0]), String(o[1])]);
        else out.push([String(o), String(o)]);
      });
    } else if (typeof options === 'object') {
      Object.keys(options).forEach(function (k) { out.push([String(k), String(options[k])]); });
    }
    return out;
  }

  var COLOR_PRESETS = [
    ['#ffffff', '白色'], ['#f9fafb', '灰白'], ['#f3f4f6', '浅灰'], ['#e5e7eb', '浅灰边'],
    ['#9ca3af', '中灰'], ['#6b7280', '灰'], ['#374151', '深灰'], ['#111827', '近黑'],
    ['#1f2937', '炭黑'], ['#000000', '黑色'], ['#fef2f2', '红浅'], ['#ef4444', '红'],
    ['#b91c1c', '深红'], ['#fff7ed', '橙浅'], ['#f97316', '橙'], ['#f59e0b', '琥珀'],
    ['#fefce8', '黄浅'], ['#eab308', '黄'], ['#ecfdf5', '绿浅'], ['#10b981', '绿'],
    ['#0f766e', '青'], ['#eff6ff', '蓝浅'], ['#3b82f6', '蓝'], ['#2563eb', '深蓝'],
    ['#eef2ff', '靛浅'], ['#4f46e5', '靛'], ['#f5f3ff', '紫浅'], ['#8b5cf6', '紫'],
    ['#fdf2f8', '粉浅'], ['#ec4899', '粉'], ['#0ea5e9', '天蓝'], ['#14b8a6', '蓝绿']
  ];

  function normalizeHex(v) {
    var s = String(v === undefined || v === null ? '' : v).trim();
    if (/^#[0-9a-fA-F]{3}$/.test(s)) {
      s = '#' + s.charAt(1) + s.charAt(1) + s.charAt(2) + s.charAt(2) + s.charAt(3) + s.charAt(3);
    }
    return /^#[0-9a-fA-F]{6}$/.test(s) ? s.toLowerCase() : '';
  }

  function renderColorDropdown(value, inputAttrs) {
    var raw = value === undefined || value === null ? '' : String(value);
    var hex = normalizeHex(raw);
    var html = '<div class="el-color-dropdown" data-color-dropdown>';
    html += '<button type="button" class="el-color-trigger" data-color-trigger aria-haspopup="listbox" aria-expanded="false">'
      + '<span class="el-color-swatch' + (hex ? '' : ' is-empty') + '" data-color-swatch' + (hex ? ' style="background-color:' + escAttr(hex) + '"' : '') + '></span>'
      + '<span class="el-color-text" data-color-text>' + escHtml(raw || '未设置') + '</span>'
      + '<span class="el-color-caret" aria-hidden="true">▾</span>'
      + '</button>';
    html += '<div class="el-color-menu" role="listbox" hidden><div class="el-color-grid">';
    COLOR_PRESETS.forEach(function (p) {
      html += '<button type="button" class="el-color-option" role="option" data-color-option="' + escAttr(p[0]) + '"'
        + ' style="background-color:' + escAttr(p[0]) + '" title="' + escAttr(p[1] + ' ' + p[0]) + '" aria-label="' + escAttr(p[1] + ' ' + p[0]) + '"></button>';
    });
    html += '</div><div class="el-color-menu-foot">'
      + '<label class="el-color-custom"><input type="color" data-color-custom value="' + escAttr(hex || '#ffffff') + '"><span>自定义</span></label>'
      + '<button type="button" class="el-color-clear" data-color-clear>清除</button>'
      + '</div></div>';
    html += '<input type="hidden"' + inputAttrs + ' value="' + escAttr(raw) + '">';
    html += '</div>';
    return html;
  }

  function closeColorMenus(except) {
    $all('[data-color-dropdown]').forEach(function (dd) {
      if (except && dd === except) return;
      var menu = dd.querySelector('.el-color-menu');
      var trigger = dd.querySelector('[data-color-trigger]');
      if (menu) menu.hidden = true;
      if (trigger) trigger.setAttribute('aria-expanded', 'false');
    });
  }

  function syncColorDropdown(dd, value, fireChange) {
    if (!dd) return;
    var raw = value === undefined || value === null ? '' : String(value);
    var hex = normalizeHex(raw);
    var sw = dd.querySelector('[data-color-swatch]');
    if (sw) {
      sw.style.backgroundColor = hex || 'transparent';
      sw.classList.toggle('is-empty', !hex);
    }
    var text = dd.querySelector('[data-color-text]');
    if (text) text.textContent = raw || '未设置';
    var custom = dd.querySelector('[data-color-custom]');
    if (custom && hex) custom.value = hex;
    var hidden = dd.querySelector('input[type="hidden"]');
    if (hidden) {
      hidden.value = raw;
      if (fireChange) {
        try { hidden.dispatchEvent(new Event('change', { bubbles: true })); } catch (e) { /* ignore */ }
      }
    }
  }

  function bindColorPickers(app) {
    if (!app || app.__elColorBound) return;
    app.__elColorBound = true;
    app.addEventListener('click', function (ev) {
      var t = ev.target;
      if (!t || !t.closest) return;
      var trigger = t.closest('[data-color-trigger]');
      if (trigger) {
        ev.preventDefault();
        var dd = trigger.closest('[data-color-dropdown]');
        var menu = dd && dd.querySelector('.el-color-menu');
        var willOpen = !!(menu && menu.hidden);
        closeColorMenus(dd);
        if (menu && willOpen) {
          menu.hidden = false;
          trigger.setAttribute('aria-expanded', 'true');
        }
        return;
      }
      var opt = t.closest('[data-color-option]');
      if (opt) {
        ev.preventDefault();
        var ddOpt = opt.closest('[data-color-dropdown]');
        syncColorDropdown(ddOpt, opt.getAttribute('data-color-option') || '', true);
        closeColorMenus();
        return;
      }
      var clearBtn = t.closest('[data-color-clear]');
      if (clearBtn) {
        ev.preventDefault();
        syncColorDropdown(clearBtn.closest('[data-color-dropdown]'), '', true);
        closeColorMenus();
        return;
      }
      if (!t.closest('[data-color-dropdown]')) closeColorMenus();
    });
    var onCustomInput = function (ev) {
      var t = ev.target;
      if (!t || !t.matches || !t.matches('[data-color-custom]')) return;
      var dd = t.closest('[data-color-dropdown]');
      if (!dd) return;
      syncColorDropdown(dd, t.value, true);
    };
    app.addEventListener('input', onCustomInput);
    app.addEventListener('change', onCustomInput);
    document.addEventListener('click', function (ev) {
      var t = ev.target;
      if (!t || !t.closest || !t.closest('[data-color-dropdown]')) closeColorMenus();
    });
  }

  function renderRepeaterRow(itemDefs, item, idx) {
    var h = '<div class="el-repeater-item" data-repeater-item>';
    h += '<div class="el-repeater-head"><span class="el-repeater-index">#' + (idx + 1) + '</span>'
      + '<span class="el-repeater-actions">'
      + '<button type="button" class="el-mini-btn" data-repeater-up title="上移">↑</button>'
      + '<button type="button" class="el-mini-btn" data-repeater-down title="下移">↓</button>'
      + '<button type="button" class="el-mini-btn" data-repeater-del title="删除">✕</button>'
      + '</span></div>';
    itemDefs.forEach(function (sub) {
      var sk = sub.key || '';
      var st = sub.type || 'text';
      var sv = item && item[sk] !== undefined && item[sk] !== null ? item[sk] : '';
      var attrs = ' data-rep-key="' + escAttr(sk) + '" data-rep-type="' + escAttr(st) + '"';
      h += '<label class="el-field-label">' + escHtml(sub.label || sk) + '</label>';
      if (st === 'select' && sub.options) {
        h += '<select class="el-input"' + attrs + '>';
        optionsPairs(sub.options).forEach(function (p) {
          h += '<option value="' + escAttr(p[0]) + '"' + (String(sv) === p[0] ? ' selected' : '') + '>' + escHtml(p[1]) + '</option>';
        });
        h += '</select>';
      } else if (st === 'color') {
        h += renderColorDropdown(sv, attrs);
      } else if (st === 'textarea' || st === 'richtext' || st === 'html' || st === 'list') {
        var tv = st === 'list' ? JSON.stringify(sv || []) : String(sv);
        h += '<textarea class="el-input" rows="2"' + attrs + '>' + escHtml(tv) + '</textarea>';
      } else if (st === 'boolean') {
        h += '<label class="el-check"><input type="checkbox"' + attrs + (sv ? ' checked' : '') + '> 启用</label>';
      } else {
        h += '<input type="text" class="el-input"' + attrs + ' value="' + escAttr(sv) + '"' + (sub.max ? ' maxlength="' + escAttr(sub.max) + '"' : '') + '>';
      }
    });
    h += '</div>';
    return h;
  }

  function renderRepeater(field, value, prop, key) {
    var items = Array.isArray(value) ? value : [];
    var itemDefs = Array.isArray(field.item) ? field.item : [];
    var attrs = ' data-el-prop="' + escAttr(prop) + '" data-el-key="' + escAttr(key) + '" data-field-type="list"';
    var h = '<div class="el-repeater" data-el-repeater' + attrs + ' data-max-items="' + escAttr(Number(field.max_items) || 20) + '">';
    h += '<div class="el-repeater-items">';
    items.forEach(function (item, idx) { h += renderRepeaterRow(itemDefs, item || {}, idx); });
    h += '</div>';
    if (!items.length) h += '<div class="el-placeholder">暂无条目，点击下方按钮添加。</div>';
    h += '<button type="button" class="el-mini-btn" data-repeater-add>＋ 添加一项</button></div>';
    return h;
  }

  function readRepeaterItems(repeater) {
    var items = [];
    $all('.el-repeater-item', repeater).forEach(function (row) {
      var obj = {};
      $all('[data-rep-key]', row).forEach(function (el) {
        var k = el.getAttribute('data-rep-key') || '';
        if (!k || Object.prototype.hasOwnProperty.call(obj, k)) return;
        var ty = el.getAttribute('data-rep-type') || 'text';
        if (el.type === 'checkbox') obj[k] = !!el.checked;
        else obj[k] = el.value;
      });
      items.push(obj);
    });
    return items;
  }

  function renderControl(field, value, prop, key) {
    var fieldType = field.type || 'text';
    var attrs = ' data-el-prop="' + escAttr(prop) + '" data-el-key="' + escAttr(key) + '" data-field-type="' + escAttr(fieldType) + '"';
    var label = field.label || key;
    var html = '<label class="el-field-label">' + escHtml(label) + '</label>';
    if (fieldType === 'color') {
      return html + renderColorDropdown(value, attrs);
    }
    if (fieldType === 'list') {
      return html + renderRepeater(field, value, prop, key);
    }
    if (fieldType === 'radio') {
      html += '<div class="el-radio-group">';
      optionsPairs(field.options).forEach(function (p) {
        html += '<label class="el-check"><input type="radio" name="el-radio-' + escAttr(prop + '-' + key) + '"' + attrs + ' value="' + escAttr(p[0]) + '"' + (String(value === undefined ? '' : value) === p[0] ? ' checked' : '') + '> ' + escHtml(p[1]) + '</label>';
      });
      return html + '</div>';
    }
    if (fieldType === 'multi_select') {
      var selected = Array.isArray(value) ? value.map(String) : (value ? [String(value)] : []);
      html += '<div class="el-multi-group" data-el-multi' + attrs + '>';
      optionsPairs(field.options).forEach(function (p) {
        html += '<label class="el-check"><input type="checkbox" data-el-multi-option value="' + escAttr(p[0]) + '"' + (selected.indexOf(p[0]) !== -1 ? ' checked' : '') + '> ' + escHtml(p[1]) + '</label>';
      });
      return html + '</div>';
    }
    if (fieldType === 'select' || fieldType === 'choice') {
      html += '<select class="el-input"' + attrs + '><option value="">未设置</option>';
      optionsPairs(field.options).forEach(function (p) {
        html += '<option value="' + escAttr(p[0]) + '"' + (String(value === undefined ? '' : value) === p[0] ? ' selected' : '') + '>' + escHtml(p[1]) + '</option>';
      });
      return html + '</select>';
    }
    if (fieldType === 'boolean') {
      return html + '<label class="el-check"><input type="checkbox"' + attrs + (value ? ' checked' : '') + '> 启用</label>';
    }
    if (fieldType === 'textarea' || fieldType === 'richtext' || fieldType === 'html' || fieldType === 'code') {
      var tv = value === undefined || value === null ? '' : String(value);
      var rows = (fieldType === 'html' || fieldType === 'code') ? 8 : 4;
      var mono = (fieldType === 'code') ? ' style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;line-height:1.5"' : '';
      return html + '<textarea class="el-input" rows="' + rows + '"' + mono + attrs + '>' + escHtml(tv) + '</textarea>';
    }
    if (fieldType === 'number' || fieldType === 'range') {
      return html + '<input type="number" class="el-input"' + attrs + ' value="' + escAttr(value === undefined || value === null ? '' : value) + '"' + (field.min !== undefined ? ' min="' + escAttr(field.min) + '"' : '') + (field.max !== undefined ? ' max="' + escAttr(field.max) + '"' : '') + (field.step !== undefined ? ' step="' + escAttr(field.step) + '"' : '') + '>';
    }
    return html + '<input type="text" class="el-input"' + attrs + ' value="' + escAttr(value === undefined || value === null ? '' : value) + '"' + (field.max ? ' maxlength="' + escAttr(field.max) + '"' : '') + '>';
  }

  function renderStructureParams(node, type) {
    var html = '';
    if (type === 'column') {
      return '<label class="el-field-label">列宽（1-4）</label><input type="number" class="el-input" data-el-prop="width" data-el-key="width" data-field-type="number" min="1" max="4" value="' + escAttr(node.width || 1) + '">';
    }
    if (type === 'container') {
      var s = node.settings || {};
      html += '<label class="el-field-label">方向</label><select class="el-input" data-el-prop="settings" data-el-key="direction"><option value="column"' + ((s.direction || 'column') === 'column' ? ' selected' : '') + '>纵向</option><option value="row"' + (s.direction === 'row' ? ' selected' : '') + '>横向</option></select>';
      html += '<label class="el-field-label">间距</label><input type="number" class="el-input" data-el-prop="settings" data-el-key="gap" data-field-type="number" min="0" max="100" value="' + escAttr(s.gap === undefined ? 0 : s.gap) + '">';
      html += '<label class="el-field-label">交叉轴对齐</label><select class="el-input" data-el-prop="settings" data-el-key="align">';
      [['stretch', '拉伸'], ['flex-start', '起始'], ['center', '居中'], ['flex-end', '结束']].forEach(function (o) {
        html += '<option value="' + o[0] + '"' + ((s.align || 'stretch') === o[0] ? ' selected' : '') + '>' + o[1] + '</option>';
      });
      html += '</select><label class="el-field-label">主轴对齐</label><select class="el-input" data-el-prop="settings" data-el-key="justify">';
      [['flex-start', '起始'], ['center', '居中'], ['flex-end', '结束'], ['space-between', '两端']].forEach(function (o) {
        html += '<option value="' + o[0] + '"' + ((s.justify || 'flex-start') === o[0] ? ' selected' : '') + '>' + o[1] + '</option>';
      });
      html += '</select><label class="el-check"><input type="checkbox" data-el-prop="settings" data-el-key="wrap"' + (s.wrap ? ' checked' : '') + '> 自动换行</label>';
      html += '<label class="el-field-label">最大宽度</label><input type="number" class="el-input" data-el-prop="settings" data-el-key="max_width" data-field-type="number" min="320" max="1400" value="' + escAttr(s.max_width || '') + '">';
      return html;
    }
    if (type === 'loop') {
      var ls = node.settings || {};
      var cols = (state.config && state.config.collections) || [];
      html += '<label class="el-field-label">内容类型</label>';
      if (cols.length) {
        html += '<select class="el-input" data-el-prop="settings" data-el-key="collection"><option value="">选择内容类型</option>';
        var hasCol = false;
        cols.forEach(function (col) {
          if (String(col.slug) === String(ls.collection || '')) hasCol = true;
          html += '<option value="' + escAttr(col.slug) + '"' + (String(ls.collection || '') === String(col.slug) ? ' selected' : '') + '>' + escHtml(col.name || col.slug) + ' (' + escHtml(col.slug) + ')</option>';
        });
        if (!hasCol && ls.collection) {
          html += '<option value="' + escAttr(ls.collection) + '" selected>' + escHtml(ls.collection) + '</option>';
        }
        html += '</select>';
      } else {
        html += '<input type="text" class="el-input" data-el-prop="settings" data-el-key="collection" value="' + escAttr(ls.collection || '') + '" placeholder="posts">';
      }
      html += '<label class="el-field-label">条数上限（1-50）</label><input type="number" class="el-input" data-el-prop="settings" data-el-key="limit" data-field-type="number" min="1" max="50" value="' + escAttr(ls.limit === undefined ? 10 : ls.limit) + '">';
      html += '<label class="el-field-label">偏移</label><input type="number" class="el-input" data-el-prop="settings" data-el-key="offset" data-field-type="number" min="0" max="1000" value="' + escAttr(ls.offset === undefined ? 0 : ls.offset) + '">';
      html += '<label class="el-field-label">排序</label><select class="el-input" data-el-prop="settings" data-el-key="order"><option value="recent"' + ((ls.order || 'recent') === 'recent' ? ' selected' : '') + '>最新</option><option value="oldest"' + (ls.order === 'oldest' ? ' selected' : '') + '>最早</option></select>';
      return html;
    }
    if (type === 'template_ref') {
      var tpls = (state.config && state.config.templates) || [];
      html += '<label class="el-field-label">引用模板</label><select class="el-input" data-el-prop="template_id" data-el-key="template_id"><option value="">选择模板</option>';
      tpls.forEach(function (t) {
        html += '<option value="' + escAttr(t.id) + '"' + (String(node.template_id || '') === String(t.id) ? ' selected' : '') + '>' + escHtml(t.name || t.id) + '</option>';
      });
      html += '</select>';
      return html;
    }
    if (type === 'section') {
      var ss = node.settings || {};
      html += '<label class="el-field-label">背景色</label>' + renderColorDropdown(ss.bg || '', ' data-el-prop="settings" data-el-key="bg" data-field-type="color"');
      html += '<label class="el-field-label">内边距</label><input type="text" class="el-input" data-el-prop="settings" data-el-key="padding" value="' + escAttr(ss.padding || '') + '" placeholder="60 0">';
      html += '<label class="el-field-label">最大宽度</label><input type="number" class="el-input" data-el-prop="settings" data-el-key="max_width" data-field-type="number" min="320" max="1400" value="' + escAttr(ss.max_width || 1200) + '">';
      html += '<label class="el-field-label">列间距</label><input type="number" class="el-input" data-el-prop="settings" data-el-key="gap" data-field-type="number" min="0" max="100" value="' + escAttr(ss.gap || 0) + '">';
      return html;
    }
    return html;
  }

  function renderContentPane(node, kind, type) {
    if (isWidgetType(type)) {
      var def = state.config.widgets[type];
      var html = '';
      if (type === 'html') {
        html += '<div class="el-html-slots"><div class="el-field-label">元素化编辑（自动提取文字 / 链接 / 图片）</div>'
          + '<div id="el-html-slot-list" data-el-html-slots data-node-id="' + escAttr(node.id || '') + '">'
          + '<div class="el-placeholder">正在提取可编辑元素…</div></div></div>';
      }
      (def.fields || []).forEach(function (f) {
        html += renderControl(f, node.data ? node.data[f.key] : '', 'data', f.key);
      });
      if (type === 'html') {
        html += '<div class="el-html-tools">'
          + '<button type="button" class="el-mini-btn" data-el-action="html-scan">分析 HTML 媒体（图片 / 视频 / 背景）</button>'
          + '<button type="button" class="el-mini-btn" data-el-action="html-fix">自动修正</button>'
          + '</div><div id="el-html-assets" class="el-html-assets" hidden></div>';
      }
      return html || '<div class="el-placeholder">该组件无内容字段</div>';
    }
    return '<div class="el-placeholder">结构节点内容参数在 Advanced 页签编辑。</div>' + renderStructureParams(node, type);
  }

  function renderStylePane(node) {
    var slots = (state.config && state.config.styleSlots) || {};
    var keys = Object.keys(slots);
    if (!keys.length) return '<div class="el-placeholder">加载样式控件…</div>';
    var device = state.device;
    var style = device === 'desktop' ? (node.style || {}) : ((node.responsive && node.responsive[device]) || {});
    var html = '<div class="el-hint">当前设备：' + escHtml(device === 'tablet' ? '平板（≤1024px，写入 responsive.tablet）' : (device === 'mobile' ? '手机（≤640px，写入 responsive.mobile）' : '桌面（写入基础 style）')) + '</div>';
    keys.forEach(function (key) {
      var slot = slots[key] || {};
      var value = style[key] === undefined ? '' : style[key];
      html += renderControl(slot, value, 'style', key);
      // 补上设备标记，事件处理按设备写入 responsive 或 style
    });
    return html;
  }

  function renderAdvancedPane(node, kind, type) {
    var html = '';
    var isW = isWidgetType(type);
    if (isW) {
      var def = state.config.widgets[type];
      var hasAnchor = (def.fields || []).some(function (f) { return f.key === 'anchor'; });
      html += '<label class="el-field-label">锚点 / 链接片段</label>'
        + (hasAnchor
          ? '<input type="text" class="el-input" data-el-prop="data" data-el-key="anchor" value="' + escAttr(node.data && node.data.anchor ? node.data.anchor : '') + '" maxlength="40">'
          : '<div class="el-placeholder">该组件未定义锚点字段</div>');
    }
    var whenText = '';
    if (node.when) whenText = typeof node.when === 'string' ? node.when : JSON.stringify(node.when, null, 2);
    html += '<label class="el-field-label">when 条件（JSON 数组 或 soul:name）</label><textarea class="el-input" rows="4" data-el-prop="when" data-el-key="when" placeholder="soul:fb-ad-target 或 {&quot;all&quot;:[...]}">' + escHtml(whenText) + '</textarea>';
    var bindingsText = node.bindings && Object.keys(node.bindings).length ? JSON.stringify(node.bindings, null, 2) : '';
    html += '<label class="el-field-label">字段绑定 bindings（JSON）</label><textarea class="el-input" rows="4" data-el-prop="bindings" data-el-key="bindings" placeholder="{}">' + escHtml(bindingsText) + '</textarea>';
    html += '<div class="el-adv-section"><div class="el-adv-title">节点参数</div>' + renderStructureParams(node, type) + '</div>';
    if (entryId()) html += renderEntryTools(node, type, kind);
    return html;
  }

  function renderEntryTools(node, type, kind) {
    var eid = entryId();
    var isW = isWidgetType(type);
    var html = '<div class="el-adv-section"><div class="el-adv-title">组件变体（分身）</div>';
    if (isW) {
      html += '<div class="el-inline-actions">'
        + '<button type="button" class="el-mini-btn" data-el-action="variant-preview">命中预览</button>'
        + '<button type="button" class="el-mini-btn" data-el-action="variant-create">新建变体</button>'
        + '<a class="el-link" target="_blank" rel="noopener" href="' + escAttr(baseUrl('/entries/' + encodeURIComponent(eid) + '/variants')) + '">管理版本</a>'
        + '</div><div id="el-variant-preview-result" class="el-variant-result"></div>';
    } else {
      html += '<div class="el-placeholder">选中组件后可查看命中预览与新建变体</div>';
    }
    html += '</div>';
    if (isW) {
      html += '<div class="el-adv-section"><div class="el-adv-title">AI 协助</div>'
        + '<div class="el-inline-actions">'
        + '<button type="button" class="el-mini-btn" data-el-action="ai-rewrite" data-ai-act="polish">润色</button>'
        + '<button type="button" class="el-mini-btn" data-el-action="ai-rewrite" data-ai-act="expand">扩写</button>'
        + '<button type="button" class="el-mini-btn" data-el-action="ai-rewrite" data-ai-act="shorten">精简</button>'
        + '<button type="button" class="el-mini-btn" data-el-action="ai-rewrite" data-ai-act="fix">校对</button>'
        + '</div><div class="el-inline-actions" style="margin-top:6px">'
        + '<input type="text" id="el-ai-prompt" class="el-input" style="margin:0;flex:1" placeholder="AI 生成新组件：描述需求">'
        + '<button type="button" class="el-mini-btn" data-el-action="ai-generate">生成并插入</button>'
        + '</div><div class="el-hint"><a class="el-link" target="_blank" rel="noopener" href="' + escAttr(baseUrl('/ai')) + '">AI 助手设置</a></div>'
        + '</div>';
    }
    return html;
  }

  var htmlAssetState = { nodeId: '', assets: [], media: [], total: 0, unique: 0, changes: [], issues: [] };
  var htmlSlotsState = { nodeId: '', slots: [] };

  function htmlSlotFieldHtml(s) {
    var label = escHtml(s.label || s.key || '');
    if (s.kind === 'link') {
      return '<label class="el-field-label">' + label + ' · 文字</label>'
        + '<input type="text" class="el-input" data-part="text" value="' + escAttr(s.text != null ? s.text : (s.value || '')) + '">'
        + '<label class="el-field-label">' + label + ' · 链接</label>'
        + '<input type="text" class="el-input" data-part="href" value="' + escAttr(s.value || '') + '">';
    }
    if (s.kind === 'image') {
      return '<label class="el-field-label">' + label + ' · 图片地址</label>'
        + '<input type="text" class="el-input" data-part="src" value="' + escAttr(s.value || '') + '">'
        + '<label class="el-field-label">' + label + ' · 替代文字 alt</label>'
        + '<input type="text" class="el-input" data-part="alt" value="' + escAttr(s.alt || '') + '">';
    }
    return '<label class="el-field-label">' + label + '</label>'
      + '<input type="text" class="el-input" data-part="text" value="' + escAttr(s.value != null ? s.value : '') + '">';
  }

  function renderHtmlSlots(box) {
    var slots = htmlSlotsState.slots || [];
    if (!slots.length) {
      box.innerHTML = '<div class="el-placeholder">未发现可识别的可编辑元素（支持 .h5l-* 命名结构，或通用 h1/h2、叶子 p、a、img）</div>';
      return;
    }
    var h = '';
    slots.forEach(function (s) {
      h += '<div class="el-html-slot" data-html-slot="' + escAttr(s.key || '') + '" data-html-kind="' + escAttr(s.kind || 'text') + '">'
        + htmlSlotFieldHtml(s) + '</div>';
    });
    h += '<div class="el-html-slot-actions">'
      + '<button type="button" class="el-mini-btn el-mini-btn--primary" data-el-action="html-slots-apply">应用修改到 HTML</button>'
      + '<button type="button" class="el-mini-btn" data-el-action="html-slots-refresh">重新提取</button>'
      + '<span class="el-html-slot-msg" id="el-html-slot-msg"></span></div>';
    box.innerHTML = h;
  }

  function loadHtmlSlotsForNode(node) {
    var box = document.getElementById('el-html-slot-list');
    if (!box || !node) return;
    var nodeId = node.id || '';
    var htmlValue = node.data && typeof node.data.html === 'string' ? node.data.html : '';
    htmlSlotsState = { nodeId: nodeId, slots: [] };
    if (htmlValue.trim() === '') {
      box.innerHTML = '<div class="el-placeholder">此 HTML 模块暂无内容</div>';
      return;
    }
    box.innerHTML = '<div class="el-placeholder">正在提取可编辑元素…</div>';
    callHtmlTool('slots', { html: htmlValue }).then(function (res) {
      if (htmlSlotsState.nodeId !== nodeId) return;
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        box.innerHTML = '<div class="el-placeholder">' + escHtml(d.error || d.message || '提取可编辑元素失败') + '</div>';
        return;
      }
      htmlSlotsState.slots = Array.isArray(d.slots) ? d.slots : [];
      renderHtmlSlots(box);
    }).catch(function () {
      if (htmlSlotsState.nodeId !== nodeId) return;
      box.innerHTML = '<div class="el-placeholder">提取失败：网络错误</div>';
    });
  }

  function collectHtmlSlotValues() {
    var values = {};
    $all('[data-html-slot]').forEach(function (row) {
      var key = row.getAttribute('data-html-slot') || '';
      if (!key) return;
      var kind = row.getAttribute('data-html-kind') || 'text';
      if (kind === 'link' || kind === 'image') {
        var obj = {};
        $all('[data-part]', row).forEach(function (inp) {
          obj[inp.getAttribute('data-part') || 'text'] = inp.value;
        });
        values[key] = obj;
      } else {
        var inp = row.querySelector('[data-part="text"]');
        values[key] = inp ? inp.value : '';
      }
    });
    return values;
  }

  function applyHtmlSlotEdits() {
    if (!state.selection) {
      toast('请先选中 HTML 模块', 'error');
      return;
    }
    var loc = findNodeLocation(state.doc, state.selection.id);
    if (!loc || !loc.node || loc.node.type !== 'html') {
      toast('请先选中 HTML 模块', 'error');
      return;
    }
    var nodeId = loc.node.id || '';
    var htmlValue = loc.node.data && typeof loc.node.data.html === 'string' ? loc.node.data.html : '';
    var values = collectHtmlSlotValues();
    if (Object.keys(values).length === 0) {
      toast('没有可应用的元素修改', 'error');
      return;
    }
    var msgEl = document.getElementById('el-html-slot-msg');
    if (msgEl) {
      msgEl.textContent = '应用中…';
      msgEl.className = 'el-html-slot-msg';
    }
    callHtmlTool('slots_apply', { html: htmlValue, values: values }).then(function (res) {
      if (!state.selection || state.selection.id !== nodeId) return;
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        if (msgEl) {
          msgEl.textContent = d.error || d.message || '应用失败';
          msgEl.className = 'el-html-slot-msg is-error';
        }
        return;
      }
      var newHtml = String(d.html || '');
      applyField(['data', 'html'], newHtml, { skipInspector: true, coalesceKey: 'html-slot:' + nodeId });
      var ta = document.querySelector('#el-props-body [data-el-prop="data"][data-el-key="html"]');
      if (ta) ta.value = newHtml;
      var changed = Number(d.changed) || 0;
      var missing = Array.isArray(d.missing) ? d.missing : [];
      var msg = '已应用 ' + changed + ' 处修改' + (missing.length ? '（未找到：' + missing.join('、') + '）' : '');
      if (msgEl) {
        msgEl.textContent = msg;
        msgEl.className = 'el-html-slot-msg' + (missing.length ? ' is-warn' : ' is-ok');
      }
      toast(msg, missing.length ? 'error' : 'success');
    }).catch(function () {
      if (msgEl) {
        msgEl.textContent = '应用失败：网络错误';
        msgEl.className = 'el-html-slot-msg is-error';
      }
    });
  }

  function refreshHtmlSlots() {
    if (!state.selection) return;
    var loc = findNodeLocation(state.doc, state.selection.id);
    if (loc && loc.node && loc.node.type === 'html') loadHtmlSlotsForNode(loc.node);
  }

  function htmlToolUrl() {
    return cfg.htmlUrl || baseUrl('/elementor/html');
  }

  function currentHtmlInfo() {
    if (!state.selection) return null;
    var loc = findNodeLocation(state.doc, state.selection.id);
    if (!loc || !loc.node) return null;
    var data = loc.node.data;
    if (!data || typeof data !== 'object') return null;
    if (typeof data.html !== 'string') return null;
    return { nodeId: state.selection.id, html: data.html };
  }

  function callHtmlTool(action, payload) {
    return apiPost(htmlToolUrl(), Object.assign({ action: action }, payload || {}));
  }

  function htmlKindLabel(kind) {
    return { image: '图片', video: '视频', audio: '音频', background: '背景' }[kind] || String(kind || '媒体');
  }

  function renderHtmlAssets() {
    var box = document.getElementById('el-html-assets');
    if (!box) return;
    var s = htmlAssetState;
    var html = '';
    if (s.changes && s.changes.length) {
      html += '<div class="el-html-changes">' + s.changes.map(function (c) { return '<div>✓ ' + escHtml(c) + '</div>'; }).join('') + '</div>';
    }
    if (s.issues && s.issues.length) {
      html += '<div class="el-html-issues">' + s.issues.map(function (c) { return '<div>! ' + escHtml(c) + '</div>'; }).join('') + '</div>';
    }
    if (!s.assets.length) {
      html += '<div class="el-placeholder">未在 HTML 中发现图片 / 视频 / 背景资源</div>';
      box.hidden = false;
      box.innerHTML = html;
      return;
    }
    html += '<div class="el-html-assets-head">分析到 ' + s.assets.length + ' 个媒体地址（共 ' + (s.total || s.assets.length) + ' 处）</div>';
    s.assets.forEach(function (a, idx) {
      var kind = a.kind || 'image';
      var compatible = (s.media || []).filter(function (m) {
        if (kind === 'video') return m.kind === 'video';
        if (kind === 'audio') return m.kind === 'audio';
        return m.kind === 'image';
      });
      html += '<div class="el-html-asset" data-html-asset="' + idx + '" data-html-asset-url="' + escAttr(a.url) + '">';
      html += '<div class="el-html-asset-head">';
      if (kind === 'image' || kind === 'background') {
        html += '<img class="el-html-asset-thumb" src="' + escAttr(a.url) + '" alt="" loading="lazy">';
      } else {
        html += '<span class="el-html-asset-icon">' + (kind === 'video' ? '▶' : '♪') + '</span>';
      }
      html += '<span class="el-badge el-html-asset-kind">' + escHtml(htmlKindLabel(kind) + (a.role ? ' · ' + a.role : '')) + ' ×' + (Number(a.count) || 1) + '</span>';
      html += '<span class="el-html-asset-ext">' + escHtml((a.ext || '').toUpperCase()) + '</span>';
      html += '</div>';
      html += '<div class="el-html-asset-url" title="' + escAttr(a.url) + '">' + escHtml(a.url) + '</div>';
      html += '<div class="el-html-asset-row">';
      html += '<select class="el-input el-html-asset-pick" data-html-asset-pick><option value="">从媒体库选择…</option>';
      compatible.forEach(function (m) {
        html += '<option value="' + escAttr(m.url) + '">' + escHtml((m.filename || m.url) + ' · ' + m.url) + '</option>';
      });
      html += '<option value="__custom">自定义地址…</option></select>';
      html += '<input type="text" class="el-input el-html-asset-new" data-html-asset-new placeholder="新地址：https://… 或 /media/…" value="">';
      html += '<button type="button" class="el-mini-btn" data-el-action="html-asset-replace">替换</button>';
      html += '</div></div>';
    });
    box.hidden = false;
    box.innerHTML = html;
  }

  function rescanHtmlWith(html, changes, issues) {
    var box = document.getElementById('el-html-assets');
    if (box) {
      box.hidden = false;
      box.innerHTML = '<div class="el-placeholder">分析中…</div>';
    }
    return callHtmlTool('scan', { html: html }).then(function (res) {
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        if (box) box.innerHTML = '<div class="el-placeholder">' + escHtml(d.error || d.message || '分析失败') + '</div>';
        return;
      }
      htmlAssetState = {
        nodeId: state.selectedId || '',
        assets: Array.isArray(d.assets) ? d.assets : [],
        media: Array.isArray(d.media) ? d.media : (htmlAssetState.media || []),
        total: Number(d.total) || 0,
        unique: Number(d.unique) || 0,
        changes: changes || [],
        issues: issues || []
      };
      renderHtmlAssets();
    }).catch(function () {
      if (box) box.innerHTML = '<div class="el-placeholder">分析失败：网络错误</div>';
    });
  }

  function scanSelectedHtml() {
    var info = currentHtmlInfo();
    if (!info) {
      toast('请先选中 HTML 组件', 'error');
      return Promise.resolve();
    }
    return rescanHtmlWith(info.html, [], []);
  }

  function applyHtmlToNode(newHtml) {
    var info = currentHtmlInfo();
    if (!info) return;
    var ta = document.querySelector('#el-props-body [data-el-prop="data"][data-el-key="html"]');
    if (ta) ta.value = newHtml;
    applyField(['data', 'html'], newHtml, { skipInspector: true, coalesceKey: 'html:' + info.nodeId });
  }

  function replaceSelectedHtmlAsset(btn) {
    if (!btn) return;
    var assetEl = btn.closest('[data-html-asset]');
    if (!assetEl) return;
    var oldUrl = assetEl.getAttribute('data-html-asset-url') || '';
    var pick = assetEl.querySelector('[data-html-asset-pick]');
    var newInput = assetEl.querySelector('[data-html-asset-new]');
    var newUrl = newInput && newInput.value ? String(newInput.value).trim() : '';
    if (!newUrl && pick && pick.value && pick.value !== '__custom') newUrl = pick.value;
    if (!newUrl) {
      toast('请先选择媒体库资源或填写新地址', 'error');
      return;
    }
    var info = currentHtmlInfo();
    if (!info) {
      toast('请先选中 HTML 组件', 'error');
      return;
    }
    var map = {};
    map[oldUrl] = newUrl;
    callHtmlTool('replace', { html: info.html, map: map }).then(function (res) {
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        toast(d.error || d.message || '替换失败', 'error');
        return;
      }
      applyHtmlToNode(String(d.html || ''));
      toast('已替换 ' + (d.replaced || 0) + ' 处：' + oldUrl + ' → ' + newUrl, 'success');
      rescanHtmlWith(String(d.html || ''), ['已替换 ' + (d.replaced || 0) + ' 处：' + oldUrl + ' → ' + newUrl], []);
    }).catch(function () {
      toast('替换失败：网络错误', 'error');
    });
  }

  function fixSelectedHtml() {
    var info = currentHtmlInfo();
    if (!info) {
      toast('请先选中 HTML 组件', 'error');
      return;
    }
    callHtmlTool('fix', { html: info.html }).then(function (res) {
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        toast(d.error || d.message || '自动修正失败', 'error');
        return;
      }
      applyHtmlToNode(String(d.html || ''));
      var changes = Array.isArray(d.changes) ? d.changes : [];
      var issues = Array.isArray(d.issues) ? d.issues : [];
      toast(changes.length ? ('已自动修正：' + changes.join('；')) : '无需修正', changes.length ? 'success' : 'saved');
      rescanHtmlWith(String(d.html || ''), changes, issues);
    }).catch(function () {
      toast('自动修正失败：网络错误', 'error');
    });
  }

  /* ---------------- 画布直接编辑：双击文字 / 点击媒体替换 ---------------- */
  var inlineEditorClose = null;
  var mediaPickerState = { items: [], selected: '', onPick: null, triggerInfo: null };
  var lastCanvasTextOpen = 0;
  var mediaHoverEl = null;
  var mediaHoverBtn = null;
  var mediaHoverTimer = null;

  function blockContextFromElement(el) {
    if (!state.doc || !el || !el.closest) return null;
    var wrap = el.closest('[data-blkref]');
    if (!wrap) return null;
    var id = wrap.getAttribute('data-blkref') || '';
    if (!id) return null;
    var loc = findNodeLocation(state.doc, id);
    if (!loc || !loc.node) return null;
    return { id: id, node: loc.node, wrap: wrap, htmlRoot: wrap.querySelector('.blk-html') };
  }

  function nodePathIn(root, node) {
    var path = [];
    var n = node;
    while (n && n !== root) {
      var parent = n.parentNode;
      if (!parent) return null;
      var idx = Array.prototype.indexOf.call(parent.childNodes, n);
      if (idx < 0) return null;
      path.unshift(idx);
      n = parent;
    }
    return path.length ? path : null;
  }

  function collectLeafStrings(value, base, out) {
    if (typeof value === 'string') {
      if (value !== '') out.push({ path: base.slice(), value: value });
      return;
    }
    if (Array.isArray(value)) {
      value.forEach(function (v, i) { collectLeafStrings(v, base.concat([String(i)]), out); });
      return;
    }
    if (value && typeof value === 'object') {
      Object.keys(value).forEach(function (k) { collectLeafStrings(value[k], base.concat([k]), out); });
    }
  }

  function replaceOnce(str, needle, replacement) {
    if (!needle) return str;
    var idx = str.indexOf(needle);
    if (idx === -1) return str;
    return str.slice(0, idx) + replacement + str.slice(idx + needle.length);
  }

  function findStructuredTextField(node, core, newCore) {
    var candidates = [];
    collectLeafStrings(node && node.data ? node.data : {}, [], candidates);
    var best = null;
    var bestScore = Infinity;
    candidates.forEach(function (cand) {
      if (cand.value.indexOf(core) === -1) return;
      var score = (cand.value.trim() === core ? 0 : 1000) + cand.value.length;
      if (score < bestScore) {
        bestScore = score;
        best = { path: cand.path, value: replaceOnce(cand.value, core, newCore) };
      }
    });
    return best;
  }

  function stripOrigin(url) {
    var s = String(url || '');
    try {
      if (/^https?:\/\//i.test(s)) {
        var u = new URL(s, window.location.origin);
        return u.pathname + u.search;
      }
    } catch (e) { /* ignore */ }
    return s;
  }

  function findStructuredMediaField(node, info, newUrl) {
    var raw = String(info.old || '');
    var rel = stripOrigin(raw);
    var variants = [];
    if (raw !== '') variants.push(raw);
    if (rel !== '' && rel !== raw) variants.push(rel);
    // Also include srcset URL so structured blocks with srcset data fields are matched
    if (info.srcset) {
      var ssUrls = info.srcset.split(',').map(function (s) {
        var parts = s.trim().split(/\s+/);
        return parts[0] || '';
      }).filter(function (u) { return u !== ''; });
      ssUrls.forEach(function (u) {
        if (variants.indexOf(u) === -1) variants.push(u);
      });
    }
    var candidates = [];
    collectLeafStrings(node && node.data ? node.data : {}, [], candidates);
    var best = null;
    var bestScore = Infinity;
    candidates.forEach(function (cand) {
      for (var i = 0; i < variants.length; i++) {
        var v = variants[i];
        if (v === '' || cand.value.indexOf(v) === -1) continue;
        var exact = cand.value.trim() === v;
        var score = (exact ? i : 10 + i) * 1000 + cand.value.length;
        if (score < bestScore) {
          bestScore = score;
          best = { path: cand.path, value: replaceOnce(cand.value, v, newUrl) };
        }
        break;
      }
    });
    if (best) return best;
    // 兜底：常见单媒体组件的 src 字段
    if (node && node.type === 'image') return { path: ['src'], value: newUrl };
    if (node && node.type === 'video') return { path: ['src'], value: newUrl };
    return null;
  }

  function findCanvasMediaTarget(target) {
    if (!target || !target.closest) return null;
    var media = target.closest('img, video, source, audio, picture');
    if (media) return media;
    var el = target.nodeType === 1 ? target : target.parentElement;
    if (el && el.getAttribute) {
      var style = el.getAttribute('style') || '';
      if (/background/i.test(style) && /url\(/i.test(style)) return el;
      var srcset = el.getAttribute('srcset') || '';
      if (srcset !== '') return el;
    }
    return null;
  }

  function mediaInfoFromElement(el) {
    if (!el || !el.tagName) return null;
    var tag = el.tagName.toLowerCase();
    if (tag === 'img') {
      var info = { kind: 'image', old: el.getAttribute('src') || '', tag: tag };
      var ss = el.getAttribute('srcset') || '';
      if (ss !== '') info.srcset = ss;
      return info;
    }
    if (tag === 'picture') {
      var picImg = el.querySelector('img');
      var picSrc = picImg ? (picImg.getAttribute('src') || picImg.getAttribute('srcset') || '') : '';
      var picSs = picImg ? (picImg.getAttribute('srcset') || '') : '';
      var picSrcset = picSrc || picSs;
      return { kind: 'image', old: picSrc, srcset: picSrcset, tag: tag, root: el };
    }
    if (tag === 'video') {
      var v = el.getAttribute('src') || '';
      var srcEls = el.querySelectorAll('source');
      if (!v && srcEls.length) {
        v = srcEls[0].getAttribute('src') || '';
      }
      return { kind: 'video', old: v, tag: tag };
    }
    if (tag === 'source') return { kind: 'video', old: el.getAttribute('src') || '', tag: tag };
    if (tag === 'audio') return { kind: 'audio', old: el.getAttribute('src') || '', tag: tag };
    var el2 = el;
    var srcsetAttr = el2.getAttribute ? (el2.getAttribute('srcset') || '') : '';
    if (srcsetAttr !== '') {
      return { kind: 'image', old: '', srcset: srcsetAttr, tag: tag };
    }
    var style = el2.getAttribute('style') || '';
    var m = style.match(/url\(\s*['"]?([^)'"]+)['"]?\s*\)/i);
    if (m) return { kind: 'background', old: m[1], tag: tag };
    return null;
  }

  function closeInlineTextEditor() {
    if (inlineEditorClose) {
      var fn = inlineEditorClose;
      inlineEditorClose = null;
      fn();
    }
  }

  function openInlineTextEditor(rect, initial, onCommit) {
    closeInlineTextEditor();
    var box = document.createElement('div');
    box.className = 'el-inline-edit';
    var input = document.createElement('input');
    input.type = 'text';
    input.className = 'el-inline-edit-input';
    input.value = initial;
    input.setAttribute('aria-label', '编辑文字');
    box.appendChild(input);
    document.body.appendChild(box);
    var width = Math.max(180, Math.min(440, ((rect && rect.width) || 180) + 24));
    var left = Math.max(8, Math.min((rect && rect.left) || 0, window.innerWidth - width - 8));
    var top = ((rect && rect.top) || 0) - 42;
    if (top < 8) top = Math.min(window.innerHeight - 48, ((rect && rect.bottom) || 24) + 8);
    box.style.left = left + 'px';
    box.style.top = top + 'px';
    box.style.width = width + 'px';
    var closed = false;
    var onKey = function (ev) {
      if (ev.key === 'Escape') { ev.preventDefault(); ev.stopPropagation(); finish(false); }
      else if (ev.key === 'Enter') { ev.preventDefault(); ev.stopPropagation(); finish(true); }
    };
    var cleanup = function () {
      if (closed) return;
      closed = true;
      box.remove();
      document.removeEventListener('keydown', onKey, true);
      if (inlineEditorClose === cleanup) inlineEditorClose = null;
    };
    var finish = function (commit) {
      if (closed) return;
      var val = input.value;
      cleanup();
      if (commit && val !== initial) onCommit(val);
    };
    inlineEditorClose = cleanup;
    document.addEventListener('keydown', onKey, true);
    input.addEventListener('blur', function () { finish(true); });
    input.addEventListener('click', function (ev) { ev.stopPropagation(); });
    input.addEventListener('dblclick', function (ev) { ev.stopPropagation(); });
    setTimeout(function () { input.focus(); input.select(); }, 0);
  }

  function nearestTextNodeIn(el, surface) {
    if (!el) return null;
    if (el.nodeType === 3) return (el.nodeValue || '').trim() !== '' ? el : null;
    var curRoot = el;
    for (var depth = 0; curRoot && depth < 4; depth++) {
      if (curRoot.nodeType !== 1 || !surface.contains(curRoot)) break;
      var walker = document.createTreeWalker(curRoot, window.NodeFilter ? NodeFilter.SHOW_TEXT : 4, null);
      var cur;
      while ((cur = walker.nextNode())) {
        if ((cur.nodeValue || '').trim() === '') continue;
        var pe = cur.parentElement;
        if (pe && pe.getBoundingClientRect) {
          var pr = pe.getBoundingClientRect();
          if (pr.width === 0 && pr.height === 0) continue;
        }
        return cur;
      }
      // 点击到空白/图标子元素时向上找一层（最多 3 层），但不要越出当前块
      if (curRoot.closest && curRoot.closest('[data-blkref]') === curRoot) break;
      curRoot = curRoot.parentElement;
    }
    return null;
  }

  function canvasTextNodeAt(ev, surface) {
    var node = null;
    if (document.caretRangeFromPoint) {
      var range = document.caretRangeFromPoint(ev.clientX, ev.clientY);
      if (range && range.startContainer) node = range.startContainer;
    } else if (document.caretPositionFromPoint) {
      var pos = document.caretPositionFromPoint(ev.clientX, ev.clientY);
      if (pos && pos.offsetNode) node = pos.offsetNode;
    }
    if (!node || node.nodeType !== 3 || (node.nodeValue || '').trim() === '') {
      var el = ev.target;
      if (document.elementFromPoint && (!el || el === surface)) {
        var under = document.elementFromPoint(ev.clientX, ev.clientY);
        if (under) el = under;
      }
      node = nearestTextNodeIn(el, surface);
    }
    if (!node || node.nodeType !== 3) return null;
    if (!surface.contains(node)) return null;
    if ((node.nodeValue || '').trim() === '') return null;
    return node;
  }

  function commitCanvasTextEdit(ctx, textNode, core, newFull) {
    if (ctx.node.type === 'html') {
      var root = ctx.htmlRoot;
      if (!root) return;
      var path = nodePathIn(root, textNode);
      if (!path) {
        toast('无法定位文字节点，请在右侧 HTML 源码中修改', 'error');
        return;
      }
      callHtmlTool('edit_text', { html: String((ctx.node.data && ctx.node.data.html) || ''), path: path, value: newFull }).then(function (res) {
        var d = res.data || {};
        if (!res.ok || d.ok === false) {
          toast(d.error || d.message || '文字修改失败', 'error');
          return;
        }
        var newHtml = String(d.html || '');
        applyField([ctx.id, 'data', 'html'], newHtml, { skipInspector: true, coalesceKey: 'canvas-text:' + ctx.id });
        var ta = document.querySelector('#el-props-body [data-el-prop="data"][data-el-key="html"]');
        if (ta) ta.value = newHtml;
        toast('文字已修改', 'success');
      }).catch(function () {
        toast('文字修改失败：网络错误', 'error');
      });
      return;
    }
    var field = findStructuredTextField(ctx.node, core, newFull);
    if (!field) {
      toast('未找到对应文字字段，请在右侧面板修改', 'error');
      return;
    }
    applyField([ctx.id, 'data'].concat(field.path), field.value, { coalesceKey: 'canvas-text:' + ctx.id });
    toast('文字已修改', 'success');
  }

  function tryOpenCanvasTextEdit(ev) {
    var surface = document.getElementById('el-canvas-surface');
    if (!surface || !ev.target || !surface.contains(ev.target)) return false;
    if (ev.target.closest && ev.target.closest('.el-node-toolbar')) return false;
    var now = Date.now();
    if (now - lastCanvasTextOpen < 280) return false;
    var textNode = canvasTextNodeAt(ev, surface);
    if (!textNode) return false;
    var ctx = blockContextFromElement(textNode.parentElement || textNode);
    if (!ctx) return false;
    lastCanvasTextOpen = now;
    ev.preventDefault();
    ev.stopPropagation();
    try { window.getSelection().removeAllRanges(); } catch (e) { /* ignore */ }
    selectNode(ctx.id, ctx.node.type);
    var raw = String(textNode.nodeValue || '');
    var m = raw.match(/^(\s*)([\s\S]*?)(\s*)$/);
    var lead = m ? m[1] : '';
    var core = m ? m[2] : raw;
    var trail = m ? m[3] : '';
    if (core === '') return false;
    var range = document.createRange();
    range.selectNodeContents(textNode);
    var rect = range.getBoundingClientRect();
    if ((!rect || (!rect.width && !rect.height)) && textNode.parentElement) {
      var pr = textNode.parentElement.getBoundingClientRect();
      rect = { left: pr.left, top: pr.top, bottom: pr.bottom, width: pr.width, height: pr.height };
    }
    // 等当前双击事件处理完再弹出，避免焦点被选中刷新抢走
    setTimeout(function () {
      openInlineTextEditor(rect, core, function (newCore) {
        commitCanvasTextEdit(ctx, textNode, core, lead + newCore + trail);
      });
    }, 0);
    return true;
  }

  function onCanvasTextDblClick(ev) {
    tryOpenCanvasTextEdit(ev);
  }

  function ensureMediaModal() {
    var modal = document.getElementById('el-media-modal');
    if (modal) return modal;
    modal = document.createElement('div');
    modal.id = 'el-media-modal';
    modal.className = 'el-media-modal';
    modal.hidden = true;
    modal.innerHTML = '<div class="el-media-dialog" role="dialog" aria-modal="true" aria-labelledby="el-media-title">'
      + '<div class="el-media-head"><strong id="el-media-title">替换媒体</strong>'
      + '<button type="button" class="el-icon-btn" data-media-close aria-label="关闭">✕</button></div>'
      + '<div class="el-media-tools">'
      + '<label class="el-media-upload"><input type="file" id="el-media-upload-input" accept="image/png,image/jpeg,image/webp,image/gif,image/avif,video/mp4">上传新文件</label>'
      + '<input type="text" id="el-media-url-input" class="el-input" placeholder="或粘贴媒体地址：/media/… 或 https://…">'
      + '<button type="button" class="el-mini-btn" id="el-media-use-url">使用地址</button>'
      + '</div>'
      + '<div class="el-media-grid" id="el-media-grid"></div>'
      + '<div class="el-media-foot"><span class="el-media-chosen" id="el-media-chosen">未选择</span>'
      + '<span class="el-media-error" id="el-media-error"></span>'
      + '<button type="button" class="el-mini-btn" data-media-close>取消</button>'
      + '<button type="button" class="el-mini-btn el-mini-btn--primary" id="el-media-confirm" disabled>替换</button></div>'
      + '</div>';
    document.body.appendChild(modal);
    modal.addEventListener('click', function (ev) {
      if (ev.target === modal) { closeMediaModal(); return; }
      if (ev.target.closest && ev.target.closest('[data-media-close]')) closeMediaModal();
    });
    modal.querySelector('#el-media-grid').addEventListener('click', function (ev) {
      var btn = ev.target.closest ? ev.target.closest('[data-media-url]') : null;
      if (btn) selectMediaValue(btn.getAttribute('data-media-url') || '');
    });
    var urlInput = modal.querySelector('#el-media-url-input');
    modal.querySelector('#el-media-use-url').addEventListener('click', function () {
      selectMediaValue((urlInput.value || '').trim());
    });
    urlInput.addEventListener('input', function () { selectMediaValue((urlInput.value || '').trim(), true); });
    urlInput.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); modal.querySelector('#el-media-confirm').click(); }
    });
    modal.querySelector('#el-media-confirm').addEventListener('click', function () {
      if (!mediaPickerState.selected) return;
      var cb = mediaPickerState.onPick;
      var url = mediaPickerState.selected;
      closeMediaModal();
      if (cb) cb(url);
    });
    modal.querySelector('#el-media-upload-input').addEventListener('change', function (ev) {
      var file = ev.target.files && ev.target.files[0];
      if (file) uploadCanvasMediaFile(file);
    });
    return modal;
  }

  function mediaError(msg) {
    var el = document.getElementById('el-media-error');
    if (el) el.textContent = msg || '';
  }

  function selectMediaValue(url, fromInput) {
    mediaPickerState.selected = url || '';
    var chosen = document.getElementById('el-media-chosen');
    if (chosen) chosen.textContent = url ? url : '未选择';
    var confirmBtn = document.getElementById('el-media-confirm');
    if (confirmBtn) confirmBtn.disabled = !url;
    var input = document.getElementById('el-media-url-input');
    if (input && !fromInput && input.value !== url) input.value = url || '';
    $all('#el-media-grid [data-media-url]').forEach(function (btn) {
      btn.classList.toggle('is-selected', !!url && btn.getAttribute('data-media-url') === url);
    });
    mediaError('');
  }

  function renderMediaGrid() {
    var grid = document.getElementById('el-media-grid');
    if (!grid) return;
    var items = mediaPickerState.items || [];
    if (!items.length) {
      grid.innerHTML = '<div class="el-media-empty">媒体库暂无可用图片/视频，可在上方上传新文件或粘贴地址。</div>';
      return;
    }
    grid.innerHTML = items.map(function (m) {
      var url = String(m.url || '');
      var img = m.kind === 'image'
        ? '<img src="' + escAttr(url) + '" alt="' + escAttr(m.filename || '') + '" loading="lazy">'
        : '<span class="el-media-video-icon">' + (m.kind === 'audio' ? '♪' : '▶') + '</span>';
      return '<button type="button" class="el-media-item" data-media-url="' + escAttr(url) + '" title="' + escAttr(m.filename || url) + '">'
        + img + '<span class="el-media-name">' + escHtml(m.filename || url) + '</span></button>';
    }).join('');
    $all('#el-media-grid [data-media-url]').forEach(function (btn) {
      btn.classList.toggle('is-selected', btn.getAttribute('data-media-url') === mediaPickerState.selected);
    });
  }

  function uploadCanvasMediaFile(file) {
    mediaError('上传中…');
    var fd = new FormData();
    fd.append('file', file);
    fd.append('_csrf', cfg.csrf || '');
    fetch(baseUrl('/elementor/media/upload'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'X-Elementor': '1', 'X-CSRF-Token': cfg.csrf || '' },
      body: fd
    }).then(function (res) {
      return res.text().then(function (txt) {
        var d = {};
        try { d = JSON.parse(txt || '{}'); } catch (e) { d = { ok: false, error: '响应解析失败' }; }
        return { ok: res.ok && d.ok !== false, d: d };
      });
    }).then(function (r) {
      if (!r.ok || !r.d.media) {
        mediaError(r.d.error || '上传失败');
        return;
      }
      mediaPickerState.items.unshift(r.d.media);
      renderMediaGrid();
      selectMediaValue(String(r.d.media.url || ''));
      mediaError('');
      toast('已上传并选中新文件', 'success');
    }).catch(function () {
      mediaError('上传失败：网络错误');
    });
  }

  function openMediaPickerModal(info, onPick) {
    hideMediaHover(true);
    var modal = ensureMediaModal();
    mediaPickerState = { items: [], selected: '', onPick: onPick, triggerInfo: info || null };
    var kindLabel = info && info.kind === 'video' ? '视频' : (info && info.kind === 'background' ? '背景图' : (info && info.kind === 'audio' ? '音频' : '图片'));
    var titleEl = modal.querySelector('#el-media-title');
    if (titleEl) titleEl.textContent = '替换' + kindLabel;
    var input = modal.querySelector('#el-media-url-input');
    if (input) input.value = '';
    var uploadInput = modal.querySelector('#el-media-upload-input');
    if (uploadInput) uploadInput.value = '';
    mediaError('加载媒体库…');
    modal.hidden = false;
    selectMediaValue('');
    var grid = modal.querySelector('#el-media-grid');
    if (grid) grid.innerHTML = '<div class="el-media-empty">加载媒体库…</div>';
    apiGet(baseUrl('/elementor/media')).then(function (res) {
      if (modal.hidden) return;
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        if (grid) grid.innerHTML = '<div class="el-media-empty">' + escHtml(d.error || '媒体库加载失败') + '</div>';
        mediaError(d.error || '媒体库加载失败');
        return;
      }
      mediaPickerState.items = Array.isArray(d.media) ? d.media : [];
      mediaError('');
      renderMediaGrid();
    }).catch(function () {
      if (grid) grid.innerHTML = '<div class="el-media-empty">媒体库加载失败：网络错误</div>';
      mediaError('媒体库加载失败');
    });
  }

  function closeMediaModal() {
    var modal = document.getElementById('el-media-modal');
    if (modal) modal.hidden = true;
    mediaPickerState.onPick = null;
  }

  function commitCanvasMediaEdit(ctx, mediaEl, info, newUrl) {
    if (ctx.node.type === 'html') {
      var root = ctx.htmlRoot;
      if (!root) return;
      // For picture elements, target the inner <img> for the path so the
      // server-side DOM node-path edit hits the right node.
      var targetForPath = mediaEl;
      if (info.tag === 'picture') {
        targetForPath = mediaEl.querySelector('img') || mediaEl;
      }
      var path = nodePathIn(root, targetForPath);
      if (!path) {
        toast('无法定位媒体节点，请在右侧 HTML 源码中替换', 'error');
        return;
      }
      var payload = { html: String((ctx.node.data && ctx.node.data.html) || ''), path: path, url: newUrl };
      if (info.srcset) payload.srcset = info.srcset;
      callHtmlTool('edit_media', payload).then(function (res) {
        var d = res.data || {};
        if (!res.ok || d.ok === false) {
          toast(d.error || d.message || '媒体替换失败', 'error');
          return;
        }
        var newHtml = String(d.html || '');
        applyField([ctx.id, 'data', 'html'], newHtml, { skipInspector: true, coalesceKey: 'canvas-media:' + ctx.id });
        var ta = document.querySelector('#el-props-body [data-el-prop="data"][data-el-key="html"]');
        if (ta) ta.value = newHtml;
        toast('媒体已替换', 'success');
      }).catch(function () {
        toast('媒体替换失败：网络错误', 'error');
      });
      return;
    }
    // For structured (non-HTML) blocks: try to find the matching field.
    // If the element is a <picture>, the field to update is the img's src
    // or srcset in the block data; fall back to the primary media URL.
    var field = findStructuredMediaField(ctx.node, info, newUrl);
    if (!field) {
      // For picture blocks with srcset data, try the srcset field directly
      if (info.tag === 'picture' && ctx.node.type === 'image') {
        field = { path: ['srcset'], value: newUrl + ' 1x' };
      }
    }
    if (!field) {
      toast('未找到该媒体对应字段，请在右侧面板修改', 'error');
      return;
    }
    applyField([ctx.id, 'data'].concat(field.path), field.value, { coalesceKey: 'canvas-media:' + ctx.id });
    toast('媒体已替换', 'success');
  }

  function findHoverMediaTarget(target, surface) {
    if (!target || !target.closest || !surface.contains(target)) return null;
    if (target.closest('.el-node-toolbar')) return null;
    var m = target.closest('img, video, source, audio, picture');
    if (m && surface.contains(m)) {
      // For <picture>, return the inner <img> so mediaInfoFromElement works
      if (m.tagName === 'PICTURE') {
        var inner = m.querySelector('img');
        if (inner && surface.contains(inner)) return inner;
        return m;
      }
      return m;
    }
    var cur = target.nodeType === 1 ? target : target.parentElement;
    var stop = target.closest('[data-blkref]') || surface;
    var seen = 0;
    while (cur && cur.nodeType === 1 && cur !== surface && seen < 8) {
      if (cur !== target) {
        var st = cur.getAttribute('style') || '';
        if (/background/i.test(st) && /url\(/i.test(st)) return cur;
      }
      if (cur === stop) break;
      cur = cur.parentElement;
      seen++;
    }
    var own = target.getAttribute ? (target.getAttribute('style') || '') : '';
    if (/background/i.test(own) && /url\(/i.test(own)) return target;
    return null;
  }

  function ensureMediaHoverBtn() {
    if (mediaHoverBtn && mediaHoverBtn.isConnected) return mediaHoverBtn;
    mediaHoverBtn = document.createElement('button');
    mediaHoverBtn.type = 'button';
    mediaHoverBtn.className = 'el-media-hover-btn';
    mediaHoverBtn.hidden = true;
    document.body.appendChild(mediaHoverBtn);
    mediaHoverBtn.addEventListener('mousedown', function (ev) { ev.preventDefault(); ev.stopPropagation(); });
    mediaHoverBtn.addEventListener('mouseenter', function () {
      if (mediaHoverTimer) { clearTimeout(mediaHoverTimer); mediaHoverTimer = null; }
    });
    mediaHoverBtn.addEventListener('mouseleave', function () { hideMediaHover(false); });
    mediaHoverBtn.addEventListener('click', function (ev) {
      ev.preventDefault();
      ev.stopPropagation();
      var el = mediaHoverEl;
      hideMediaHover(true);
      if (el) openCanvasMediaReplaceFor(el);
    });
    return mediaHoverBtn;
  }

  function hideMediaHover(immediate) {
    if (mediaHoverTimer) { clearTimeout(mediaHoverTimer); mediaHoverTimer = null; }
    var hideNow = function () {
      if (mediaHoverBtn) mediaHoverBtn.hidden = true;
      mediaHoverEl = null;
    };
    if (immediate) hideNow();
    else mediaHoverTimer = setTimeout(function () { hideNow(); mediaHoverTimer = null; }, 280);
  }

  function showMediaHoverFor(mediaEl) {
    if (!mediaEl) return;
    var info = mediaInfoFromElement(mediaEl);
    if (!info) return;
    var btn = ensureMediaHoverBtn();
    if (mediaHoverTimer) { clearTimeout(mediaHoverTimer); mediaHoverTimer = null; }
    mediaHoverEl = mediaEl;
    btn.textContent = info.kind === 'video' ? '替换视频' : (info.kind === 'background' ? '替换背景图' : (info.kind === 'audio' ? '替换音频' : '替换图片'));
    btn.hidden = false;
    var r = mediaEl.getBoundingClientRect();
    var left = Math.min(window.innerWidth - 104, Math.max(8, r.right - 88));
    var top = Math.max(8, r.top + 6);
    btn.style.left = left + 'px';
    btn.style.top = top + 'px';
  }

  function onCanvasMediaHoverMove(ev) {
    var surface = document.getElementById('el-canvas-surface');
    if (!surface || !ev.target || !surface.contains(ev.target)) return;
    var modal = document.getElementById('el-media-modal');
    if ((modal && !modal.hidden) || document.querySelector('.el-inline-edit')) {
      hideMediaHover(true);
      return;
    }
    var target = findHoverMediaTarget(ev.target, surface);
    if (target) showMediaHoverFor(target);
    else hideMediaHover(false);
  }

  function openCanvasMediaReplaceFor(mediaEl) {
    var ctx = blockContextFromElement(mediaEl);
    if (!ctx) return;
    var info = mediaInfoFromElement(mediaEl);
    if (!info) return;
    selectNode(ctx.id, ctx.node.type);
    hideMediaHover(true);
    openMediaPickerModal(info, function (newUrl) {
      commitCanvasMediaEdit(ctx, mediaEl, info, newUrl);
    });
  }

  function onCanvasMediaClick(ev) {
    var surface = document.getElementById('el-canvas-surface');
    if (!surface || !ev.target || !surface.contains(ev.target)) return;
    if (ev.target.closest && ev.target.closest('.el-node-toolbar')) return;
    var linkEl = ev.target.closest ? ev.target.closest('a[href]') : null;
    if (linkEl) ev.preventDefault();
    var mediaEl = findCanvasMediaTarget(ev.target);
    if (!mediaEl) {
      if (ev.detail >= 2) tryOpenCanvasTextEdit(ev);
      return;
    }
    var ctx = blockContextFromElement(mediaEl);
    if (!ctx) return;
    var info = mediaInfoFromElement(mediaEl);
    if (!info) return;
    ev.preventDefault();
    ev.stopPropagation();
    openCanvasMediaReplaceFor(mediaEl);
  }

  function renderInspector() {
    var empty = document.getElementById('el-props-empty');
    var body = document.getElementById('el-props-body');
    var tokensPanel = document.getElementById('el-tokens-panel');
    if (!empty || !body) return;
    if (state.panelTab === 'tokens') {
      empty.hidden = true;
      body.hidden = true;
      if (tokensPanel) {
        tokensPanel.hidden = false;
        renderTokensPanel();
      }
      return;
    }
    if (tokensPanel) tokensPanel.hidden = true;
    if (!state.selection) {
      empty.hidden = false;
      body.hidden = true;
      return;
    }
    var loc = findNodeLocation(state.doc, state.selection.id);
    if (!loc) {
      state.selection = null;
      state.selectedId = null;
      state.selectedType = null;
      empty.hidden = false;
      body.hidden = true;
      return;
    }
    var node = loc.node;
    var kind = loc.kind;
    var type = node.type || kind;
    var html = '<div class="el-inspector-head"><span class="el-inspector-type">' + escHtml(nodeTypeLabel(type)) + '</span><span class="el-inspector-id">' + escHtml(node.id || '') + '</span></div>';
    if (state.panelTab === 'style') html += renderStylePane(node, type);
    else if (state.panelTab === 'advanced') html += renderAdvancedPane(node, kind, type);
    else html += renderContentPane(node, kind, type);
    empty.hidden = true;
    body.hidden = false;
    body.innerHTML = html;
    updateNodeToolbar();
    if (type === 'html' && document.getElementById('el-html-slot-list')) {
      loadHtmlSlotsForNode(node);
    }
  }

  function parseWhenValue(raw) {
    var s = String(raw === undefined || raw === null ? '' : raw).trim();
    if (s === '') return null;
    if (s.indexOf('soul:') === 0) return s;
    try {
      var v = JSON.parse(s);
      return (v && typeof v === 'object' && !Array.isArray(v)) ? v : undefined;
    } catch (e) { return undefined; }
  }

  function parseJsonObjectValue(raw) {
    var s = String(raw === undefined || raw === null ? '' : raw).trim();
    if (s === '') return null;
    try {
      var v = JSON.parse(s);
      return (v && typeof v === 'object' && !Array.isArray(v)) ? v : undefined;
    } catch (e) { return undefined; }
  }

  function onInspectorValue(ev) {
    var t = ev.target;
    if (!t || !t.closest) return;
    var ctrl = t.closest('[data-el-prop]');
    if (!ctrl) return;
    var prop = ctrl.getAttribute('data-el-prop');
    var key = ctrl.getAttribute('data-el-key') || '';
    var fieldType = ctrl.getAttribute('data-field-type') || t.type || 'text';
    var value;
    if (ctrl.hasAttribute('data-el-multi')) {
      value = $all('[data-el-multi-option]', ctrl).filter(function (x) { return !!x.checked; }).map(function (x) { return x.value; });
    } else if (t.type === 'checkbox') value = t.checked;
    else if (t.type === 'number' || t.type === 'range' || fieldType === 'number') value = t.value === '' ? '' : Number(t.value);
    else value = t.value;
    try {
      if (prop === 'data' || prop === 'settings' || prop === 'style') {
        if (prop === 'style') {
          if (state.device === 'desktop') applyField(['style', key], value, { skipInspector: true, coalesceKey: 'style:' + key });
          else applyField(['responsive', state.device, key], value, { skipInspector: true, coalesceKey: 'style:' + state.device + ':' + key });
        } else if (fieldType === 'list') {
          var listVal = parseJsonArrayValue(value);
          if (listVal === undefined) {
            toast('列表字段必须是 JSON 数组', 'error');
            return;
          }
          applyField([prop, key], listVal, { skipInspector: true, coalesceKey: prop + ':' + key });
        } else {
          applyField([prop, key], value, { skipInspector: true, coalesceKey: prop + ':' + key });
        }
        return;
      }
      if (prop === 'width') {
        applyField('width', value, { skipInspector: true, coalesceKey: 'width' });
        return;
      }
      if (prop === 'template_id') {
        applyField('template_id', value, { skipInspector: true, coalesceKey: 'template_id' });
        return;
      }
      if (prop === 'when') {
        var whenVal = parseWhenValue(value);
        if (whenVal === undefined) {
          toast('when 条件格式不合法（需 JSON 对象或 soul:xxx）', 'error');
          return;
        }
        applyField('when', whenVal, { skipInspector: true, coalesceKey: 'when' });
        return;
      }
      if (prop === 'bindings') {
        var bVal = parseJsonObjectValue(value);
        if (bVal === undefined) {
          toast('bindings 必须是 JSON 对象', 'error');
          return;
        }
        if (bVal && Object.keys(bVal).length === 0) bVal = null;
        applyField('bindings', bVal, { skipInspector: true, coalesceKey: 'bindings' });
        return;
      }
    } catch (e) {
      toast('属性更新失败', 'error');
    }
  }

  function parseJsonArrayValue(raw) {
    var s = String(raw === undefined || raw === null ? '' : raw).trim();
    if (s === '') return [];
    try {
      var v = JSON.parse(s);
      return Array.isArray(v) ? v : undefined;
    } catch (e) { return undefined; }
  }

  /* ---------------- 模板属性（名称/类型/状态/优先级/条件） ---------------- */

  function collectTemplateMeta() {
    var form = document.getElementById('el-template-meta-form');
    if (!form) return null;
    var meta = {};
    $all('[data-meta-key]', form).forEach(function (el) {
      var k = el.getAttribute('data-meta-key');
      if (k === 'priority') meta[k] = Number(el.value) || 0;
      else meta[k] = el.value;
    });
    var raw = String(meta.conditions_json === undefined ? '{}' : meta.conditions_json).trim();
    delete meta.conditions_json;
    var cond = {};
    if (raw !== '') {
      try {
        cond = JSON.parse(raw);
        if (!cond || typeof cond !== 'object' || Array.isArray(cond)) {
          return { ok: false, error: '显示条件必须是 JSON 对象' };
        }
      } catch (e) {
        return { ok: false, error: '显示条件 JSON 不合法' };
      }
    }
    meta.conditions = cond;
    if (!String(meta.name || '').trim()) return { ok: false, error: '请填写模板名称' };
    return { ok: true, meta: meta };
  }

  /* ---------------- 服务端修订（历史版本） ---------------- */

  function serverRevisionTarget() {
    if (state.mode === 'entry_blocks') {
      var eid = entryId();
      return eid ? { type: 'entry_blocks', id: eid } : null;
    }
    if (state.mode === 'page_design') {
      var pid = state.entity && state.entity.id ? String(state.entity.id) : '';
      return pid ? { type: 'page_design', id: pid } : null;
    }
    if (state.mode === 'template_library' || state.mode === 'theme_template') {
      var tid = state.entity && state.entity.id ? String(state.entity.id) : '';
      return tid ? { type: 'template', id: tid } : null;
    }
    return null;
  }

  function loadServerRevisions() {
    var target = serverRevisionTarget();
    var url = cfg.revisionsUrl || baseUrl('/elementor/revisions');
    if (!target || !url) return Promise.resolve([]);
    var box = document.getElementById('el-history-list');
    return apiGet(url + '?target_type=' + encodeURIComponent(target.type) + '&target_id=' + encodeURIComponent(target.id)).then(function (res) {
      var d = res.data || {};
      var rows = Array.isArray(d.revisions) ? d.revisions : [];
      if (!box) return rows;
      var html = box.innerHTML;
      if (rows.length) {
        html += '<div class="el-history-section-title">服务端修订（最近 20 条）</div>';
        rows.forEach(function (r) {
          var label = r.label ? ' · ' + escHtml(r.label) : '';
          html += '<div class="el-history-server-row">'
            + '<span class="el-history-meta">rev ' + escHtml(String(r.rev)) + label + ' · ' + escHtml(String(r.created_at || '')) + '</span>'
            + '<button type="button" class="el-mini-btn" data-history-restore="' + escAttr(r.id) + '" data-target-type="' + escAttr(target.type) + '" data-target-id="' + escAttr(target.id) + '">恢复</button>'
            + '</div>';
        });
      } else {
        html += '<div class="el-history-section-title">服务端修订</div><div class="el-placeholder">暂无服务端修订</div>';
      }
      box.innerHTML = html;
      return rows;
    }).catch(function () {
      return [];
    });
  }

  function restoreServerRevision(rid, targetType, targetId) {
    if (!rid || !targetType || !targetId) return;
    var url = baseUrl('/elementor/revisions/' + encodeURIComponent(rid) + '/restore');
    apiPost(url, { target_type: targetType, target_id: targetId, _csrf: cfg.csrf || '' }).then(function (res) {
      var d = res.data || {};
      if (!res.ok || d.ok === false) {
        toast(d.error || d.message || '恢复修订失败', 'error');
        return;
      }
      toast('修订已恢复，正在刷新…', 'success');
      setTimeout(function () { window.location.reload(); }, 500);
    }).catch(function () {
      toast('恢复修订失败', 'error');
    });
  }

  /* ---------------- 浮动工具条 / 顶部增强 ---------------- */

  function ensureNodeToolbar() {
    var canvas = document.getElementById('el-canvas');
    if (!canvas) return null;
    var bar = document.getElementById('el-node-toolbar');
    if (!bar) {
      bar = document.createElement('div');
      bar.id = 'el-node-toolbar';
      bar.className = 'el-node-toolbar el-floating-toolbar';
      bar.hidden = true;
      var entry = entryId();
      bar.innerHTML = '<button type="button" class="el-icon-btn" data-node-action="move-up" title="上移">↑</button>'
        + '<button type="button" class="el-icon-btn" data-node-action="move-down" title="下移">↓</button>'
        + '<button type="button" class="el-icon-btn" data-node-action="duplicate" title="复制">复制</button>'
        + '<button type="button" class="el-icon-btn" data-node-action="delete" title="删除">删除</button>'
        + '<button type="button" class="el-icon-btn" data-node-action="save-template" title="存为模板">存为模板</button>'
        + (entry ? '<button type="button" class="el-icon-btn" data-node-action="variants" title="组件变体">变体</button>'
          + '<button type="button" class="el-icon-btn" data-node-action="ai" title="AI 改写">AI</button>' : '');
      canvas.appendChild(bar);
    }
    return bar;
  }

  function updateNodeToolbar() {
    var bar = ensureNodeToolbar();
    if (!bar) return;
    if (!state.selection) {
      bar.hidden = true;
      return;
    }
    var target = findNodeElement(state.selection.id);
    var loc = findNodeLocation(state.doc, state.selection.id);
    if (!target || !loc) {
      bar.hidden = true;
      return;
    }
    var list = loc.kind === 'section' ? state.doc.sections : (loc.kind === 'column' ? loc.section.columns : loc.list);
    var up = bar.querySelector('[data-node-action="move-up"]');
    var down = bar.querySelector('[data-node-action="move-down"]');
    if (up) up.disabled = loc.index <= 0;
    if (down) down.disabled = loc.index >= (list ? list.length - 1 : 0);
    bar.hidden = false;
    var canvas = document.getElementById('el-canvas');
    var cr = canvas ? canvas.getBoundingClientRect() : { left: 0, top: 0, width: 600 };
    var tr = target.getBoundingClientRect();
    var left = Math.max(8, Math.min(tr.left - cr.left, Math.max(8, cr.width - 280)));
    var top = Math.max(42, tr.top - cr.top - 34);
    bar.style.left = left + 'px';
    bar.style.top = top + 'px';
    var entry = entryId();
    var vBtn = bar.querySelector('[data-node-action="variants"]');
    var aBtn = bar.querySelector('[data-node-action="ai"]');
    if (vBtn) vBtn.hidden = !(entry && loc.kind !== 'section' && loc.kind !== 'column');
    if (aBtn) aBtn.hidden = !(entry && (loc.kind === 'container' || isWidgetType(loc.kind)));
  }

  function enhanceTopbar() {
    var tools = document.querySelector('#el-topbar .el-topbar-tools');
    if (!tools || tools.querySelector('[data-el-action="history-open"]')) return;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'el-icon-btn';
    btn.setAttribute('data-el-action', 'history-open');
    btn.title = '历史版本';
    btn.textContent = '历史';
    var saveBtn = tools.querySelector('[data-el-action="save"]');
    if (saveBtn) tools.insertBefore(btn, saveBtn);
    else tools.appendChild(btn);
  }

  /* ---------------- 拖拽 / 放置指示 ---------------- */

  function clearDropClasses() {
    var surface = document.getElementById('el-canvas-surface');
    if (!surface) return;
    $all('.is-drop-before, .is-drop-after, .is-drop-target, .el-drop-indicator, .el-drag-over', surface).forEach(function (el) {
      el.classList.remove('is-drop-before', 'is-drop-after', 'is-drop-target', 'el-drop-indicator', 'el-drag-over');
    });
    surface.classList.remove('el-drag-over', 'is-drop-target');
    state._drop = null;
  }

  function readDragPayload(ev) {
    var dt = ev.dataTransfer;
    if (!dt) return null;
    var widget = dt.getData('text/x-elementor-widget');
    if (widget) return { type: 'widget', value: widget };
    var tpl = dt.getData('text/x-elementor-template');
    if (tpl) return { type: 'template', value: tpl };
    var node = dt.getData('text/x-elementor-node');
    if (node) return { type: 'node', value: node };
    return null;
  }

  function resolveDropTarget(ev) {
    var surface = document.getElementById('el-canvas-surface');
    if (!surface) return null;
    var targetEl = ev.target && ev.target.closest ? ev.target.closest('[data-el-id], [data-blkref]') : null;
    if (!targetEl || !surface.contains(targetEl)) {
      return { parentId: null, index: null, el: surface, mode: 'root' };
    }
    var id = targetEl.getAttribute('data-el-id') || targetEl.getAttribute('data-blkref') || '';
    var loc = findNodeLocation(state.doc, id);
    if (!loc) return { parentId: null, index: null, el: surface, mode: 'root' };
    if (loc.kind === 'section' || loc.kind === 'column' || loc.kind === 'container' || loc.kind === 'loop') {
      return { parentId: id, index: null, el: targetEl, mode: 'inside' };
    }
    var rect = targetEl.getBoundingClientRect();
    var after = ev.clientY > rect.top + rect.height / 2;
    return { parentId: loc.parentId, index: loc.index + (after ? 1 : 0), el: targetEl, mode: after ? 'after' : 'before' };
  }

  function markDropTarget(drop) {
    clearDropClasses();
    if (!drop) return;
    state._drop = drop;
    if (drop.el) {
      drop.el.classList.add('el-drop-indicator');
      if (drop.mode === 'inside') drop.el.classList.add('is-drop-target');
      else if (drop.mode === 'root') drop.el.classList.add('is-drop-target', 'el-drag-over');
      else drop.el.classList.add(drop.mode === 'after' ? 'is-drop-after' : 'is-drop-before');
    }
  }

  function onDragStart(ev) {
    var t = ev.target;
    if (!t || !t.closest || !ev.dataTransfer) return;
    var widgetEl = t.closest('[data-add-widget]');
    if (widgetEl) {
      ev.dataTransfer.setData('text/x-elementor-widget', widgetEl.getAttribute('data-add-widget'));
      ev.dataTransfer.effectAllowed = 'copy';
      widgetEl.classList.add('is-dragging');
      return;
    }
    var tplEl = t.closest('[data-template-id]');
    if (tplEl) {
      ev.dataTransfer.setData('text/x-elementor-template', tplEl.getAttribute('data-template-id'));
      ev.dataTransfer.effectAllowed = 'copy';
      tplEl.classList.add('is-dragging');
      return;
    }
    var surface = document.getElementById('el-canvas-surface');
    var nodeEl = surface && t.closest ? t.closest('[data-el-id], [data-blkref]') : null;
    if (nodeEl && surface.contains(nodeEl)) {
      var id = nodeEl.getAttribute('data-el-id') || nodeEl.getAttribute('data-blkref') || '';
      if (id) {
        ev.dataTransfer.setData('text/x-elementor-node', id);
        ev.dataTransfer.effectAllowed = 'move';
        nodeEl.classList.add('is-dragging');
      }
    }
  }

  function onDragOver(ev) {
    var canvas = document.getElementById('el-canvas');
    if (!canvas || !ev.target || !canvas.contains(ev.target)) return;
    var payload = readDragPayload(ev);
    if (!payload) {
      // dragover 期间部分浏览器不暴露 data，但 types 可见
      var types = ev.dataTransfer && ev.dataTransfer.types ? Array.prototype.slice.call(ev.dataTransfer.types) : [];
      if (types.indexOf('text/x-elementor-widget') === -1 && types.indexOf('text/x-elementor-template') === -1 && types.indexOf('text/x-elementor-node') === -1) return;
    }
    ev.preventDefault();
    if (ev.dataTransfer) ev.dataTransfer.dropEffect = payload && payload.type === 'node' ? 'move' : 'copy';
    markDropTarget(resolveDropTarget(ev));
  }

  function onDrop(ev) {
    var canvas = document.getElementById('el-canvas');
    if (!canvas || !ev.target || !canvas.contains(ev.target)) return;
    ev.preventDefault();
    var payload = readDragPayload(ev);
    var drop = resolveDropTarget(ev) || { parentId: null, index: null, mode: 'root' };
    clearDropClasses();
    if (!payload) return;
    if (payload.type === 'widget') {
      var node = makeNodeForType(payload.value);
      if (!node) return;
      addNode(drop.parentId, node, drop.index);
      return;
    }
    if (payload.type === 'template') {
      insertTemplate(payload.value, false, drop);
      return;
    }
    if (payload.type === 'node') {
      if (drop.mode === 'root') moveNode(payload.value, null, null);
      else moveNode(payload.value, drop.parentId, drop.index);
    }
  }

  function onDragEnd() {
    clearDropClasses();
    $all('.is-dragging').forEach(function (n) { n.classList.remove('is-dragging'); });
  }

  /* ---------------- 高级事件绑定 ---------------- */

  function handleNodeAction(action, id) {
    if (!id) return;
    if (action === 'move-up') moveRelative(id, -1);
    else if (action === 'move-down') moveRelative(id, 1);
    else if (action === 'duplicate') duplicateNode(id);
    else if (action === 'delete') removeNode(id);
    else if (action === 'save-template') openSaveTemplateModal();
    else if (action === 'variants') {
      state.panelTab = 'advanced';
      $all('[data-el-tab]').forEach(function (b) { b.classList.toggle('is-active', b.getAttribute('data-el-tab') === 'advanced'); });
      renderInspector();
      if (isWidgetType(state.selectedType || '')) previewVariants(id);
    } else if (action === 'ai') {
      state.panelTab = 'advanced';
      $all('[data-el-tab]').forEach(function (b) { b.classList.toggle('is-active', b.getAttribute('data-el-tab') === 'advanced'); });
      renderInspector();
      var prompt = document.getElementById('el-ai-prompt');
      if (prompt) prompt.focus();
    }
  }

  function bindAdvancedEvents() {
    var app = document.getElementById('el-app');
    if (!app) return;
    bindColorPickers(app);
    var canvasSurface = document.getElementById('el-canvas-surface');
    if (canvasSurface && !canvasSurface.__elDirectEditBound) {
      canvasSurface.__elDirectEditBound = true;
      canvasSurface.addEventListener('click', onCanvasMediaClick, true);
      canvasSurface.addEventListener('dblclick', onCanvasTextDblClick, true);
      canvasSurface.addEventListener('dragstart', function (ev) {
        var t = ev.target;
        if (!t || !t.closest) return;
        // 画布内容里的文字/图片/链接不允许发起原生拖拽，避免抢走双击改字与点击换媒体
        if (t.closest('.blk-wrap, .blk-html, .blk, img, video, source, audio, a')) {
          ev.preventDefault();
          ev.stopPropagation();
        }
      }, true);
      canvasSurface.addEventListener('mousemove', onCanvasMediaHoverMove);
      canvasSurface.addEventListener('mouseleave', function () { hideMediaHover(false); });
    }
    if (!window.__elCanvasHoverBound) {
      window.__elCanvasHoverBound = true;
      window.addEventListener('scroll', function () { hideMediaHover(true); }, true);
    }
    if (!window.__elMediaEscBound) {
      window.__elMediaEscBound = true;
      document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
          var m = document.getElementById('el-media-modal');
          if (m && !m.hidden) {
            ev.preventDefault();
            closeMediaModal();
          }
        }
      });
    }

    app.addEventListener('click', function (ev) {
      var t = ev.target;
      if (!t || !t.closest) return;

      var restoreEl = t.closest('[data-history-restore]');
      if (restoreEl) {
        ev.preventDefault();
        restoreServerRevision(
          restoreEl.getAttribute('data-history-restore'),
          restoreEl.getAttribute('data-target-type') || '',
          restoreEl.getAttribute('data-target-id') || ''
        );
        return;
      }
      var addEl = t.closest('[data-add-widget]');
      if (addEl && t.closest('#el-panel-left')) {
        var node = makeNodeForType(addEl.getAttribute('data-add-widget'));
        if (!node) return;
        var target = autoInsertTarget();
        addNode(target.parentId, node, target.index);
        return;
      }
      var repBtn = t.closest('[data-repeater-add],[data-repeater-del],[data-repeater-up],[data-repeater-down]');
      if (repBtn) {
        ev.preventDefault();
        var rep = repBtn.closest('[data-el-repeater]');
        if (!rep) return;
        var repProp = rep.getAttribute('data-el-prop') || 'data';
        var repKey = rep.getAttribute('data-el-key') || '';
        var items = readRepeaterItems(rep);
        var rowEl = repBtn.closest('[data-repeater-item]');
        var rows = $all('.el-repeater-item', rep);
        var idx = rowEl ? rows.indexOf(rowEl) : -1;
        var maxItems = Number(rep.getAttribute('data-max-items')) || 20;
        if (repBtn.hasAttribute('data-repeater-add')) {
          if (items.length >= maxItems) { toast('最多 ' + maxItems + ' 项', 'error'); return; }
          var emptyItem = {};
          var locSel = state.selection ? findNodeLocation(state.doc, state.selection.id) : null;
          var wdef = locSel && locSel.node && state.config && state.config.widgets ? state.config.widgets[locSel.node.type || ''] : null;
          var fdef = wdef && Array.isArray(wdef.fields) ? wdef.fields.filter(function (f) { return f.key === repKey; })[0] : null;
          (fdef && Array.isArray(fdef.item) ? fdef.item : []).forEach(function (sub) {
            if (sub.type === 'select' && sub.options) {
              var ks = Object.keys(sub.options);
              if (ks.length) emptyItem[sub.key] = ks[0];
            }
          });
          items.push(emptyItem);
        } else if (idx < 0) {
          return;
        } else if (repBtn.hasAttribute('data-repeater-del')) {
          items.splice(idx, 1);
        } else if (repBtn.hasAttribute('data-repeater-up')) {
          if (idx <= 0) return;
          var prev = items[idx - 1]; items[idx - 1] = items[idx]; items[idx] = prev;
        } else if (repBtn.hasAttribute('data-repeater-down')) {
          if (idx >= items.length - 1) return;
          var nextItem = items[idx + 1]; items[idx + 1] = items[idx]; items[idx] = nextItem;
        }
        if (repProp === 'style') applyField(['style', repKey], items, { coalesceKey: 'repeater:' + repProp + ':' + repKey });
        else applyField([repProp, repKey], items, { coalesceKey: 'repeater:' + repProp + ':' + repKey });
        return;
      }
      var insEl = t.closest('[data-insert-template]');
      if (insEl) {
        insertTemplate(insEl.getAttribute('data-insert-template'), false);
        return;
      }
      var detEl = t.closest('[data-detach-template]');
      if (detEl) {
        insertTemplate(detEl.getAttribute('data-detach-template'), true);
        return;
      }
      var presetEl = t.closest('[data-insert-preset]');
      if (presetEl) {
        insertPreset(presetEl.getAttribute('data-insert-preset'));
        return;
      }
      var delTplEl = t.closest('[data-delete-template]');
      if (delTplEl) {
        deleteTemplateFromLibrary(delTplEl.getAttribute('data-delete-template'));
        return;
      }
      var navAction = t.closest('[data-nav-action]');
      if (navAction) {
        ev.preventDefault();
        var navItem = navAction.closest('[data-nav-id]');
        var navId = navItem ? navItem.getAttribute('data-nav-id') : '';
        var na = navAction.getAttribute('data-nav-action');
        if (na === 'toggle' && navId) {
          state.collapsed[navId] = !state.collapsed[navId];
          renderStructurePanel();
        } else if (na === 'up') moveRelative(navId, -1);
        else if (na === 'down') moveRelative(navId, 1);
        else if (na === 'duplicate') duplicateNode(navId);
        else if (na === 'delete') removeNode(navId);
        return;
      }
      var nodeAction = t.closest('[data-node-action]');
      if (nodeAction) {
        ev.preventDefault();
        ev.stopPropagation();
        handleNodeAction(nodeAction.getAttribute('data-node-action'), state.selectedId);
        return;
      }
      var actionEl = t.closest('[data-el-action]');
      if (actionEl) {
        var action = actionEl.getAttribute('data-el-action');
        if (action === 'variant-preview') { ev.preventDefault(); previewVariants(state.selectedId); return; }
        if (action === 'variant-create') { ev.preventDefault(); openVariantModal(); return; }
        if (action === 'ai-rewrite') { ev.preventDefault(); runAiRewrite(actionEl.getAttribute('data-ai-act') || 'polish'); return; }
        if (action === 'ai-generate') { ev.preventDefault(); runAiGenerate(); return; }
        if (action === 'html-scan') { ev.preventDefault(); scanSelectedHtml(); return; }
        if (action === 'html-fix') { ev.preventDefault(); fixSelectedHtml(); return; }
        if (action === 'html-asset-replace') { ev.preventDefault(); replaceSelectedHtmlAsset(actionEl); return; }
        if (action === 'html-slots-apply') { ev.preventDefault(); applyHtmlSlotEdits(); return; }
        if (action === 'html-slots-refresh') { ev.preventDefault(); refreshHtmlSlots(); return; }
        if (action === 'save-tokens') { ev.preventDefault(); saveTokensPanel(); return; }
        if (action === 'history-open') {
          ev.preventDefault();
          var drawer = document.getElementById('el-history-drawer');
          if (drawer) drawer.hidden = false;
          renderHistoryList();
          loadServerRevisions();
          return;
        }
        if (action === 'history-close') {
          var d2 = document.getElementById('el-history-drawer');
          if (d2) d2.hidden = true;
          return;
        }
      }
    });

    var inspector = document.getElementById('el-inspector');
    if (inspector) {
      var onInspectorEvent = function (ev) {
        var t = ev.target;
        if (t && t.closest && t.closest('[data-el-repeater]')) return;
        var ctrl = t && t.closest ? t.closest('[data-el-prop]') : null;
        if (!ctrl) return;
        var prop = ctrl.getAttribute('data-el-prop');
        if (ev.type === 'input' && (prop === 'when' || prop === 'bindings')) return;
        onInspectorValue(ev);
      };
      var onRepeaterEvent = function (ev) {
        var t = ev.target;
        if (!t || !t.closest) return;
        var rep = t.closest('[data-el-repeater]');
        if (!rep) return;
        var repProp = rep.getAttribute('data-el-prop') || 'data';
        var repKey = rep.getAttribute('data-el-key') || '';
        var items = readRepeaterItems(rep);
        if (repProp === 'style') applyField(['style', repKey], items, { skipInspector: true, coalesceKey: 'repeater:' + repProp + ':' + repKey });
        else applyField([repProp, repKey], items, { skipInspector: true, coalesceKey: 'repeater:' + repProp + ':' + repKey });
      };
      inspector.addEventListener('input', onInspectorEvent);
      inspector.addEventListener('change', onInspectorEvent);
      inspector.addEventListener('input', onRepeaterEvent);
      inspector.addEventListener('change', onRepeaterEvent);
    }
    app.addEventListener('change', function (ev) {
      var t = ev.target;
      if (!t || !t.matches || !t.matches('[data-html-asset-pick]')) return;
      var assetEl = t.closest('[data-html-asset]');
      var inp = assetEl && assetEl.querySelector('[data-html-asset-new]');
      if (!inp) return;
      if (t.value === '__custom') {
        inp.value = '';
        inp.focus();
      } else if (t.value) {
        inp.value = t.value;
      }
    });

    var tokensPanel = document.getElementById('el-tokens-panel');
    if (tokensPanel) {
      tokensPanel.addEventListener('change', function (ev) {
        if (ev.target && ev.target.matches && ev.target.matches('[data-el-token-scope]')) {
          state.tokenScope = ev.target.value === 'doc' ? 'doc' : 'site';
          renderTokensPanel();
        }
      });
    }

    var widgetSearch = document.getElementById('el-widget-search');
    if (widgetSearch) {
      widgetSearch.addEventListener('input', function () {
        var q = String(widgetSearch.value || '').trim().toLowerCase();
        $all('#el-widgets-list .el-widget-card').forEach(function (card) {
          var hay = (card.textContent + ' ' + (card.getAttribute('data-tip-title') || '') + ' ' + (card.getAttribute('data-tip-desc') || '')).toLowerCase();
          card.style.display = (!q || hay.indexOf(q) !== -1) ? '' : 'none';
        });
        $all('#el-widgets-list .el-widget-group').forEach(function (group) {
          var any = $all('.el-widget-card', group).some(function (c) { return c.style.display !== 'none'; });
          group.style.display = any ? '' : 'none';
        });
      });
    }
    var templateSearch = document.getElementById('el-template-search');
    if (templateSearch) {
      templateSearch.addEventListener('input', function () {
        var q = String(templateSearch.value || '').trim().toLowerCase();
        $all('#el-template-library .el-template-card').forEach(function (card) {
          card.style.display = (!q || card.textContent.toLowerCase().indexOf(q) !== -1) ? '' : 'none';
        });
      });
    }

    app.addEventListener('dragstart', onDragStart);
    app.addEventListener('dragover', onDragOver);
    app.addEventListener('drop', onDrop);
    app.addEventListener('dragend', onDragEnd);
    app.addEventListener('dragleave', function (ev) {
      if (!ev.relatedTarget) clearDropClasses();
    });

    window.addEventListener('resize', updateNodeToolbar);
    document.addEventListener('keydown', function (ev) {
      if (!state.selection) return;
      var tag = ev.target && ev.target.tagName ? String(ev.target.tagName).toLowerCase() : '';
      if (tag === 'input' || tag === 'textarea' || tag === 'select' || (ev.target && ev.target.isContentEditable)) return;
      if (ev.altKey && ev.key === 'ArrowUp') {
        ev.preventDefault();
        moveRelative(state.selectedId, -1);
        return;
      }
      if (ev.altKey && ev.key === 'ArrowDown') {
        ev.preventDefault();
        moveRelative(state.selectedId, 1);
        return;
      }
      if ((ev.ctrlKey || ev.metaKey) && (ev.key || '').toLowerCase() === 'd') {
        ev.preventDefault();
        duplicateNode(state.selectedId);
        return;
      }
      if (ev.key === 'Delete' || ev.key === 'Backspace') {
        ev.preventDefault();
        removeNode(state.selectedId);
      }
    });
    wipeToolbars();
  }

  function wipeToolbars() {
    // 保留单一工具栏节点（重复初始化时清理）
    $all('#el-node-toolbar').forEach(function (b, idx) { if (idx > 0) b.remove(); });
    updateNodeToolbar();
  }

  actions.confirmSaveTemplate = function () {
    var nameInput = document.getElementById('el-tpl-name');
    var typeInput = document.getElementById('el-tpl-type');
    var scopeInput = document.getElementById('el-tpl-scope');
    saveAsTemplate({
      name: nameInput ? nameInput.value : '',
      type: typeInput ? typeInput.value : 'section',
      scope: scopeInput ? scopeInput.value : 'doc'
    }).then(function (r) {
      if (r && r.ok) closeSaveTemplateModal();
    });
  };
  actions.addNode = addNode;
  actions.moveNode = moveNode;
  actions.removeNode = removeNode;
  actions.duplicateNode = duplicateNode;
  actions.applyField = applyField;
  actions.saveAsTemplate = saveAsTemplate;
  actions.insertTemplate = insertTemplate;
  actions.previewVariants = previewVariants;
  actions.runAiGenerate = runAiGenerate;
  actions.openVariantModal = openVariantModal;
  actions.moveRelative = moveRelative;

  function init() {
    var app = document.getElementById('el-app');
    if (!app) return;
    decorateCanvas();
    bindEvents();
    bindAdvancedEvents();
    bindWidgetTooltips();
    enhanceTopbar();
    updateTopbar();
    setStatus('已保存', 'saved');
    loadConfig();
    if (!document.querySelector('#el-canvas-surface [data-el-id], #el-canvas-surface [data-blkref]')) {
      scheduleCanvasRefresh(true);
    }
  }

  window.ElementorEditor = {
    state: state,
    actions: actions,
    getDoc: function () { return state.doc; },
    getSelection: function () { return state.selection; },
    save: save,
    undo: undo,
    redo: redo,
    refreshCanvas: refreshCanvas,
    applyDevice: applyDevice,
    selectNode: selectNode,
    addNode: function (parentId, node, index) { return addNode(parentId, node, index); },
    moveNode: function (id, parentId, index) { return moveNode(id, parentId, index); },
    removeNode: function (id) { return removeNode(id); },
    duplicateNode: function (id) { return duplicateNode(id); },
    applyField: function (path, value, opts) { return applyField(path, value, opts); },
    setDevice: applyDevice,
    saveAsTemplate: saveAsTemplate,
    insertTemplate: insertTemplate,
    openPreview: openPreview,
    closePreview: closePreview,
    toast: toast,
    openMediaPicker: function (info, onPick) { return openMediaPickerModal(info, onPick); }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
