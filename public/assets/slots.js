/* ============================================================
 * 元素化编辑（命名槽位）：拉取 /slots → 渲染可编辑字段 + 实时预览 + 保存写回
 * 依赖 window.__SLOT_EDITOR = { siteSlug, entryId, csrf }
 * 无构建链，原生 JS；仅改 data-as-slot 锚定的叶子/a/img，其余 HTML 原样。
 * ============================================================ */
(function () {
  'use strict';
  var cfg = window.__SLOT_EDITOR || {};
  if (!cfg.entryId || !cfg.siteSlug) return;

  var base = '/admin/s/' + encodeURIComponent(cfg.siteSlug) + '/entries/' + encodeURIComponent(cfg.entryId);
  var rev = 0;
  var slots = [];
  var saving = false;

  var root = document.getElementById('slot-editor');
  if (!root) return;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function hint(html) {
    root.innerHTML = '<div class="slot-editor-hint">' + esc(html) + '</div>';
  }

  function loadSlots() {
    fetch(base + '/slots', {
      method: 'GET',
      headers: { 'Accept': 'application/json', 'X-Elementor': '1' },
      credentials: 'same-origin'
    }).then(function (r) {
      if (r.status === 401) {
        hint('未登录或登录已过期');
        return null;
      }
      return r.json();
    }).then(function (d) {
      if (!d) return;
      if (!d.ok) {
        hint(d.error || '加载可编辑元素失败');
        return;
      }
      slots = Array.isArray(d.slots) ? d.slots : [];
      rev = Number(d.rev) || 0;
      render();
    }).catch(function () {
      hint('网络错误，加载失败');
    });
  }

  function fieldInput(s) {
    var val = esc(s.value == null ? '' : s.value);
    var id = 'slot-in-' + esc(s.key);
    if (s.kind === 'link') {
      return '<label class="slot-fld">' +
        '<span class="slot-fld-label">' + esc(s.label || s.key) + '（文字）</span>' +
        '<input type="text" class="slot-in" data-slot="' + esc(s.key) + '" data-part="text" value="' + esc(s.text || s.value) + '">' +
        '<span class="slot-fld-label">' + esc(s.label || s.key) + '（链接）</span>' +
        '<input type="text" class="slot-in" data-slot="' + esc(s.key) + '" data-part="href" value="' + val + '"></label>';
    }
    if (s.kind === 'image') {
      return '<label class="slot-fld">' +
        '<span class="slot-fld-label">' + esc(s.label || s.key) + '（图片地址）</span>' +
        '<input type="text" class="slot-in" data-slot="' + esc(s.key) + '" data-part="src" value="' + val + '">' +
        '<span class="slot-fld-label">' + esc(s.label || s.key) + '（替代文字 alt）</span>' +
        '<input type="text" class="slot-in" data-slot="' + esc(s.key) + '" data-part="alt" value=""></label>';
    }
    return '<label class="slot-fld"><span class="slot-fld-label">' + esc(s.label || s.key) + '</span>' +
      '<input type="text" class="slot-in" data-slot="' + esc(s.key) + '" data-part="text" value="' + val + '"></label>';
  }

  function render() {
    if (slots.length === 0) {
      hint('这条正文里没有提取到可编辑元素（可能不是 .h5l-* 结构，或全是嵌套标签）。');
      return;
    }
    var html = '<div class="slot-list">';
    slots.forEach(function (s) {
      html += fieldInput(s);
    });
    html += '</div>' +
      '<div class="slot-actions">' +
      '<button type="button" class="btn btn-sm" id="slot-save">保存草稿</button>' +
      '<button type="button" class="btn btn-sm btn-primary" id="slot-publish">保存并发布</button>' +
      '<button type="button" class="btn btn-sm" id="slot-reload">重新提取</button>' +
      '<span class="slot-msg" id="slot-msg"></span>' +
      '</div>';
    root.innerHTML = html;
    bind();
  }

  function bind() {
    var saveBtn = document.getElementById('slot-save');
    var pubBtn = document.getElementById('slot-publish');
    var reloadBtn = document.getElementById('slot-reload');
    if (reloadBtn) reloadBtn.addEventListener('click', function () { loadSlots(); });
    if (saveBtn) saveBtn.addEventListener('click', function () { save(false); });
    if (pubBtn) pubBtn.addEventListener('click', function () { save(true); });
  }

  function collectValues() {
    var values = {};
    root.querySelectorAll('.slot-in').forEach(function (inp) {
      var key = inp.getAttribute('data-slot');
      var part = inp.getAttribute('data-part') || 'text';
      if (!key) return;
      if (!values[key]) values[key] = {};
      values[key][part] = inp.value;
    });
    // text 类把 {text} 压成字符串（与后端契约一致）
    slots.forEach(function (s) {
      var v = values[s.key];
      if (!v) return;
      if (s.kind === 'text' && !s.attrs) {
        values[s.key] = String(v.text == null ? '' : v.text);
      } else if (s.kind === 'link') {
        if (v.text == null && v.href == null) delete values[s.key];
      }
    });
    return values;
  }

  function save(publishDraft) {
    if (saving) return;
    var publish = publishDraft === true;
    var values = collectValues();
    var keys = Object.keys(values).filter(function (k) { return typeof values[k] === 'object' ? Object.keys(values[k]).length > 0 : values[k] !== ''; });
    if (keys.length === 0) {
      setMsg('没有改动可保存', '');
      return;
    }
    saving = true;
    setMsg('保存中…', '');
    fetch(base + '/slots', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-Elementor': '1',
        'X-CSRF-Token': cfg.csrf || ''
      },
      credentials: 'same-origin',
      body: JSON.stringify({ values: values, _rev: rev, publish: publish })
    }).then(function (r) {
      return r.json().then(function (d) { return { r: r, d: d }; });
    }).then(function (res) {
      saving = false;
      var d = res.d || {};
      if (res.r.status === 409) {
        setMsg('内容刚被改过，已重新提取最新版本', 'error');
        loadSlots();
        return;
      }
      if (!d.ok) {
        setMsg(d.error || '保存失败', 'error');
        return;
      }
      rev = Number(d.rev) || rev;
      // 同步页面里基础表单的 _rev，避免侧栏再保存时误报版本冲突
      document.querySelectorAll('input[name="_rev"]').forEach(function (inp) {
        inp.value = String(rev);
        inp.setAttribute('data-rev', String(rev));
      });
      var missing = d.missing || [];
      var verb = d.published ? '已发布' : '已保存草稿';
      if (missing.length > 0) {
        setMsg(verb + '，但未找到：' + missing.join('、'), 'warn');
      } else {
        setMsg(verb + ' ' + d.changed + ' 处元素', 'ok');
      }
      loadSlots();
    }).catch(function () {
      saving = false;
      setMsg('网络错误，保存失败', 'error');
    });
  }

  function setMsg(text, kind) {
    var el = document.getElementById('slot-msg');
    if (el) {
      el.textContent = text || '';
      el.className = 'slot-msg' + (kind ? ' slot-msg--' + kind : '');
    }
  }

  loadSlots();
})();
