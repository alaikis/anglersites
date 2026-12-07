/* 块编辑器：加 / 移 / 复 / 删 / 折。
 * 保存靠原生表单提交，DOM 顺序就是保存顺序，所以这里只动 DOM。 */
(function () {
  'use strict';
  var list = document.getElementById('block-list');
  if (!list) return;
  var empty = document.getElementById('block-empty');
  var seq = 0;

  function uid() {
    seq += 1;
    return 'n' + Date.now().toString(36) + seq + Math.floor(Math.random() * 999).toString(36);
  }

  function newRef() {
    var s = '';
    var hex = 'abcdef0123456789';
    for (var i = 0; i < 12; i += 1) s += hex.charAt(Math.floor(Math.random() * 16));
    return 'blk_' + s;
  }

  function hideEmpty() {
    if (empty && empty.parentNode) empty.parentNode.removeChild(empty);
  }

  function wire(item) {
    var head = item.querySelector('.blk-item-head');
    if (!head) return;
    head.addEventListener('click', function (e) {
      var btn = e.target.closest('[data-act]');
      if (!btn) return;
      e.preventDefault();
      var act = btn.getAttribute('data-act');
      if (act === 'up') {
        var prev = item.previousElementSibling;
        if (prev) list.insertBefore(item, prev);
      } else if (act === 'down') {
        var next = item.nextElementSibling;
        if (next) list.insertBefore(next, item);
      } else if (act === 'fold') {
        item.classList.toggle('is-folded');
        btn.textContent = item.classList.contains('is-folded') ? '展开' : '收起';
      } else if (act === 'remove') {
        if (confirm('删掉这一块？保存页面后才真正删除。')) {
          item.parentNode.removeChild(item);
          if (!list.querySelector('.blk-item') && empty) list.appendChild(empty);
        }
      } else if (act === 'clone') {
        addFromTemplate(item.getAttribute('data-type'), item);
      }
    });
  }

  function retag(frag, id) {
    // 模板里的 __UID__ / __REF__ 换成真实值，顺便清掉复制带来的旧 ref
    var html = frag.innerHTML.replace(/__UID__/g, id);
    var wrap = document.createElement('div');
    wrap.innerHTML = html;
    return wrap.firstElementChild;
  }

  function addFromTemplate(type, after) {
    var tpl = document.getElementById('proto-' + type);
    if (!tpl) return;
    hideEmpty();
    var ref = newRef();
    var node = retag(tpl.content, uid());
    node.setAttribute('data-ref', ref);
    var idInput = node.querySelector('input[name$="[id]"]');
    if (idInput) idInput.value = ref;
    wire(node);
    if (after && after.parentNode === list) {
      list.insertBefore(node, after.nextElementSibling);
    } else {
      list.appendChild(node);
    }
    var body = node.querySelector('.blk-item-body');
    if (body) {
      var first = body.querySelector('input[type="text"], textarea, select');
      if (first) first.focus();
    }
    node.scrollIntoView({ block: 'center', behavior: 'smooth' });
  }

  function addAt(type, anchor) {
    var tpl = document.getElementById('proto-' + type);
    if (!tpl) return;
    hideEmpty();
    var ref = newRef();
    var node = retag(tpl.content, uid());
    node.setAttribute('data-ref', ref);
    var idInput = node.querySelector('input[name$="[id]"]');
    if (idInput) idInput.value = ref;
    wire(node);
    if (anchor && anchor.parentNode === list) {
      list.insertBefore(node, anchor);
    } else {
      list.appendChild(node);
    }
    var body = node.querySelector('.blk-item-body');
    if (body) {
      var first = body.querySelector('input[type="text"], textarea, select');
      if (first && first.offsetParent !== null) first.focus();
    }
  }
  window.__blkAddAt = addAt;

  Array.prototype.forEach.call(list.querySelectorAll('.blk-item'), wire);
window.__blkWireNode = wire;

  Array.prototype.forEach.call(document.querySelectorAll('[data-add]'), function (btn) {
    btn.addEventListener('click', function () {
      addFromTemplate(btn.getAttribute('data-add'), null);
    });
  });
})();

/* AI 改写：点一下只提交请求，结果回到页面顶部「等你确认的改写建议」里。
 * 新加的块（模板克隆出来的）没有这一行，这里用 MutationObserver 补上。 */
(function () {
  'use strict';
  var form = document.getElementById('ai-block-form');
  var list = document.getElementById('block-list');
  if (!form || !list) return;

  var ACTS = ['polish', 'expand', 'shorten', 'fix', 'tone_friendly', 'tone_formal', 'translate_en'];
  var LABELS = {
    polish: '润色', expand: '扩写', shorten: '精简', fix: '校对',
    tone_friendly: '口语点', tone_formal: '正式点', translate_en: '译成英文'
  };

  function bind(btn) {
    if (btn.__aiBound) return;
    btn.__aiBound = true;
    btn.addEventListener('click', function () {
      var ref = btn.getAttribute('data-ai-ref') || '';
      var act = btn.getAttribute('data-ai-act') || '';
      if (!ref || ACTS.indexOf(act) < 0) return;
      form.querySelector('input[name="block_id"]').value = ref;
      form.querySelector('input[name="action"]').value = act;
      btn.disabled = true;
      btn.textContent = '想呢…';
      form.submit();
    });
  }

  function decorate(item) {
    if (!item || item.querySelector('.blk-ai')) return;
    var refInput = item.querySelector('input[name$="[id]"]');
    var ref = refInput ? String(refInput.value || '') : '';
    if (!ref) return;
    var body = item.querySelector('.blk-item-body');
    if (!body) return;
    var box = document.createElement('details');
    box.className = 'blk-ai';
    var sum = document.createElement('summary');
    sum.textContent = 'AI 改这段';
    box.appendChild(sum);
    var row = document.createElement('div');
    row.className = 'blk-ai-actions';
    ACTS.forEach(function (act) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-sm btn-outline';
      b.setAttribute('data-ai-act', act);
      b.setAttribute('data-ai-ref', ref);
      b.textContent = LABELS[act];
      bind(b);
      row.appendChild(b);
    });
    box.appendChild(row);
    var hint = document.createElement('p');
    hint.className = 'hint';
    hint.style.margin = 'var(--s1) 0 0';
    hint.textContent = '点了只出建议，不直接改你的页面，回来这里确认。';
    box.appendChild(hint);
    var line = body.querySelector('.blk-ref-line');
    if (line && line.parentNode === body) {
      body.insertBefore(box, line);
    } else {
      body.appendChild(box);
    }
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-ai-act]'), bind);

  if (window.MutationObserver) {
    var mo = new MutationObserver(function (records) {
      records.forEach(function (rec) {
        Array.prototype.forEach.call(rec.addedNodes || [], function (n) {
          if (!n || n.nodeType !== 1) return;
          if (n.classList && n.classList.contains('blk-item')) decorate(n);
          else if (n.querySelectorAll) {
            Array.prototype.forEach.call(n.querySelectorAll('.blk-item'), decorate);
          }
        });
      });
    });
    mo.observe(list, { childList: true, subtree: true });
  }
})();

/* --- 右栏属性 + 拖拽排序 + 画布内分身（admin-editor-overhaul） --- */
(function () {
  var propsBody = document.getElementById('blk-props-body');
  var propsEmpty = document.getElementById('blk-props-empty');
  if (!propsBody) { return; }
  var list = document.getElementById('block-list');
  var previewUrl = (window.__BLK && window.__BLK.previewUrl) || '';

  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

  function quickAdd(ref) {
    var wrap = document.createElement('div');
    wrap.className = 'blk-quickadd';
    var a = document.createElement('a');
    a.className = 'btn btn-sm btn-outline';
    a.href = '#block-variants';
    a.textContent = '＋ 新建分身';
    a.addEventListener('click', function () {
      var f = document.querySelector('#block-variants input[name="target_ref"], #block-variants select[name="target_ref"], #block-variants input[name="ref"]');
      if (f) { try { f.value = ref; } catch (e) {} }
    });
    wrap.appendChild(a);
    if (window.__BLK && window.__BLK.suggestUrl && window.__BLK.saveUrl && ref) {
      var ai = document.createElement('button');
      ai.type = 'button';
      ai.className = 'btn btn-sm btn-outline';
      ai.textContent = 'AI 建议并采用';
      ai.addEventListener('click', function () { adoptVariant(ref, ai); });
      wrap.appendChild(ai);
    }
    return wrap;
  }

  function adoptVariant(ref, btn) {
    var B = window.__BLK || {};
    if (!B.suggestUrl || !B.saveUrl) { return; }
    var fd = new FormData();
    fd.append('_csrf', B.csrf || '');
    fd.append('entry_id', B.entryId || '');
    fd.append('ref', ref);
    fd.append('prompt', '');
    btn.disabled = true; btn.textContent = '建议中…';
    fetch(B.suggestUrl, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { window.alert(d.error || '建议失败'); return; }
        var f = document.createElement('form');
        f.method = 'POST'; f.action = B.saveUrl; f.style.display = 'none';
        function hid(n, v) { var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v == null ? '' : v; f.appendChild(i); }
        hid('_csrf', B.csrf || '');
        hid('entry_id', B.entryId || '');
        hid('back', '/entries/' + (B.entryId || '') + '/blocks');
        hid('target_ref', ref);
        hid('name', d.name || ('AI 建议 ' + ref));
        hid('status', 'active');
        hid('priority', '100');
        var conds = Array.isArray(d.conditions) ? d.conditions : [];
        conds.forEach(function (c, i) {
          hid('cond[' + i + '][field]', c.field || 'country');
          hid('cond[' + i + '][op]', c.op || 'in');
          var v = c.value; if (Array.isArray(v)) { v = v.join(','); }
          hid('cond[' + i + '][value]', v || '');
        });
        var lines = []; var pl = d.payload || {};
        Object.keys(pl).forEach(function (k) { lines.push(k + '=' + pl[k]); });
        hid('payload_text', lines.join('\n'));
        document.body.appendChild(f); f.submit();
      })
      .catch(function () { window.alert('建议请求失败'); })
      .then(function () { btn.disabled = false; btn.textContent = 'AI 建议并采用'; });
  }

  function renderProps(item) {
    propsBody.innerHTML = '';
    if (propsEmpty) { propsEmpty.hidden = true; }
    propsBody.hidden = false;
    var ref = item.getAttribute('data-ref') || '';

    var title = document.createElement('div');
    title.className = 'blk-props-title';
    title.textContent = '块属性';
    propsBody.appendChild(title);

    var controls = item.querySelectorAll('.blk-item-body input:not([type=hidden]), .blk-item-body textarea, .blk-item-body select');
    Array.prototype.forEach.call(controls, function (src) {
      var wrap = document.createElement('div');
      wrap.className = 'field';
      var lab = document.createElement('label');
      lab.textContent = src.getAttribute('aria-label') || src.name || '字段';
      wrap.appendChild(lab);
      var el;
      if (src.tagName === 'SELECT') {
        el = document.createElement('select');
        Array.prototype.forEach.call(src.options, function (o) {
          var opt = document.createElement('option');
          opt.value = o.value; opt.textContent = o.textContent;
          if (o.selected) { opt.selected = true; }
          el.appendChild(opt);
        });
      } else if (src.tagName === 'TEXTAREA') {
        el = document.createElement('textarea');
        el.value = src.value;
        if (src.rows) { el.rows = src.rows; }
      } else {
        el = document.createElement('input');
        el.type = src.type || 'text';
        el.value = src.value;
        if (src.placeholder) { el.placeholder = src.placeholder; }
      }
      el.style.width = '100%';
      el.addEventListener('input', function () { src.value = el.value; });
      el.addEventListener('change', function () { src.value = el.value; });
      wrap.appendChild(el);
      propsBody.appendChild(wrap);
    });

    // 设计（逐块样式，即时应用到画布）
    var uid = item.getAttribute('data-uid') || '';
    function stInput(key) { return item.querySelector('input[name="blocks[' + uid + '][style][' + key + ']"]'); }
    function cssFromStyle() {
      var s = {};
      ['bg', 'color', 'font_size', 'font_family', 'line_height', 'padding', 'margin', 'radius', 'max_width', 'align'].forEach(function (k) {
        var el = stInput(k); if (el && el.value !== '') { s[k] = el.value; }
      });
      return s;
    }
    function cssStr(s) {
      var c = [];
      if (s.bg) { c.push('background-color:' + s.bg); }
      if (s.color) { c.push('color:' + s.color); }
      if (s.font_size) { c.push('font-size:' + parseInt(s.font_size, 10) + 'px'); }
      if (s.font_family) { c.push('font-family:' + ({ sans: '-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif', serif: 'Georgia,serif', mono: 'monospace' }[s.font_family] || 'sans-serif')); }
      if (s.line_height) { c.push('line-height:' + (parseInt(s.line_height, 10) / 10)); }
      if (s.padding !== undefined && s.padding !== '') { c.push('padding:' + parseInt(s.padding, 10) + 'px'); }
      if (s.margin !== undefined && s.margin !== '') { c.push('margin:' + parseInt(s.margin, 10) + 'px'); }
      if (s.radius) { c.push('border-radius:' + parseInt(s.radius, 10) + 'px'); }
      if (s.max_width) { c.push('max-width:' + parseInt(s.max_width, 10) + 'px'); }
      if (s.align) { c.push('text-align:' + s.align); }
      return c.join(';');
    }
    function applyDesign() { var vis = item.querySelector('.blk-node-visual'); if (vis) { vis.setAttribute('style', cssStr(cssFromStyle())); } }
    function addCtl(label, key, type, opts) {
      var el = stInput(key); var cur = el ? el.value : '';
      var w = document.createElement('div'); w.className = 'field';
      var lb = document.createElement('label'); lb.textContent = label; w.appendChild(lb);
      var inp;
      if (type === 'select') {
        inp = document.createElement('select');
        (opts || []).forEach(function (o) { var op = document.createElement('option'); op.value = o[0]; op.textContent = o[1]; if (String(cur) === String(o[0])) { op.selected = true; } inp.appendChild(op); });
      } else {
        inp = document.createElement('input'); inp.type = (type === 'color') ? 'color' : (type === 'number' ? 'number' : 'text'); inp.value = cur;
      }
      inp.style.width = '100%';
      inp.addEventListener('input', function () { if (el) { el.value = inp.value; } applyDesign(); });
      inp.addEventListener('change', function () { if (el) { el.value = inp.value; } applyDesign(); });
      w.appendChild(inp); propsBody.appendChild(w);
    }
    var dTitle = document.createElement('div'); dTitle.className = 'blk-props-title'; dTitle.textContent = '设计'; propsBody.appendChild(dTitle);
    addCtl('背景色', 'bg', 'color');
    addCtl('文字色', 'color', 'color');
    addCtl('字号(px)', 'font_size', 'number');
    addCtl('字体', 'font_family', 'select', [['', '默认'], ['sans', '无衬线'], ['serif', '衬线'], ['mono', '等宽']]);
    addCtl('行高(x10,15=1.5)', 'line_height', 'number');
    addCtl('内边距(px)', 'padding', 'number');
    addCtl('外边距(px)', 'margin', 'number');
    addCtl('圆角(px)', 'radius', 'number');
    addCtl('最大宽度(px)', 'max_width', 'number');
    addCtl('对齐', 'align', 'select', [['', '默认'], ['left', '左'], ['center', '中'], ['right', '右']]);

    var vTitle = document.createElement('div');
    vTitle.className = 'blk-props-title';
    vTitle.textContent = '该块分身';
    propsBody.appendChild(vTitle);
    var vList = document.createElement('div');
    vList.innerHTML = '<div class="muted" style="font-size:12px">加载中…</div>';
    propsBody.appendChild(vList);

    if (previewUrl && ref) {
      fetch(previewUrl + '?ref=' + encodeURIComponent(ref), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          var vs = (data && data.variants) || [];
          if (!vs.length) {
            vList.innerHTML = '<div class="muted" style="font-size:12px">该块还没有分身。</div>';
          } else {
            var html = '';
            vs.forEach(function (v) {
              var badge = v.matched ? '<span class="badge">命中</span>' : '<span class="badge badge-muted">未命中</span>';
              html += '<div class="blk-var-row"><span>' + esc(v.name) + '</span> ' + badge
                + ' <span class="muted" style="font-size:12px">' + esc(v.status) + '</span></div>';
            });
            vList.innerHTML = html;
          }
          vList.appendChild(quickAdd(ref));
        })
        .catch(function () { vList.innerHTML = '<div class="muted">预览加载失败</div>'; vList.appendChild(quickAdd(ref)); });
    } else {
      vList.innerHTML = '';
      vList.appendChild(quickAdd(ref));
    }
  }

  function select(item) {
    if (list) { Array.prototype.forEach.call(list.querySelectorAll('.blk-item'), function (i) { i.classList.remove('is-selected'); }); }
    item.classList.add('is-selected');
    renderProps(item);
  }

  window.__blkSelect = select;
  var dragged = null;
  function enableDrag(item) {
    var handle = item.querySelector('[data-drag]');
    if (!handle) { return; }
    handle.addEventListener('mousedown', function () { item.setAttribute('draggable', 'true'); });
    item.addEventListener('mouseup', function () { item.removeAttribute('draggable'); });
    item.addEventListener('dragstart', function (e) {
      dragged = item; item.classList.add('dragging');
      if (e.dataTransfer) { e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', item.getAttribute('data-uid') || ''); } catch (x) {} }
    });
    item.addEventListener('dragend', function () { item.classList.remove('dragging'); item.removeAttribute('draggable'); dragged = null; });
    item.addEventListener('dragover', function (e) { e.preventDefault(); if (e.dataTransfer) { e.dataTransfer.dropEffect = 'move'; } });
    item.addEventListener('drop', function (e) {
      e.preventDefault();
      if (!dragged || dragged === item || !list) { return; }
      var rect = item.getBoundingClientRect();
      var after = (e.clientY - rect.top) > rect.height / 2;
      list.insertBefore(dragged, after ? item.nextSibling : item);
    });
  }

  function mountNode(item) {
    var head = item.querySelector('.blk-item-head');
    if (head) {
      head.addEventListener('click', function (e) {
        if (e.target.closest('[data-act]') || e.target.closest('button') || e.target.closest('a')) { return; }
        select(item);
      });
    }
    enableDrag(item);
  }
  window.__blkMountNode = mountNode;
  if (list) {
    Array.prototype.forEach.call(list.querySelectorAll('.blk-item'), mountNode);
  }
})();

/* WYSIWYG：AI 生成块 + AI 建议分身（block-editor-wysiwyg） */
(function () {
  var blk = window.__BLK || {};

  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

  // AI 生成块
  var genBtn = document.getElementById('blk-ai-generate');
  if (genBtn && blk.generateUrl) {
    genBtn.addEventListener('click', function () {
      var promptEl = document.getElementById('blk-ai-prompt');
      var typeEl = document.getElementById('blk-ai-type');
      var prompt = promptEl ? promptEl.value.trim() : '';
      if (!prompt) { window.alert('请填写提示'); return; }
      var fd = new FormData();
      fd.append('_csrf', blk.csrf || '');
      fd.append('entry_id', blk.entryId || '');
      fd.append('type', typeEl ? typeEl.value : 'hero');
      fd.append('prompt', prompt);
      genBtn.disabled = true; genBtn.textContent = '生成中…';
      fetch(blk.generateUrl, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok) { window.alert(d.error || '生成失败'); return; }
          insertNode(d.block, d.html, d.fields_html);
          if (promptEl) { promptEl.value = ''; }
        })
        .catch(function () { window.alert('生成请求失败'); })
        .then(function () { genBtn.disabled = false; genBtn.textContent = '生成并插入'; });
    });
  }

  function insertNode(block, html, fieldsHtml) {
    var list = document.getElementById('block-list');
    if (!list || !block) { return; }
    var uid = 'k' + Date.now().toString(36) + Math.random().toString(36).slice(2, 6);
    var data = block.data || {};
    var body = '<div class="blk-item-body"><input type="hidden" name="blocks[' + uid + '][id]" value="' + esc(block.id || '') + '"><input type="hidden" name="blocks[' + uid + '][type]" value="' + esc(block.type || '') + '">';
      ['bg', 'color', 'font_size', 'font_family', 'line_height', 'padding', 'margin', 'radius', 'max_width', 'align'].forEach(function (sk) {
        body += '<input type="hidden" name="blocks[' + uid + '][style][' + sk + ']" value="">';
      });
      body += '<input type="hidden" name="blocks[' + uid + '][layout][mode]" value="flow">';
      body += '<input type="hidden" name="blocks[' + uid + '][layout][x]" value="">';
      body += '<input type="hidden" name="blocks[' + uid + '][layout][y]" value="">';
      body += '<input type="hidden" name="blocks[' + uid + '][layout][w]" value="">';
      body += '<input type="hidden" name="blocks[' + uid + '][layout][h]" value="">';
      body += '<input type="hidden" name="blocks[' + uid + '][layout][z]" value="">';
    if (fieldsHtml) {
      body += String(fieldsHtml).split('__UID__').join(uid);
    } else {
      Object.keys(data).forEach(function (k) {
        body += '<input type="hidden" name="blocks[' + uid + '][data][' + k + ']" value="' + esc(data[k]) + '">';
      });
    }
    body += '</div>';
    var art = document.createElement('article');
    art.className = 'card blk-item';
    art.setAttribute('data-type', block.type || '');
    art.setAttribute('data-uid', uid);
    art.setAttribute('data-ref', block.id || '');
    art.innerHTML = '<header class="blk-item-head"><span class="blk-item-type">AI 生成</span><span class="blk-item-actions">'
      + '<button type="button" class="btn btn-sm btn-outline blk-drag-handle" data-drag="1" title="拖动排序">⠿</button>'
      + '<button type="button" class="btn btn-sm btn-outline" data-act="up" title="上移">↑</button>'
      + '<button type="button" class="btn btn-sm btn-outline" data-act="down" title="下移">↓</button>'
      + '<button type="button" class="btn btn-sm btn-outline blk-danger" data-act="remove" title="删除">删除</button>'
      + '</span></header>'
      + '<div class="blk-node-visual">' + (html || '') + '</div>'
      + '<details class="blk-edit"><summary class="blk-edit-sum">编辑内容 / 属性</summary>' + body + '</details>';
    list.appendChild(art);
    if (window.__blkWireNode) { window.__blkWireNode(art); }
    if (window.__blkMountNode) { window.__blkMountNode(art); }
  }

  // AI 建议分身
  var varAi = document.getElementById('blk-var-ai');
  if (varAi && blk.suggestUrl) {
    varAi.addEventListener('click', function () {
      var form = varAi.closest('form');
      if (!form) { return; }
      var refEl = form.querySelector('[name="target_ref"]');
      var ref = refEl ? refEl.value : '';
      if (!ref) { window.alert('先选一个块'); return; }
      var promptEl = document.getElementById('blk-var-ai-prompt');
      var fd = new FormData();
      fd.append('_csrf', blk.csrf || '');
      fd.append('entry_id', blk.entryId || '');
      fd.append('ref', ref);
      fd.append('prompt', promptEl ? promptEl.value : '');
      varAi.disabled = true; varAi.textContent = '建议中…';
      fetch(blk.suggestUrl, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok) { window.alert(d.error || '建议失败'); return; }
          var nameEl = form.querySelector('[name="name"]');
          if (nameEl && d.name) { nameEl.value = d.name; }
          var c = (d.conditions && d.conditions[0]) || null;
          if (c) {
            var f = form.querySelector('[name="cond[0][field]"]');
            var o = form.querySelector('[name="cond[0][op]"]');
            var v = form.querySelector('[name="cond[0][value]"]');
            if (f && c.field) { f.value = c.field; }
            if (o && c.op) { o.value = c.op; }
            if (v) { v.value = Array.isArray(c.value) ? c.value.join(',') : (c.value || ''); }
          }
          var ta = form.querySelector('[name="payload_text"]');
          if (ta && d.payload) {
            var lines = [];
            Object.keys(d.payload).forEach(function (k) { lines.push(k + '=' + d.payload[k]); });
            ta.value = lines.join('\n');
          }
        })
        .catch(function () { window.alert('建议请求失败'); })
        .then(function () { varAi.disabled = false; varAi.textContent = 'AI 建议分身'; });
    });
  }
})();

/* 设备预览切换：桌面/平板/手机约束画布宽度（类 Elementor 响应式预览） */
(function () {
  var list = document.getElementById('block-list');
  var btns = document.querySelectorAll('.blk-device');
  if (!list || !btns.length) { return; }
  var W = { desktop: '', tablet: '768px', mobile: '390px' };
  Array.prototype.forEach.call(btns, function (b) {
    b.addEventListener('click', function () {
      Array.prototype.forEach.call(btns, function (x) { x.classList.remove('is-active'); });
      b.classList.add('is-active');
      var mw = W[b.getAttribute('data-device')] || '';
      list.style.maxWidth = mw;
      list.style.marginLeft = mw ? 'auto' : '';
      list.style.marginRight = mw ? 'auto' : '';
    });
  });
})();

/* 从组件库拖拽到画布指定位置（类 Elementor 拖拽放置） */
(function () {
  var list = document.getElementById('block-list');
  if (!list) { return; }
  var pickers = document.querySelectorAll('.blk-picker-btn[data-add]');
  Array.prototype.forEach.call(pickers, function (btn) {
    btn.setAttribute('draggable', 'true');
    btn.addEventListener('dragstart', function (e) {
      window.__blkDragType = btn.getAttribute('data-add');
      if (e.dataTransfer) { try { e.dataTransfer.setData('text/plain', 'blk:' + window.__blkDragType); e.dataTransfer.effectAllowed = 'copy'; } catch (x) {} }
    });
    btn.addEventListener('dragend', function () { window.__blkDragType = null; });
  });
  function clearHL() { Array.prototype.forEach.call(list.querySelectorAll('.blk-drop-hl'), function (n) { n.classList.remove('blk-drop-hl'); }); }
  list.addEventListener('dragover', function (e) {
    if (!window.__blkDragType) { return; }
    e.preventDefault();
    if (e.dataTransfer) { e.dataTransfer.dropEffect = 'copy'; }
    var el = document.elementFromPoint(e.clientX, e.clientY);
    var t = el && el.closest ? el.closest('.blk-item') : null;
    clearHL();
    if (t) { t.classList.add('blk-drop-hl'); }
  });
  list.addEventListener('dragleave', function (e) { if (e.target === list) { clearHL(); } });
  list.addEventListener('drop', function (e) {
    if (!window.__blkDragType) { return; }
    e.preventDefault();
    var type = window.__blkDragType;
    window.__blkDragType = null;
    var el = document.elementFromPoint(e.clientX, e.clientY);
    var t = el && el.closest ? el.closest('.blk-item') : null;
    var anchor = null;
    if (t) {
      var r = t.getBoundingClientRect();
      anchor = (e.clientY - r.top) < (r.height / 2) ? t : t.nextElementSibling;
    }
    clearHL();
    if (window.__blkAddAt) { window.__blkAddAt(type, anchor); }
  });
})();

/* 整页画布浮层（深链 + 浮层）：整页 iframe 预览 + 浮层组件库/属性 + #blk=ref 深链选中 */
(function () {
  var openBtn = document.querySelector('[data-open-canvas]');
  var fp = document.getElementById('blk-fp');
  var frame = document.getElementById('blk-fp-frame');
  var list = document.getElementById('blk-fp-list');
  var mount = document.getElementById('blk-fp-props-mount');
  var props = document.getElementById('blk-props');
  var propsHome = props ? props.parentNode : null;
  var propsNext = props ? props.nextSibling : null;
  if (!openBtn || !fp) { return; }
  function shortRef(r) { r = String(r || ''); return r.length > 6 ? r.slice(0, 6) : r; }
  function rebuild() {
    if (!list) { return; }
    var items = document.querySelectorAll('#block-list .blk-item');
    list.innerHTML = '';
    if (!items.length) { list.innerHTML = '<div class="muted">还没有块，点左侧组件添加。</div>'; return; }
    Array.prototype.forEach.call(items, function (it) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-sm btn-outline';
      b.style.cssText = 'width:100%;margin-bottom:4px;text-align:left';
      b.textContent = (it.getAttribute('data-type') || '') + ' · ' + shortRef(it.getAttribute('data-ref'));
      b.addEventListener('click', function () {
        if (window.__blkSelect) { window.__blkSelect(it); }
        location.hash = 'blk=' + (it.getAttribute('data-ref') || '');
      });
      list.appendChild(b);
    });
  }
  function selectFromHash() {
    var m = (location.hash || '').match(/blk=([^&]+)/);
    if (!m) { return; }
    var ref = decodeURIComponent(m[1]);
    var t = null;
    Array.prototype.forEach.call(document.querySelectorAll('#block-list .blk-item'), function (it) { if (it.getAttribute('data-ref') === ref) { t = it; } });
    if (t && window.__blkSelect) { window.__blkSelect(t); }
  }
  function open() {
    fp.hidden = false;
    if (props && mount) { mount.appendChild(props); }
    rebuild();
    if (frame) { frame.setAttribute('src', frame.getAttribute('src') || ''); }
    selectFromHash();
  }
  function close() {
    fp.hidden = true;
    if (props && propsHome) {
      if (propsNext && propsNext.parentNode === propsHome) { propsHome.insertBefore(props, propsNext); }
      else { propsHome.appendChild(props); }
    }
  }
  openBtn.addEventListener('click', open);
  fp.addEventListener('click', function (e) { if (e.target.closest('[data-fp-close]')) { close(); } });
  Array.prototype.forEach.call(document.querySelectorAll('[data-fp-add]'), function (b) {
    b.addEventListener('click', function () {
      var t = b.getAttribute('data-fp-add');
      if (window.__blkAddAt) { window.__blkAddAt(t, null); }
      rebuild();
      if (frame) { frame.setAttribute('src', frame.getAttribute('src') || ''); }
    });
  });
})();

/* 沉浸画布（task-3）：缩放/平移/自由拖放/堆叠↔自由模式切换。
 * 视口 .blk-canvas-viewport 滚动，承载层 .blk-canvas-surface 用 transform:scale 缩放；
 * 坐标换算：视口像素 → 设计单位（1200 基线），缩放只影响视图不写数据。 */
(function () {
  var viewport = document.getElementById('blk-canvas-viewport');
  var surface = document.getElementById('blk-canvas-surface');
  var list = document.getElementById('block-list');
  var zoomLabel = document.querySelector('.blk-zoom-val');
  if (!viewport || !surface || !list) { return; }

  var ZOOM = 1;                 // 当前缩放（0.25–2）
  var MIN_Z = 0.25, MAX_Z = 2;
  var BASE_W = 1200;            // 设计单位基线宽（前台画布 1200）
  var snap = 8;                 // 自由拖放 8 单位网格吸附
  function setZoom(z) {
    z = Math.max(MIN_Z, Math.min(MAX_Z, z));
    ZOOM = z;
    surface.style.transform = 'scale(' + z + ')';      // transform: scale 纯视图，不写数据
    surface.style.transformOrigin = '0 0';
    // 承载层撑出真实尺寸，让视口可滚动
    var w = (parseFloat(getComputedStyle(list).maxWidth) || BASE_W);
    surface.style.width = w + 'px';
    surface.style.height = Math.max(1, list.scrollHeight * z) + 'px';
    if (zoomLabel) { zoomLabel.textContent = Math.round(z * 100) + '%'; }
  }
  function zoomBy(d) { setZoom(ZOOM + d); }

  Array.prototype.forEach.call(document.querySelectorAll('[data-zoom-in]'), function (b) {
    b.addEventListener('click', function () { zoomBy(0.25); });
  });
  Array.prototype.forEach.call(document.querySelectorAll('[data-zoom-out]'), function (b) {
    b.addEventListener('click', function () { zoomBy(-0.25); });
  });

  // Ctrl/⌘ + 滚轮 = 缩放（在指针位置处缩放，保持锚点）
  viewport.addEventListener('wheel', function (e) {
    if (!e.ctrlKey && !e.metaKey) { return; }
    e.preventDefault();
    var oldZ = ZOOM;
    var nz = ZOOM * (e.deltaY < 0 ? 1.1 : 0.9);
    var pr = viewport.getBoundingClientRect();
    var px = e.clientX - pr.left, py = e.clientY - pr.top;
    setZoom(nz);
    // 锚定指针处内容不动
    viewport.scrollLeft = px + viewport.scrollLeft * (nz / oldZ);
    viewport.scrollTop = py + viewport.scrollTop * (nz / oldZ);
  }, { passive: false });

  // 平移：空格按下后拖 / 中键拖 → 滚视口（不写数据）
  var spaceDown = false, panning = false, sx = 0, sy = 0, sl = 0, st = 0;
  document.addEventListener('keydown', function (e) {
    if (e.code === 'Space' && e.target === document.body) { spaceDown = true; viewport.classList.add('is-panning'); e.preventDefault(); }
  });
  document.addEventListener('keyup', function (e) {
    if (e.code === 'Space') { spaceDown = false; panning = false; viewport.classList.remove('is-panning'); }
  });
  viewport.addEventListener('pointerdown', function (e) {
    if (e.button === 1 || (spaceDown && e.button === 0)) {
      e.preventDefault();
      panning = true; sx = e.clientX; sy = e.clientY;
      sl = viewport.scrollLeft; st = viewport.scrollTop;
      viewport.setPointerCapture(e.pointerId);
      viewport.classList.add('is-panning');
    }
  });
  viewport.addEventListener('pointermove', function (e) {
    if (!panning) { return; }
    viewport.scrollLeft = sl - (e.clientX - sx);
    viewport.scrollTop = st - (e.clientY - sy);
  });
  viewport.addEventListener('pointerup', function (e) {
    if (!panning) { return; }
    panning = false;
    if (e.button === 1) { viewport.classList.remove('is-panning'); }
  });
  viewport.addEventListener('auxclick', function (e) { if (e.button === 1) { e.preventDefault(); } });

  // 自由拖放：指针在块 ⠿ 手柄上按下，换算视口像素→设计单位写 layout.x/y
  var dragging = null; // { item, uid, startX, startY, baseX, baseY }
  Array.prototype.forEach.call(list.querySelectorAll('.blk-item'), function (item) {
    freeDrag(item);
  });
  // 新增块也接上（MutationObserver 补）
  if (window.MutationObserver) {
    var mo2 = new MutationObserver(function (recs) {
      Array.prototype.forEach.call(recs, function (rec) {
        Array.prototype.forEach.call(rec.addedNodes || [], function (n) {
          if (!n || n.nodeType !== 1) { return; }
          if (n.classList && n.classList.contains('blk-item')) { freeDrag(n); }
          else if (n.querySelectorAll) { Array.prototype.forEach.call(n.querySelectorAll('.blk-item'), freeDrag); }
        });
      });
    });
    mo2.observe(list, { childList: true, subtree: true });
  }

  function layoutInp(item, key) {
    var uid = item.getAttribute('data-uid') || '';
    // 自由画布布局输入：blocks[<uid>][layout][<key>]，key ∈ {mode,x,y,w,h,z}
    if (key === 'mode') { return item.querySelector('input[name="blocks[' + uid + '][layout][mode]"]'); }
    if (key === 'x') { return item.querySelector('input[name="blocks[' + uid + '][layout][x]"]'); }
    if (key === 'y') { return item.querySelector('input[name="blocks[' + uid + '][layout][y]"]'); }
    if (key === 'w') { return item.querySelector('input[name="blocks[' + uid + '][layout][w]"]'); }
    if (key === 'h') { return item.querySelector('input[name="blocks[' + uid + '][layout][h]"]'); }
    if (key === 'z') { return item.querySelector('input[name="blocks[' + uid + '][layout][z]"]'); }
    return null;
  }
  function freeDrag(item) {
    var handle = item.querySelector('[data-drag]');
    if (!handle) { return; }
    handle.addEventListener('pointerdown', function (e) {
      if (e.button !== 0 || !isFreeMode(item)) { return; } // 自由模式才允许自由拖
      e.preventDefault(); e.stopPropagation();
      var xInp = layoutInp(item, 'x'), yInp = layoutInp(item, 'y');
      dragging = {
        item: item,
        startX: e.clientX, startY: e.clientY,
        baseX: parseInt(xInp ? xInp.value : '0', 10) || 0,
        baseY: parseInt(yInp ? yInp.value : '0', 10) || 0
      };
      item.classList.add('is-free-dragging');
      handle.setPointerCapture(e.pointerId);
    });
    handle.addEventListener('pointermove', function (e) {
      if (!dragging || dragging.item !== item) { return; }
      var dx = e.clientX - dragging.startX;
      var dy = e.clientY - dragging.startY;
      // 视口像素 → 设计单位：除以当前缩放，再按 1200 基线归一
      var nx = dragging.baseX + Math.round((dx / ZOOM) / snap) * snap;
      var ny = dragging.baseY + Math.round((dy / ZOOM) / snap) * snap;
      var xInp = layoutInp(item, 'x'), yInp = layoutInp(item, 'y');
      if (xInp) { xInp.value = String(Math.max(0, nx)); }
      if (yInp) { yInp.value = String(Math.max(0, ny)); }
      // 即时视觉反馈：把块临时按新坐标摆放
      applyFreePos(item);
    });
    handle.addEventListener('pointerup', function (e) {
      if (!dragging || dragging.item !== item) { return; }
      item.classList.remove('is-free-dragging');
      dragging = null;
      try { handle.releasePointerCapture(e.pointerId); } catch (x) {}
    });
  }
  function isFreeMode(item) {
    var mode = item.getAttribute('data-blk-mode');
    if (mode) { return mode === 'free'; }
    var inp = item.querySelector('input[name*="[layout][mode]"]');
    return inp ? (inp.value === 'free') : false;
  }
  function applyFreePos(item) {
    var vis = item.querySelector('.blk-node-visual');
    var xInp = layoutInp(item, 'x');
    if (!vis || !xInp) { return; }
    var x = parseInt(xInp.value, 10) || 0;
    var yInp = layoutInp(item, 'y');
    var y = parseInt(yInp ? yInp.value : '0', 10) || 0;
    // 设计单位 → 视口像素：x 按 1200 基线转百分比，y 直接 px（与前台一致）
    vis.style.position = 'absolute';
    vis.style.left = Math.round(x * 100 / BASE_W) + '%';
    vis.style.top = y + 'px';
  }

  // 堆叠/自由模式切换：写全部块的 layout[mode]，并即时摆放/还原自由定位
  Array.prototype.forEach.call(document.querySelectorAll('[data-mode-toggle]'), function (b) {
    b.addEventListener('click', function () {
      var mode = b.getAttribute('data-mode-toggle') === 'free' ? 'free' : 'flow';
      Array.prototype.forEach.call(list.querySelectorAll('.blk-item'), function (item) {
        // 隐藏输入 blocks[<uid>][layout][mode]：整页统一切到 flow/free
        var inp = item.querySelector('input[name*="[layout][mode]"]');
        if (inp) { inp.value = mode; }
        item.setAttribute('data-blk-mode', mode);
        if (mode === 'free') { applyFreePos(item); }
        else {
          var vis = item.querySelector('.blk-node-visual');
          if (vis) { vis.style.position = ''; vis.style.left = ''; vis.style.top = ''; }
        }
      });
      Array.prototype.forEach.call(document.querySelectorAll('[data-mode-toggle]'), function (x) {
        x.classList.toggle('is-active', x.getAttribute('data-mode-toggle') === mode);
      });
    });
  });

  setZoom(1);
})();

/* 属性面板「布局」标签（task-3）：选中块后在右栏补 x/y/w/h/z 数字 + mode 开关，
 * 绑定到该块的隐藏 layout 输入。 */
(function () {
  var propsBody = document.getElementById('blk-props-body');
  var list = document.getElementById('block-list');
  if (!propsBody || !list) { return; }
  var origSelect = window.__blkSelect;
  window.__blkSelect = function (item) {
    if (origSelect) { origSelect(item); } else { item.classList.add('is-selected'); }
    addLayoutTab(item);
  };
  function layoutInp(item, key) {
    var uid = item.getAttribute('data-uid') || '';
    // 属性面板布局输入：blocks[<uid>][layout][<key>]
    if (key === 'mode') { return item.querySelector('input[name="blocks[' + uid + '][layout][mode]"]'); }
    if (key === 'x') { return item.querySelector('input[name="blocks[' + uid + '][layout][x]"]'); }
    if (key === 'y') { return item.querySelector('input[name="blocks[' + uid + '][layout][y]"]'); }
    if (key === 'w') { return item.querySelector('input[name="blocks[' + uid + '][layout][w]"]'); }
    if (key === 'h') { return item.querySelector('input[name="blocks[' + uid + '][layout][h]"]'); }
    if (key === 'z') { return item.querySelector('input[name="blocks[' + uid + '][layout][z]"]'); }
    return null;
  }
  function addLayoutTab(item) {
    if (!item) { return; }
    var uid = item.getAttribute('data-uid') || '';
    // 清掉旧的布局标签
    var old = document.getElementById('blk-props-layout');
    if (old && old.parentNode) { old.parentNode.removeChild(old); }
    var wrap = document.createElement('div');
    wrap.id = 'blk-props-layout';
    wrap.className = 'blk-props-title';
    wrap.textContent = '布局';
    propsBody.appendChild(wrap);

    function num(label, key, min) {
      var src = layoutInp(item, key);
      var w = document.createElement('div'); w.className = 'field';
      var lb = document.createElement('label'); lb.textContent = label; w.appendChild(lb);
      var inp = document.createElement('input');
      inp.type = 'number';
      inp.min = min;
      inp.value = src ? src.value : '';
      inp.style.width = '100%';
      inp.addEventListener('input', function () { if (src) { src.value = inp.value; } });
      inp.addEventListener('change', function () { if (src) { src.value = inp.value; } });
      w.appendChild(inp); wrap.appendChild(w);
    }
    num('X（设计单位）', 'x', 0);
    num('Y（设计单位）', 'y', 0);
    num('宽 W', 'w', 0);
    num('高 H', 'h', 0);
    num('层级 Z', 'z', 0);
    // mode 开关
    var modeSrc = layoutInp(item, 'mode');
    var mw = document.createElement('div'); mw.className = 'field';
    var mlb = document.createElement('label'); mlb.textContent = '布局模式'; mw.appendChild(mlb);
    var msel = document.createElement('select');
    ['flow', 'free'].forEach(function (m) {
      var o = document.createElement('option');
      o.value = m;
      o.textContent = m === 'free' ? '自由（绝对定位）' : '堆叠（文档流）';
      if (modeSrc && modeSrc.value === m) { o.selected = true; }
      msel.appendChild(o);
    });
    msel.addEventListener('change', function () { if (modeSrc) { modeSrc.value = msel.value; item.setAttribute('data-blk-mode', msel.value); } });
    mw.appendChild(msel); wrap.appendChild(mw);
  }
})();

/* 全屏沉浸（task-4）：body.blk-fullscreen 隐藏后台壳、画布占满视口、悬浮工具条。
 * 默认关；sessionStorage.blk_fullscreen 记忆偏好，下次进入自动进全屏。
 * #blk-fp 整页预览浮层 z-index 高于全屏工具条，全屏下仍可打开。 */
(function () {
  'use strict';
  var body = document.body;
  if (!body) { return; }
  var toggle = document.querySelector('[data-fullscreen-toggle]');
  var toolbar = document.getElementById('blk-fs-toolbar');
  var back = document.querySelector('[data-fs-back]');
  var save = document.querySelector('[data-fs-save]');
  var exit = document.querySelector('[data-fs-exit]');
  var KEY = 'blk_fullscreen';
  var zoomBtns = document.querySelectorAll('.blk-fs-toolbar [data-zoom-in], .blk-fs-toolbar [data-zoom-out]');

  function setFS(on) {
    body.classList.toggle('blk-fullscreen', !!on);
    try {
      if (on) { sessionStorage.setItem(KEY, '1'); } else { sessionStorage.removeItem(KEY); }
    } catch (e) {}
    if (toolbar) { toolbar.hidden = !on; }
    if (toggle) { toggle.textContent = on ? '退出全屏' : '全屏'; toggle.setAttribute('aria-pressed', on ? 'true' : 'false'); }
  }
  function toggleFS() { setFS(!body.classList.contains('blk-fullscreen')); }

  if (toggle) { toggle.addEventListener('click', toggleFS); }
  if (exit) { exit.addEventListener('click', function () { setFS(false); }); }
  if (back) { /* 返回编辑：原生 <a> 跳转，无需 JS */ }
  if (save) { /* 保存：原生 <button type=submit form=blocks-form>，无需 JS */ }
  // 工具条内缩放按钮复用 task-3 的全局 [data-zoom-in/out] 处理，这里不重复绑定

  // sessionStorage 记忆：载入时若上次是全屏，自动进全屏
  try {
    if (sessionStorage.getItem(KEY) === '1') { setFS(true); }
  } catch (e) {}
})();
