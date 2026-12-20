<?php
/** @var array $site */ /** @var array $collection */ /** @var array $types */
$base = '/admin/s/' . Str::h($site['slug']);
$c = $collection;
?>
<div class="page-head">
  <div>
    <h1><?= Str::h($c['name']) ?> <span class="badge badge-muted mono"><?= Str::h($c['slug']) ?></span></h1>
    <div class="sub">字段结构改动即时生效，已发布内容不用重新发布也能读到新字段。</div>
  </div>
  <div class="row">
      <a class="btn btn-sm" href="<?= $base ?>/collections">← 返回内容类型</a>
      <a class="btn btn-sm" href="<?= $base ?>/entries?collection=<?= Str::h($c['slug']) ?>">查看文章</a>
  </div>
</div>

<form method="post" action="<?= $base ?>/collections/<?= Str::h($c['id']) ?>">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">

  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-head"><h2>内容类型信息</h2></div>
    <div class="card-pad">
      <div class="grid-2">
        <div class="field">
          <label for="e-name">显示名</label>
          <input type="text" id="e-name" name="name" value="<?= Str::h((string) $c['name']) ?>" required>
        </div>
        <div class="field">
          <label for="e-url">URL 模板</label>
          <input type="text" id="e-url" name="url_pattern" value="<?= Str::h((string) ($c['url_pattern'] ?? '')) ?>" placeholder="/<?= Str::h((string) $c['slug']) ?>/{slug}">
          <div class="hint">留空表示这条内容类型不做前台独立路由。内容类型标识与类型不可改。</div>
        </div>
      </div>
    </div>
  </div>

  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <h2>字段结构</h2>
      <span class="muted" style="font-size:12.5px"><?= count($c['fields']) ?> 个字段 · <?= (int) $c['entry_count'] ?> 条内容</span>
    </div>
    <div class="card-pad">
      <?= Views::render('partial/field_editor', ['rows' => $c['fields'], 'types' => $types]) ?>
    </div>
  </div>

  <div class="row" style="gap:var(--s2)">
    <button class="btn btn-primary" type="submit">保存字段结构</button>
    <span class="muted" style="font-size:12.5px">删除字段只删定义，文章里已存的数据不清理。</span>
  </div>
</form>
