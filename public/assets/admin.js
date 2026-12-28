/* AnglerSites 后台交互：抽屉加载 / 保存条 / 站点切换 / 表格筛选 */
const AnglerSites = (() => {
  const drawer = document.getElementById('drawer');
  const backdrop = document.getElementById('backdrop');
  const body = document.getElementById('drawer-body');
  const bar = document.getElementById('drawer-bar');
  const title = document.getElementById('drawer-title');
  const meta = document.getElementById('drawer-meta');

  function closeDrawer() {
    if (!drawer) return;
    drawer.classList.remove('open');
    if (backdrop) backdrop.style.display = 'none';
    document.documentElement.style.overflow = '';
    if (bar) bar.style.display = 'none';
  }

  async function openDrawer(url, label) {
    if (!drawer) { window.location.href = url; return; }
    title.textContent = label || '编辑';
    body.innerHTML = '<div class="muted" style="padding:24px 0">载入中…</div>';
    drawer.classList.add('open');
    backdrop.style.display = 'block';
    document.documentElement.style.overflow = 'hidden';
    try {
      const res = await fetch(url, { headers: { 'X-Partial': '1' }, credentials: 'same-origin' });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      body.innerHTML = await res.text();
      initEditors(body);
      const form = body.querySelector('form');
      if (form && bar) {
        bar.style.display = 'flex';
        const btn = bar.querySelector('button[type=submit]');
        if (btn) { btn.setAttribute('form', form.id); }
        const rev = form.querySelector('[data-rev]');
        if (meta && rev) meta.textContent = '当前版本 rev=' + rev.getAttribute('data-rev');
        // 表单字段变动时提示未保存
        form.addEventListener('input', () => {
          if (meta) meta.textContent = '有未保存的改动';
        });
      }
    } catch (e) {
      body.innerHTML = '<div class="alert alert-error">加载失败，请重试或刷新页面。</div>';
    }
  }

  document.addEventListener('click', (ev) => {
    const trigger = ev.target.closest('[data-drawer]');
    if (trigger) {
      ev.preventDefault();
      openDrawer(trigger.getAttribute('data-drawer'), trigger.getAttribute('data-title'));
      return;
    }
    if (ev.target === backdrop) closeDrawer();
  });

  document.addEventListener('keydown', (ev) => {
    if (ev.key === 'Escape') closeDrawer();
  });

  // 媒体上传：三段式（begin -> put -> complete）
  async function uploadFile(file, siteSlug, onProgress) {
    const begin = await fetch('/api/v1/media/begin', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Site-Id': siteSlug },
      body: JSON.stringify({ filename: file.name, mime: file.type || 'application/octet-stream', size: file.size })
    });
    if (!begin.ok) throw new Error('begin 失败');
    const b = await begin.json();
    if (b.reused) return b.media;

    const chunkSize = 4 * 1024 * 1024;
    let offset = 0;
    while (offset < file.size) {
      const chunk = file.slice(offset, offset + chunkSize);
      const r = await fetch(b.upload.url, {
        method: 'PUT', credentials: 'same-origin',
        headers: { 'X-Chunk-Offset': String(offset), 'Content-Type': 'application/octet-stream' },
        body: chunk
      });
      if (!r.ok) throw new Error('上传分片失败');
      offset += chunkSize;
      if (onProgress) onProgress(Math.min(100, Math.round(offset / file.size * 100)));
    }
    const done = await fetch('/api/v1/media/' + b.media.id + '/complete', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Site-Id': siteSlug },
      body: JSON.stringify({})
    });
    if (!done.ok) throw new Error('complete 失败');
    return (await done.json()).media;
  }


  /* ---------- 字段结构编辑器（内容类型 / 文章页共用） ---------- */
  let fieldSeq = 0;

  function fieldRowHtml(root) {
    const tpl = root.querySelector('[data-field-template]');
    if (!tpl) return null;
    fieldSeq += 1;
    const idx = 'n' + fieldSeq + '_' + String(Date.now()).slice(-4);
    const wrap = document.createElement('div');
    wrap.innerHTML = tpl.innerHTML.replace(/__i__/g, idx).trim();
    return wrap.firstElementChild;
  }

  function resetFieldIndexes(form) {
    form.querySelectorAll('[data-field-editor]').forEach((root) => {
      root.querySelectorAll('[data-field-rows] > [data-field-row]').forEach((row, i) => {
        row.querySelectorAll('[name]').forEach((el) => {
          el.name = el.name.replace(/fields\[[^\]]*\]/, 'fields[' + i + ']');
        });
      });
    });
  }

  document.addEventListener('click', (ev) => {
    const addBtn = ev.target.closest('[data-field-add]');
    if (addBtn) {
      const root = addBtn.closest('[data-field-editor]');
      const rows = root.querySelector('[data-field-rows]');
      const row = fieldRowHtml(root);
      if (row && rows) {
        rows.appendChild(row);
        const first = row.querySelector('input[type=text]');
        if (first) first.focus();
      }
      return;
    }
    const act = ev.target.closest('[data-field-del],[data-field-up],[data-field-down]');
    if (!act) return;
    const row = act.closest('[data-field-row]');
    if (!row) return;
    if (act.hasAttribute('data-field-del')) {
      row.remove();
    } else if (act.hasAttribute('data-field-up')) {
      const prev = row.previousElementSibling;
      if (prev) row.parentNode.insertBefore(row, prev);
    } else {
      const next = row.nextElementSibling;
      if (next) row.parentNode.insertBefore(next, row);
    }
  });

  // 提交前统一重排索引，保证 sort 顺序等于页面上的顺序
  document.addEventListener('submit', (ev) => {
    if (ev.target instanceof HTMLFormElement) resetFieldIndexes(ev.target);
  }, true);


  /* ---------------- 区块编辑器（古登堡式正文） ---------------- */
  const BE_TYPES = [
    ['paragraph', '段落'], ['h2', '二级标题'], ['h3', '三级标题'],
    ['quote', '引用'], ['ul', '无序列表'], ['ol', '有序列表'],
    ['code', '代码块'], ['image', '图片'], ['hr', '分隔线']
  ];
  const BE_SLASH = { p: 'paragraph', h2: 'h2', h3: 'h3', quote: 'quote', ul: 'ul', ol: 'ol', code: 'code', image: 'image', hr: 'hr' };

  function beGrow(el) {
    el.style.height = 'auto';
    el.style.height = Math.max(el.scrollHeight, 40) + 'px';
  }

  function beSerialize(root) {
    const out = [];
    root.querySelectorAll('[data-be-block]').forEach((node) => {
      const type = node.dataset.type;
      if (type === 'hr') { out.push({ type: 'hr' }); return; }
      if (type === 'image') {
        const media = node.querySelector('[data-be-media]');
        const alt = node.querySelector('[data-be-alt]');
        const id = media ? media.value.trim() : '';
        if (!id) { return; }
        out.push({ type: 'image', media_id: id, alt: alt ? alt.value.trim() : '' });
        return;
      }
      const ta = node.querySelector('textarea');
      const val = ta ? ta.value : '';
      if (type === 'ul' || type === 'ol') {
        const items = val.split('\n').map((x) => x.trim()).filter(Boolean);
        if (items.length) { out.push({ type: type, items: items }); }
        return;
      }
      if (val.trim() === '') { return; }
      out.push({ type: type, text: val });
    });
    return out;
  }

  function beSync(root) {
    const input = root.querySelector('[data-be-input]');
    if (input) { input.value = JSON.stringify(beSerialize(root)); }
  }

  function beNode(type, data) {
    data = data || {};
    const wrap = document.createElement('div');
    wrap.className = 'be-block';
    wrap.dataset.type = type;
    const opts = BE_TYPES.map(([v, l]) => '<option value="' + v + '"' + (v === type ? ' selected' : '') + '>' + l + '</option>').join('');
    wrap.innerHTML = '<div class="be-gutter"><select class="be-type" data-be-type>' + opts + '</select>' +
      '<div class="be-mini">' +
      '<button type="button" data-be-up title="上移">↑</button>' +
      '<button type="button" data-be-down title="下移">↓</button>' +
      '<button type="button" data-be-dup title="复制">⧉</button>' +
      '<button type="button" data-be-del title="删除">×</button>' +
      '</div></div><div class="be-body"></div>';
    const body = wrap.querySelector('.be-body');
    if (type === 'hr') {
      body.innerHTML = '<div class="be-hr"></div>';
      return wrap;
    }
    if (type === 'image') {
      body.innerHTML = '<div class="be-img-row">' +
        '<input type="text" data-be-media placeholder="媒体 ID 或 URL">' +
        '<input type="text" data-be-alt placeholder="替代文字 alt（可选）">' +
        '<button type="button" class="btn btn-sm" data-be-media-pick title="从媒体库选择 / 上传">选择媒体</button>' +
        '</div>';
      const mediaInput = body.querySelector('[data-be-media]');
      const altInput = body.querySelector('[data-be-alt]');
      const pickBtn = body.querySelector('[data-be-media-pick]');
      mediaInput.value = data.media_id || data.id || '';
      altInput.value = data.alt || '';
      if (pickBtn) {
        pickBtn.addEventListener('click', function () {
          // 优先用 Elementor 媒体选择器（如果当前页加载了 elementor.js）
          if (window.ElementorEditor && window.ElementorEditor.openMediaPicker) {
            window.ElementorEditor.openMediaPicker({ kind: 'image', old: mediaInput.value, tag: 'img' }, function (url) {
              mediaInput.value = url || '';
            });
          } else {
            // 回退：聚焦输入框让用户手动输入媒体 ID 或 URL
            mediaInput.focus();
            mediaInput.select();
            mediaInput.placeholder = '请粘贴媒体 ID 或 URL（如 /media/abc123 或 https://...）';
          }
        });
      }
      return wrap;
    }
    const ta = document.createElement('textarea');
    ta.className = 'be-text be-' + type;
    ta.rows = type === 'code' ? 6 : 3;
    if (type === 'ul' || type === 'ol') {
      ta.value = Array.isArray(data.items) ? data.items.join('\n') : '';
      ta.placeholder = '一行一项';
    } else {
      ta.value = typeof data.text === 'string' ? data.text : (typeof data.value === 'string' ? data.value : '');
      ta.placeholder = type === 'paragraph' ? '写点什么，回车换行；输入 /h2 可切成标题' : '标题内容';
    }
    body.appendChild(ta);
    requestAnimationFrame(() => beGrow(ta));
    return wrap;
  }

  function beReplace(root, node, type) {
    const data = {};
    if (node.dataset.type === 'image') {
      const media = node.querySelector('[data-be-media]');
      const alt = node.querySelector('[data-be-alt]');
      data.media_id = media ? media.value : '';
      data.alt = alt ? alt.value : '';
    } else {
      const ta = node.querySelector('textarea');
      const val = ta ? ta.value : '';
      if (node.dataset.type === 'ul' || node.dataset.type === 'ol') {
        data.items = val.split('\n').map((x) => x.trim()).filter(Boolean);
      } else {
        data.text = val;
      }
    }
    const next = beNode(type, type === 'image' ? data : (type === 'ul' || type === 'ol' ? { items: data.items || [] } : { text: data.text || '' }));
    node.replaceWith(next);
    beSync(root);
    const focusEl = next.querySelector('textarea, [data-be-media]');
    if (focusEl) { focusEl.focus(); }
  }

  function initBlockEditors(scope) {
    (scope || document).querySelectorAll('[data-block-editor]').forEach((root) => {
      if (root.dataset.beReady === '1') { return; }
      root.dataset.beReady = '1';
      const box = root.querySelector('[data-be-blocks]');
      const input = root.querySelector('[data-be-input]');
      let data = [];
      try { data = JSON.parse((input && input.value) || '[]'); } catch (e) { data = []; }
      if (!Array.isArray(data) || data.length === 0) { data = [{ type: 'paragraph', text: '' }]; }
      data.forEach((b) => {
        const type = (b && b.type) ? b.type : 'paragraph';
        const known = BE_TYPES.some(([v]) => v === type);
        box.appendChild(beNode(known ? type : 'paragraph', b || {}));
      });
      beSync(root);

      root.addEventListener('click', (ev) => {
        const up = ev.target.closest('[data-be-up]');
        const down = ev.target.closest('[data-be-down]');
        const del = ev.target.closest('[data-be-del]');
        const dup = ev.target.closest('[data-be-dup]');
        const add = ev.target.closest('[data-be-add]');
        const pick = ev.target.closest('[data-be-new]');
        const node = ev.target.closest('[data-be-block]');
        const menu = root.querySelector('[data-be-menu]');
        if (add) {
          if (menu) { menu.hidden = !menu.hidden; }
          return;
        }
        if (pick) {
          const type = pick.getAttribute('data-be-new');
          box.appendChild(beNode(type, {}));
          if (menu) { menu.hidden = true; }
          beSync(root);
          const ta = box.lastElementChild.querySelector('textarea');
          if (ta) { ta.focus(); }
          return;
        }
        if (!node) { return; }
        if (up && node.previousElementSibling) {
          box.insertBefore(node, node.previousElementSibling);
        } else if (down && node.nextElementSibling) {
          box.insertBefore(node.nextElementSibling, node);
        } else if (del) {
          node.remove();
          if (!box.children.length) { box.appendChild(beNode('paragraph', {})); }
        } else if (dup) {
          node.after(beNode(node.dataset.type, {
            text: (node.querySelector('textarea') || {}).value || '',
            items: ((node.querySelector('textarea') || {}).value || '').split('\n').filter(Boolean),
            media_id: (node.querySelector('[data-be-media]') || {}).value || '',
            alt: (node.querySelector('[data-be-alt]') || {}).value || ''
          }));
        } else {
          return;
        }
        beSync(root);
      });

      root.addEventListener('change', (ev) => {
        const sel = ev.target.closest('[data-be-type]');
        if (!sel) { return; }
        const node = sel.closest('[data-be-block]');
        if (node) { beReplace(root, node, sel.value); }
      });

      root.addEventListener('input', (ev) => {
        const node = ev.target.closest('[data-be-block]');
        if (ev.target.tagName === 'TEXTAREA') {
          beGrow(ev.target);
          if (node && (node.dataset.type === 'paragraph' || node.dataset.type === 'h2' || node.dataset.type === 'h3')) {
            const alias = ev.target.value.trim().toLowerCase();
            if (alias.length > 1 && alias[0] === '/') {
              const type = BE_SLASH[alias.slice(1)];
              if (type) {
                ev.target.value = '';
                beReplace(root, node, type);
                return;
              }
            }
          }
        }
        beSync(root);
      });

      root.addEventListener('submit', () => beSync(root), true);
    });
  }

  /* ---------------- 富文本编辑区 ---------------- */
  function initRichText(scope) {
    (scope || document).querySelectorAll('[data-rich-text]').forEach((root) => {
      if (root.dataset.rtReady === '1') { return; }
      root.dataset.rtReady = '1';
      const body = root.querySelector('[data-rt-body]');
      const input = root.querySelector('[data-rt-input]');
      if (!body || !input) { return; }
      const sync = () => {
        const html = body.innerHTML.trim();
        input.value = html === '<br>' ? '' : html;
      };
      root.querySelectorAll('[data-rt-cmd]').forEach((btn) => {
        btn.addEventListener('click', (ev) => {
          ev.preventDefault();
          const cmd = btn.getAttribute('data-rt-cmd');
          body.focus();
          if (cmd === 'link') {
            const url = window.prompt('链接地址（https://… 或 /path）', 'https://');
            if (!url) { return; }
            document.execCommand('createLink', false, url);
          } else if (cmd.indexOf('formatBlock:') === 0) {
            document.execCommand('formatBlock', false, cmd.slice(12));
          } else {
            document.execCommand(cmd, false, null);
          }
          sync();
        });
      });
      body.addEventListener('input', sync);
      body.addEventListener('blur', sync);
      body.addEventListener('paste', (ev) => {
        ev.preventDefault();
        const text = ((ev.clipboardData || window.clipboardData).getData('text/plain') || '');
        document.execCommand('insertText', false, text);
        sync();
      });
      root.addEventListener('submit', sync, true);
    });
  }

  /** 侧边栏公共状态：断点从 CSS 变量 --side-narrow 读取（单一来源），折叠态 flyout 支持键盘与点击 */
  const NAV_PREFIX = 'anglersites.nav.';
  const SIDEBAR_KEY = 'anglersites.sidebar';
  const getSidebar = () => document.getElementById('sidebar');
  const sidebarSite = () => {
    const el = getSidebar();
    return el ? (el.getAttribute('data-site') || '') : '';
  };
  const isNarrow = () => {
    const el = getSidebar();
    if (!el) { return false; }
    const v = window.getComputedStyle(el).getPropertyValue('--side-narrow').trim();
    return parseFloat(v) === 1;
  };
  const isRail = () => !isNarrow() && document.body.classList.contains('side-collapsed');
  const navKeyOf = (group) => NAV_PREFIX + (sidebarSite() ? sidebarSite() + '.' : '') + (group.getAttribute('data-group') || '');
  const readGroupState = (group) => {
    const key = navKeyOf(group);
    const legacyKey = NAV_PREFIX + (group.getAttribute('data-group') || '');
    try {
      const v = window.localStorage.getItem(key);
      if (v !== null) { return v; }
      return window.localStorage.getItem(legacyKey);
    } catch (e) { return null; }
  };
  const saveGroupState = (group, state) => {
    try { window.localStorage.setItem(navKeyOf(group), state); } catch (e) { /* 隐私模式忽略 */ }
  };
  const groupAria = (group) => {
    if (isRail()) { return group.classList.contains('open') ? 'true' : 'false'; }
    return group.classList.contains('collapsed') ? 'false' : 'true';
  };
  const closeOpenGroups = () => {
    document.querySelectorAll('.sidebar .nav-group.open').forEach((group) => {
      group.classList.remove('open');
      group.style.removeProperty('--flyout-top');
      const head = group.querySelector('.nav-group-head');
      if (head) { head.setAttribute('aria-expanded', groupAria(group)); }
    });
  };
  /** 折叠态 flyout 视口边界修正：底部溢出时上移，顶部溢出时下压 */
  const positionFlyout = (group) => {
    if (!isRail()) { return; }
    const body = group.querySelector('.nav-group-body');
    if (!body) { return; }
    group.style.removeProperty('--flyout-top');
    if (window.getComputedStyle(body).display === 'none') { return; }
    const rect = body.getBoundingClientRect();
    const vh = window.innerHeight;
    let shift = 0;
    if (rect.bottom > vh - 8) { shift = (vh - 8) - rect.bottom; }
    if (rect.top + shift < 8) { shift += 8 - (rect.top + shift); }
    if (shift !== 0) { group.style.setProperty('--flyout-top', shift.toFixed(1) + 'px'); }
  };

  /** 侧边栏分组折叠：状态按「站点 + 分组」存 localStorage（兼容旧 key）；当前页所在分组强制展开 */
  function initNavGroups() {
    const groups = document.querySelectorAll('.sidebar .nav-group');
    if (!groups.length) { return; }
    groups.forEach((group) => {
      const head = group.querySelector('.nav-group-head');
      const hasActive = !!group.querySelector('.nav-item.active');
      let collapsed = readGroupState(group) === 'collapsed';
      if (hasActive) { collapsed = false; } // 不在当前页藏掉自己的入口
      group.classList.toggle('collapsed', collapsed);
      if (!head) { return; }
      head.setAttribute('aria-expanded', collapsed ? 'false' : 'true');

      head.addEventListener('click', () => {
        if (isRail()) {
          // 折叠态：点图标切换 flyout，不写分组折叠偏好，避免展开侧栏后状态莫名变化
          const willOpen = !group.classList.contains('open');
          closeOpenGroups();
          if (willOpen) {
            group.classList.add('open');
            head.setAttribute('aria-expanded', 'true');
            positionFlyout(group);
          } else {
            head.setAttribute('aria-expanded', 'false');
          }
          return;
        }
        const next = group.classList.toggle('collapsed');
        head.setAttribute('aria-expanded', next ? 'false' : 'true');
        saveGroupState(group, next ? 'collapsed' : 'open');
      });

      group.addEventListener('mouseenter', () => { if (isRail()) { positionFlyout(group); } });
      group.addEventListener('mouseleave', () => {
        if (!isRail()) { return; }
        group.style.removeProperty('--flyout-top');
        if (!group.contains(document.activeElement)) {
          group.classList.remove('open');
          head.setAttribute('aria-expanded', 'false');
        }
      });
      group.addEventListener('focusin', () => {
        if (!isRail()) { return; }
        group.classList.add('open');
        head.setAttribute('aria-expanded', 'true');
        positionFlyout(group);
      });
      group.addEventListener('focusout', (ev) => {
        if (!isRail()) { return; }
        if (group.contains(ev.relatedTarget)) { return; }
        group.style.removeProperty('--flyout-top');
        if (!group.matches(':hover')) { group.classList.remove('open'); }
        if (!group.classList.contains('open')) { head.setAttribute('aria-expanded', 'false'); }
      });
    });

    document.addEventListener('click', (ev) => {
      if (!isRail()) { return; }
      if (ev.target && ev.target.closest && ev.target.closest('.sidebar .nav-group')) { return; }
      closeOpenGroups();
    });
  }

  function initSidebar() {
    const btn = document.getElementById('side-toggle');
    if (!btn) { return; }
    const body = document.body;
    const narrow = () => isNarrow();
    const sync = () => {
      const isNarrowNow = narrow();
      const open = isNarrowNow
        ? body.classList.contains('side-open')
        : !body.classList.contains('side-collapsed');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      const sidebar = getSidebar();
      if (sidebar) {
        if (isNarrowNow && !open) {
          sidebar.setAttribute('inert', '');
          sidebar.setAttribute('aria-hidden', 'true');
        } else {
          sidebar.removeAttribute('inert');
          sidebar.removeAttribute('aria-hidden');
        }
      }
    };
    const focusFirstInSidebar = () => {
      const sidebar = getSidebar();
      if (!sidebar) { return; }
      const all = sidebar.querySelectorAll('a[href], button:not([disabled])');
      const first = Array.prototype.find.call(all, (el) => el.getClientRects().length > 0);
      if (first && typeof first.focus === 'function') { first.focus(); }
    };
    const closeMobileNav = (returnFocus) => {
      body.classList.remove('side-open');
      closeOpenGroups();
      sync();
      if (returnFocus) { btn.focus(); }
    };
    try {
      const v = window.localStorage.getItem(SIDEBAR_KEY);
      if (v === 'open') { body.classList.remove('side-collapsed'); } else { body.classList.add('side-collapsed'); }
    } catch (e) { /* 隐私模式下忽略 */ }
    btn.addEventListener('click', () => {
      if (narrow()) {
        if (!body.classList.contains('side-open')) {
          body.classList.add('side-open');
          sync();
          focusFirstInSidebar();
        } else {
          closeMobileNav(true);
        }
        return;
      }
      body.classList.toggle('side-collapsed');
      closeOpenGroups();
      try {
        window.localStorage.setItem(SIDEBAR_KEY, body.classList.contains('side-collapsed') ? 'collapsed' : 'open');
      } catch (e) { /* 忽略 */ }
      sync();
    });
    const backdrop = document.getElementById('side-backdrop');
    if (backdrop) { backdrop.addEventListener('click', () => closeMobileNav(true)); }
    document.addEventListener('keydown', (ev) => {
      if (ev.key === 'Escape') {
        const openGroup = document.querySelector('.sidebar .nav-group.open');
        const activeEl = document.activeElement;
        const activeInGroup = isRail() && activeEl && activeEl.closest && activeEl.closest('.sidebar .nav-group');
        if (openGroup || activeInGroup) {
          closeOpenGroups();
          // 折叠态 :focus-within 仍会显示 flyout，把焦点移出分组才能真正关闭
          if (activeInGroup) { btn.focus(); }
          return;
        }
        if (body.classList.contains('side-open')) { closeMobileNav(true); return; }
      }
      if (ev.key === 'Tab' && narrow() && body.classList.contains('side-open')) {
        const sidebar = getSidebar();
        if (!sidebar) { return; }
        const all = sidebar.querySelectorAll('a[href], button:not([disabled]):not([tabindex="-1"])');
        const items = Array.prototype.filter.call(all, (el) => el.getClientRects().length > 0);
        if (!items.length) { return; }
        const first = items[0];
        const last = items[items.length - 1];
        if (ev.shiftKey && document.activeElement === first) {
          ev.preventDefault();
          last.focus();
        } else if (!ev.shiftKey && document.activeElement === last) {
          ev.preventDefault();
          first.focus();
        }
      }
    });
    window.addEventListener('resize', () => {
      if (!narrow()) { body.classList.remove('side-open'); closeOpenGroups(); }
      sync();
    });
    sync();
  }

  function initEditors(scope) {
    initBlockEditors(scope);
    initRichText(scope);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => { initSidebar(); initNavGroups(); initEditors(document); });
  } else {
    initSidebar();
    initNavGroups();
    initEditors(document);
  }

  return { openDrawer, closeDrawer, uploadFile, resetFieldIndexes, initEditors };
})();
window.AnglerSites = AnglerSites;

/* 标题 → slug 自动生成（尊重手动编辑；按站点规则：分隔符/大小写/长度） */
(function () {
  function slugOf(v, sep, lower, max) {
    var s = String(v == null ? '' : v).trim();
    s = s.replace(/[^A-Za-z0-9]+/g, sep);
    s = s.replace(new RegExp('\\' + sep + '{2,}', 'g'), sep);
    s = s.replace(new RegExp('^\\' + sep + '|\\' + sep + '$', 'g'), '');
    if (lower) { s = s.toLowerCase(); }
    if (max > 0 && s.length > max) { s = s.slice(0, max).replace(new RegExp('\\' + sep + '$'), ''); }
    return s;
  }
  function init() {
    var forms = document.querySelectorAll('form[data-slug-sep]');
    Array.prototype.forEach.call(forms, function (f) {
      var t = f.querySelector('input[name="f_title"]');
      var g = f.querySelector('input[name="f_slug"]');
      if (!t || !g) { return; }
      var sep = f.getAttribute('data-slug-sep') || '-';
      var lower = f.getAttribute('data-slug-lower') === '1';
      var max = parseInt(f.getAttribute('data-slug-max') || '80', 10);
      var manual = g.value.trim() !== '';
      g.addEventListener('input', function () { manual = true; });
      t.addEventListener('input', function () {
        if (manual) { return; }
        var v = slugOf(t.value, sep, lower, max);
        if (v !== '') { g.value = v; }
      });
    });
  }
  if (document.readyState !== 'loading') { init(); } else { document.addEventListener('DOMContentLoaded', init); }
})();
