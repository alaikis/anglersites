<?php /** @var array $site */ /** @var array $tpl */ /** @var array $slots */ /** @var bool $isNew */ ?>
<?php
$slug = (string) $site['slug'];
$id = (string) ($tpl['id'] ?? '');
$tokens = $tpl['tokens'] ?? [];
$previewBase = '/admin/s/' . rawurlencode($slug) . '/templates/preview';
?>
<div class="page-head" data-site-theme-view="1">
  <div>
    <h1><?= $isNew ? '新建站点外观模板' : '编辑站点外观模板' ?></h1>
    <p class="muted" style="margin:6px 0 0">
      <?= $isNew ? '先起个名，右边的预览会跟着你调。' : '改完点保存，再去模板列表点“启用”才对外生效。' ?>
      <?php if (!$isNew && $id !== ''): ?> · key <code><?= Str::h((string) ($tpl['key'] ?? '')) ?></code><?php endif; ?>
    </p>
  </div>
  <div class="row" style="gap:var(--s3)">
    <a class="btn" href="/admin/s/<?= Str::h($slug) ?>/templates">返回列表</a>
  </div>
</div>

<?php if (!$isNew && $id !== '' && ($aiReady['ok'] ?? false)): ?>
<section class="card ai-panel">
  <div class="card-head">
    <h3 style="margin:0">让 AI 配一套外观</h3>
    <span class="badge">只改颜色、字号、圆角这些参数</span>
  </div>
  <div class="card-pad">
    <form method="post" action="/admin/s/<?= Str::h($slug) ?>/templates/<?= Str::h($id) ?>/ai/style" class="ai-form">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <div class="field">
        <label class="label">想要什么感觉</label>
        <input type="text" name="hint" placeholder="比如：海边清晨，冷色调，字大一点好读">
      </div>
      <div class="ai-actions">
        <button class="btn" type="submit">给我方案</button>
        <span class="muted" style="font-size:12px">不会动你的 CSS 和脚本，只给参数值，确认了才应用</span>
      </div>
    </form>

    <?php foreach (($aiSkinRuns ?? []) as $r): ?>
      <?php $j = (array) ($r['output_json_decoded'] ?? []); ?>
      <article class="ai-suggest">
        <div class="ai-suggest-head">
          <span class="badge">待确认</span>
          <span class="muted"><?= Str::h(Views::time((string) ($r['created_at'] ?? ''))) ?></span>
        </div>
        <?php if (!empty($j['reason'])): ?>
          <p class="ai-suggest-text"><?= Str::h((string) $j['reason']) ?></p>
        <?php endif; ?>
        <?php if (!empty($j['tokens']) && is_array($j['tokens'])): ?>
          <table class="table" style="margin:var(--s2) 0">
            <thead><tr><th>参数</th><th>建议值</th></tr></thead>
            <tbody>
              <?php foreach ($j['tokens'] as $k => $v): ?>
                <tr><td><code><?= Str::h((string) $k) ?></code></td><td><?= Str::h((string) $v) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
        <?php if (!empty($j['skeleton'])): ?>
          <details>
            <summary>看看页面骨架建议</summary>
            <pre class="ai-suggest-text" style="overflow:auto"><?= Str::h((string) $j['skeleton']) ?></pre>
          </details>
        <?php endif; ?>
        <form method="post" action="/admin/s/<?= Str::h($slug) ?>/templates/<?= Str::h($id) ?>/ai/apply" class="ai-actions">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <input type="hidden" name="run_id" value="<?= Str::h((string) $r['id']) ?>">
          <button class="btn btn-sm" type="submit">应用到这套模板</button>
        </form>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<form method="post" action="/admin/s/<?= Str::h($slug) ?>/templates/save" id="tpl-form" class="tpl-layout">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <input type="hidden" name="id" value="<?= Str::h($id) ?>">

  <div class="tpl-controls">
    <div class="card">
      <label class="tpl-field">
        <span class="tpl-label">模板名称</span>
        <input class="input" type="text" name="name" value="<?= Str::h((string) ($tpl['name'] ?? '')) ?>" maxlength="60" required>
      </label>
    </div>

    <div class="card">
      <div class="tpl-section">外观参数</div>
      <?php foreach ($slots as $key => $slot): $val = $tokens[$key] ?? ($slot['default'] ?? ''); ?>
        <label class="tpl-field">
          <span class="tpl-label">
            <?= Str::h((string) $slot['label']) ?>
            <?php if (!empty($slot['hint'])): ?><em class="tpl-hint"><?= Str::h((string) $slot['hint']) ?></em><?php endif; ?>
          </span>
          <?php if ($slot['type'] === 'color'): ?>
            <span class="tpl-color">
              <input type="color" name="tokens[<?= Str::h((string) $key) ?>]" value="<?= Str::h((string) $val) ?>">
              <code class="tpl-color-val"><?= Str::h((string) $val) ?></code>
            </span>
          <?php elseif ($slot['type'] === 'range'): ?>
            <span class="tpl-range">
              <input type="range" name="tokens[<?= Str::h((string) $key) ?>]"
                     min="<?= (int) $slot['min'] ?>" max="<?= (int) $slot['max'] ?>" step="<?= (int) $slot['step'] ?>"
                     value="<?= (int) $val ?>">
              <code class="tpl-range-val"><?= (int) $val ?><?= Str::h((string) ($slot['unit'] ?? '')) ?></code>
            </span>
          <?php elseif ($slot['type'] === 'choice'): ?>
            <select class="input" name="tokens[<?= Str::h((string) $key) ?>]">
              <?php foreach ($slot['options'] as $ov => $ol): ?>
                <option value="<?= Str::h((string) $ov) ?>" <?= (string) $val === (string) $ov ? 'selected' : '' ?>><?= Str::h((string) $ol) ?></option>
              <?php endforeach; ?>
            </select>
          <?php else: ?>
            <input class="input" type="text" name="tokens[<?= Str::h((string) $key) ?>]" value="<?= Str::h((string) $val) ?>" maxlength="80">
          <?php endif; ?>
        </label>
      <?php endforeach; ?>
    </div>

    <div class="card">
      <div class="tpl-section">页面骨架（模板源）</div>
      <p class="muted" style="font-size:12px;margin:0 0 8px;line-height:1.7">
        在这里直接写 HTML，再用 <code>[[tag:ref]]</code> 把内容插进来。留空就用系统默认骨架。<br>
        标签不认的会原样留在页面上，不会把页面搞崩；脚本、iframe、on* 事件一律被过滤掉。
      </p>
      <div class="tag-picker" id="tag-picker">
        <button type="button" class="btn btn-sm" data-tag="[[field:title]]">标题</button>
        <button type="button" class="btn btn-sm" data-tag="[[field:body]]">正文</button>
        <button type="button" class="btn btn-sm" data-tag="[[field:excerpt limit=120]]">摘要</button>
        <button type="button" class="btn btn-sm" data-tag="[[field:date]]">日期</button>
        <button type="button" class="btn btn-sm" data-tag="[[list:posts limit=10]]">文章列表</button>
        <button type="button" class="btn btn-sm" data-tag='[[media:cover img alt="首图"]]'>图片</button>
        <button type="button" class="btn btn-sm" data-tag="[[term:category name]]">分类</button>
        <button type="button" class="btn btn-sm" data-tag="[[site:name]]">站点名</button>
        <button type="button" class="btn btn-sm" data-tag='[[field:title when="device=mobile"]]'>按条件显示</button>
      </div>
      <textarea class="input tpl-body" name="body" id="tpl-body" rows="16" spellcheck="false"
                placeholder="&lt;article&gt;&#10;  &lt;h1&gt;[[field:title]]&lt;/h1&gt;&#10;  &lt;div class=&quot;prose&quot;&gt;[[field:body]]&lt;/div&gt;&#10;&lt;/article&gt;"><?= Str::h((string) ($tpl['body'] ?? '')) ?></textarea>
    </div>

    <div class="card">
      <div class="tpl-section">自定义 CSS（可选）</div>
      <p class="muted" style="font-size:12px;margin:0 0 8px;line-height:1.7">
        想改上面没覆盖的细节就写这里，会追加到主题样式末尾。外部链接、脚本、@import 会被过滤掉。
      </p>
      <textarea class="input tpl-css" name="css" rows="8" spellcheck="false" placeholder=".post-item h2 { letter-spacing: .01em; }"><?= Str::h((string) ($tpl['css'] ?? '')) ?></textarea>
    </div>

    <div class="row" style="gap:var(--s3)">
      <button class="btn btn-primary" type="submit">保存模板</button>
      <a class="btn" href="/admin/s/<?= Str::h($slug) ?>/templates">取消</a>
    </div>
  </div>

  <div class="tpl-preview">
    <div class="tpl-preview-head">
      <span>实时预览（未保存也会变）</span>
      <span class="row" style="gap:6px">
        <button class="btn btn-sm" type="button" data-tpl-path="/">首页</button>
        <a class="btn btn-sm" href="<?= Str::h($previewBase) ?>?<?= Str::h(http_build_query(['id' => $id])) ?>" target="_blank" rel="noopener">新窗口打开</a>
      </span>
    </div>
    <iframe id="tpl-preview" class="tpl-frame" title="模板预览" src="<?= Str::h($previewBase) . '?' . Str::h(http_build_query(['id' => $id])) ?>"></iframe>
  </div>
</form>

<script>
(function () {
  var form = document.getElementById('tpl-form');
  var frame = document.getElementById('tpl-preview');
  if (!form || !frame) { return; }

  var base = <?= json_encode($previewBase, JSON_UNESCAPED_UNICODE) ?>;
  var timer = null;
  var path = '/';

  function refresh() {
    var params = new URLSearchParams(new FormData(form));
    params.delete('_csrf');
    params.set('path', path);
    frame.src = base + '?' + params.toString();
  }

  function schedule() {
    if (timer) { clearTimeout(timer); }
    timer = setTimeout(refresh, 350);
  }

  form.addEventListener('input', function (e) {
    var t = e.target;
    if (t && t.type === 'color') {
      var code = t.parentNode && t.parentNode.querySelector('.tpl-color-val');
      if (code) { code.textContent = t.value; }
    }
    if (t && t.type === 'range') {
      var out = t.parentNode && t.parentNode.querySelector('.tpl-range-val');
      if (out) { out.textContent = t.value + 'px'; }
    }
    schedule();
  });
  form.addEventListener('change', schedule);
  form.addEventListener('submit', function () { if (timer) { clearTimeout(timer); } });

  Array.prototype.forEach.call(document.querySelectorAll('[data-tpl-path]'), function (btn) {
    btn.addEventListener('click', function () {
      path = btn.getAttribute('data-tpl-path') || '/';
      refresh();
    });
  });

  // 标签 picker：点一下就把标签插到光标位置，省得手敲括号
  var picker = document.getElementById('tag-picker');
  var body = document.getElementById('tpl-body');
  if (picker && body) {
    picker.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('[data-tag]') : null;
      if (!btn) { return; }
      var tag = btn.getAttribute('data-tag') || '';
      var start = body.selectionStart || 0;
      var end = body.selectionEnd || 0;
      body.value = body.value.slice(0, start) + tag + body.value.slice(end);
      body.focus();
      body.selectionStart = body.selectionEnd = start + tag.length;
      schedule();
    });
  }
})();
</script>
