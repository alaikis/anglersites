<?php
/** @var array $site */ /** @var array $types */
$base = '/admin/s/' . Str::h((string) $site['slug']);
?>
<div class="page-head">
  <div>
    <h1>新建内容类型</h1>
    <div class="sub">内容类型决定字段结构；保存后进入该类型详情页，可继续调整字段。</div>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/collections">← 返回内容类型</a>
  </div>
</div>

<form method="post" action="<?= $base ?>/collections" class="card">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <div class="card-pad">
    <div class="grid-2">
      <div class="field">
        <label for="c-slug">内容类型标识</label>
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
      <label>字段结构</label>
      <div class="hint" style="margin-top:0;margin-bottom:var(--s2)">按顺序添加字段；留空则自动带「标题 / 路径 / 正文」三个字段。</div>
      <?= Views::render('partial/field_editor', ['rows' => [], 'types' => $types ?? []]) ?>
    </div>
  </div>
  <div class="card-pad row" style="gap:var(--s2);border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit">创建内容类型</button>
    <a class="btn" href="<?= $base ?>/collections">取消</a>
  </div>
</form>
