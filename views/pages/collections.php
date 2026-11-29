<?php
/** @var array $site */ /** @var array $collections */
?>
<div class="page-head">
  <div>
    <h1>内容模型</h1>
    <div class="sub">集合决定字段结构；改动字段会影响前台模板取值。</div>
  </div>
</div>

<?php if (!$collections): ?>
  <div class="card empty"><h3>还没有集合</h3><p>先建一个 posts 试试。</p></div>
<?php endif; ?>

<?php foreach ($collections as $c): ?>
  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <div class="row" style="gap:var(--s3)">
        <h2><?= Str::h($c['name']) ?></h2>
        <span class="badge badge-muted mono"><?= Str::h($c['slug']) ?></span>
        <span class="badge badge-muted"><?= $c['kind'] === 'singleton' ? '单例' : '列表' ?></span>
        <span class="muted" style="font-size:12.5px"><?= (int) $c['entry_count'] ?> 条内容</span>
      </div>
      <div class="row">
        <?php if ($c['url_pattern']): ?><span class="muted mono" style="font-size:12px"><?= Str::h($c['url_pattern']) ?></span><?php endif; ?>
        <a class="btn btn-sm" href="/admin/s/<?= Str::h($site['slug']) ?>/entries?collection=<?= Str::h($c['slug']) ?>">查看内容</a>
      </div>
    </div>
    <table>
      <thead><tr><th style="width:180px">字段</th><th style="width:140px">类型</th><th style="width:90px">必填</th><th>选项</th></tr></thead>
      <tbody>
      <?php foreach ($c['fields'] as $f): ?>
        <tr>
          <td><span class="mono"><?= Str::h($f['slug']) ?></span> <span class="muted">/ <?= Str::h($f['label']) ?></span></td>
          <td><span class="badge badge-muted"><?= Str::h($f['type']) ?></span></td>
          <td><?= (int) $f['required'] === 1 ? '是' : '<span class="muted">否</span>' ?></td>
          <td class="mono muted" style="font-size:12px"><?= Str::h($f['options_json'] === '{}' ? '—' : $f['options_json']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endforeach; ?>

<div class="card">
  <div class="card-head"><h2>新建集合</h2></div>
  <form method="post" action="/admin/s/<?= Str::h($site['slug']) ?>/collections" class="card-pad">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <div class="grid-2">
      <div class="field">
        <label for="c-slug">集合标识</label>
        <input type="text" id="c-slug" name="slug" placeholder="products" required pattern="[a-z0-9\-]+">
        <div class="hint">小写字母、数字、连字符，创建后不建议改。</div>
      </div>
      <div class="field">
        <label for="c-name">显示名</label>
        <input type="text" id="c-name" name="name" placeholder="产品" required>
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="c-kind">类型</label>
        <select id="c-kind" name="kind">
          <option value="collection">列表（多条）</option>
          <option value="singleton">单例（只有一条）</option>
        </select>
      </div>
      <div class="field">
        <label for="c-url">URL 模板</label>
        <input type="text" id="c-url" name="url_pattern" placeholder="/products/{slug}">
      </div>
    </div>
    <div class="field">
      <label for="c-fields">字段定义（JSON 数组）</label>
      <textarea id="c-fields" name="fields_json" rows="6" spellcheck="false">[
  {"slug":"title","label":"标题","type":"string","required":1},
  {"slug":"slug","label":"路径","type":"slug","required":1},
  {"slug":"body","label":"正文","type":"portableText"}
]</textarea>
      <div class="hint">类型可选：string / text / number / boolean / datetime / select / reference / slug / portableText / json / media</div>
    </div>
    <button class="btn btn-primary" type="submit">创建集合</button>
  </form>
</div>
