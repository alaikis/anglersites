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
