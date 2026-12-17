<?php
/** @var array $site @var string $base @var string $csrf @var int $libraryCount @var int $themeCount @var int $pageDesignCount */
?>
<div class="page-head">
  <div>
    <h1>导入导出</h1>
    <div class="sub">模板（库 + 主题模板）与整页设计 JSON 导出/导入；格式 <code>anglersites.elementor/v1</code>。导入为原子事务，非法/超限/冲突不写入。</div>
  </div>
  <div>
    <a class="btn" href="<?= Str::h($base . '/templates/library') ?>">模板库</a>
    <a class="btn" href="<?= Str::h($base . '/templates/theme') ?>">主题模板</a>
  </div>
</div>

<div class="grid-2" style="align-items:start">
  <div class="card" style="padding:16px">
    <h2 style="margin:0 0 6px;font-size:15px">导出 JSON</h2>
    <p class="muted" style="font-size:12px;margin:0 0 10px">当前站点：模板库 <?= (int) $libraryCount ?> 个 · 主题模板 <?= (int) $themeCount ?> 个 · 整页设计 <?= (int) $pageDesignCount ?> 个。导出不包含站点密钥/敏感设置，媒体保留 /media/{id} 引用。</p>
    <form method="post" action="<?= Str::h($base . '/elementor/export') ?>" id="el-export-form">
      <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
      <input type="hidden" name="download" value="1">
      <div style="display:flex;flex-direction:column;gap:6px;margin-bottom:10px">
        <label><input type="checkbox" name="include_templates" value="1" checked> 模板（模板库 + 主题模板）</label>
        <label><input type="checkbox" name="include_page_designs" value="1"> 整页设计文档</label>
      </div>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <select name="kind">
          <option value="">全部模板</option>
          <option value="library">仅模板库</option>
          <option value="theme">仅主题模板</option>
        </select>
        <button class="btn btn-primary" type="submit">导出 JSON 文件</button>
      </div>
    </form>
  </div>

  <div class="card" style="padding:16px">
    <h2 style="margin:0 0 6px;font-size:15px">导入 JSON</h2>
    <p class="muted" style="font-size:12px;margin:0 0 10px">粘贴或选择 <code>.json</code> 文件（≤ 2MB）。<code>copy</code> 生成新 ID 并重映射 template_ref；<code>overwrite</code> 按同 ID 更新并校验 rev。</p>
    <form method="post" action="<?= Str::h($base . '/elementor/import') ?>" id="el-import-form">
      <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
        <input type="file" id="el-import-file" accept=".json,application/json">
        <select name="mode" id="el-import-mode">
          <option value="copy">copy（副本，新 ID）</option>
          <option value="overwrite">overwrite（同 ID 更新）</option>
        </select>
      </div>
      <textarea id="el-import-payload" name="payload" rows="10" spellcheck="false" placeholder='{"format":"anglersites.elementor/v1","version":1,"templates":[],"page_designs":[]}' style="width:100%;box-sizing:border-box;font-family:ui-monospace,monospace;font-size:12px"></textarea>
      <div style="display:flex;gap:8px;align-items:center;margin-top:8px;flex-wrap:wrap">
        <button class="btn btn-primary" type="submit">导入</button>
        <span class="muted" id="el-import-result" style="font-size:12px" aria-live="polite"></span>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var file = document.getElementById('el-import-file');
  var ta = document.getElementById('el-import-payload');
  var result = document.getElementById('el-import-result');
  if (file && ta) {
    file.addEventListener('change', function () {
      var f = file.files && file.files[0];
      if (!f) return;
      var reader = new FileReader();
      reader.onload = function () { ta.value = String(reader.result || ''); };
      reader.readAsText(f);
    });
  }
  var form = document.getElementById('el-import-form');
  if (form && ta) {
    form.addEventListener('submit', function (ev) {
      if (!window.fetch) return;
      ev.preventDefault();
      var csrfInput = form.querySelector('input[name="_csrf"]');
      var modeInput = form.querySelector('select[name="mode"]');
      var payload = ta.value.trim();
      if (!payload) { if (result) result.textContent = '请粘贴或选择 JSON 内容'; return; }
      if (result) result.textContent = '导入中…';
      fetch(form.action, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Elementor': '1' },
        body: JSON.stringify({ _csrf: csrfInput ? csrfInput.value : '', payload: payload, mode: modeInput ? modeInput.value : 'copy' })
      }).then(function (res) {
        return res.text().then(function (txt) {
          var data = {};
          try { data = JSON.parse(txt || '{}'); } catch (e) { data = {}; }
          return { ok: res.ok, data: data };
        });
      }).then(function (r) {
        if (!result) return;
        if (r.data && r.data.ok) {
          result.textContent = '导入成功：模板 ' + ((r.data.created && r.data.created.templates) || 0) + '，页设计 ' + ((r.data.created && r.data.created.page_designs) || 0) + (r.data.warnings && r.data.warnings.length ? '，警告 ' + r.data.warnings.length + ' 条' : '');
        } else {
          var errs = (r.data && r.data.errors) || [];
          var msg = (r.data && (r.data.error || r.data.message)) || (errs.length ? errs[0].message || errs[0].target : '导入失败');
          result.textContent = '导入失败：' + msg + (errs.length > 1 ? '（共 ' + errs.length + ' 项错误）' : '');
        }
      }).catch(function () { if (result) result.textContent = '导入请求失败'; });
    });
  }
})();
</script>
