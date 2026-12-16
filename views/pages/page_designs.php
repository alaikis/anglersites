<?php
/** @var array $designs */
/** @var array $site */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>整页设计</h1>
    <div class="sub">可视化设计整页布局：section / columns / blocks 三层嵌套，所见即所得。</div>
  </div>
  <a class="btn btn-primary" href="#" onclick="document.getElementById('pd-create').style.display='block';return false;">＋ 新建设计</a>
</div>

<div id="pd-create" class="card" style="display:none">
  <form method="post" action="<?= $base ?>/page-designs">
    <input type="hidden" name="_csrf" value="<?= Str::h($site['csrf'] ?? '') ?>">
    <div class="form-row">
      <label>slug <input type="text" name="slug" placeholder="about" required></label>
      <label>名称 <input type="text" name="name" placeholder="关于页"></label>
    </div>
    <div class="form-actions"><button type="submit" class="btn">创建</button></div>
  </form>
</div>

<table class="data-table">
  <thead><tr><th>slug</th><th>名称</th><th>状态</th><th>更新时间</th><th>操作</th></tr></thead>
  <tbody>
  <?php foreach ($designs as $d): ?>
    <tr>
      <td><code><?= Str::h($d['slug']) ?></code></td>
      <td><?= Str::h($d['name']) ?></td>
      <td><?= Str::h($d['status']) ?></td>
      <td><?= Str::h($d['updated_at']) ?></td>
      <td>
        <a href="<?= $base ?>/page-designs/<?= Str::h($d['id']) ?>/edit">编辑</a>
        <form method="post" action="<?= $base ?>/page-designs/<?= Str::h($d['id']) ?>/delete" style="display:inline" onsubmit="return confirm('确认删除？')">
          <input type="hidden" name="_csrf" value="<?= Str::h($site['csrf'] ?? '') ?>">
          <button type="submit" class="btn btn-sm btn-danger">删除</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if ($designs === []): ?>
    <tr><td colspan="5" class="text-muted">暂无设计，点「新建设计」开始</td></tr>
  <?php endif; ?>
  </tbody>
</table>
