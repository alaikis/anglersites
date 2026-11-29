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
    const begin = await fetch('/api/media/begin', {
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
    const done = await fetch('/api/media/' + b.media.id + '/complete', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Site-Id': siteSlug },
      body: JSON.stringify({})
    });
    if (!done.ok) throw new Error('complete 失败');
    return (await done.json()).media;
  }

  return { openDrawer, closeDrawer, uploadFile };
})();
window.AnglerSites = AnglerSites;
