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

  Array.prototype.forEach.call(list.querySelectorAll('.blk-item'), wire);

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
    var a = document.createElement('a');
    a.className = 'btn btn-sm btn-outline';
    a.href = '#block-variants';
    a.textContent = '＋ 新建分身';
    a.addEventListener('click', function () {
      var f = document.querySelector('#block-variants input[name="target_ref"], #block-variants select[name="target_ref"], #block-variants input[name="ref"]');
      if (f) { try { f.value = ref; } catch (e) {} }
    });
    return a;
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

  if (list) {
    Array.prototype.forEach.call(list.querySelectorAll('.blk-item'), function (item) {
      var head = item.querySelector('.blk-item-head');
      if (head) {
        head.addEventListener('click', function (e) {
          if (e.target.closest('[data-act]') || e.target.closest('button') || e.target.closest('a')) { return; }
          select(item);
        });
      }
      enableDrag(item);
    });
  }
})();
