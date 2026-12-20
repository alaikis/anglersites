<?php
/** @var array $designs */
/** @var array $site */
$base = '/admin/s/' . $site['slug'];
$home = null;
foreach ($designs as $d) {
    if ((string) $d['slug'] === PageDesign::HOME_SLUG) {
        $home = $d;
        break;
    }
}
$others = array_values(array_filter($designs, static fn(array $d): bool => (string) $d['slug'] !== PageDesign::HOME_SLUG));
$statusBadge = static fn(string $st): string => $st === 'published' ? 'badge-success' : ($st === 'trashed' ? 'badge-danger' : 'badge-muted');
$statusText = static fn(string $st): string => $st === 'published' ? '已发布' : ($st === 'trashed' ? '已废弃' : '草稿');
?>
<div class="page-head">
  <div>
    <h1>整页设计</h1>
    <div class="sub">可视化设计整页布局：section / columns / blocks 三层嵌套，所见即所得。</div>
  </div>
  <a class="btn btn-primary" href="#" onclick="document.getElementById('pd-create').style.display='block';return false;">＋ 新建设计</a>
</div>

<div class="card card-pad" style="margin-bottom:var(--s4)">
  <div class="row" style="justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
    <div style="min-width:0">
      <strong>首页设计</strong>
      <div class="muted" style="font-size:12.5px;margin-top:4px">
        <?php if ($home): ?>
          首页 `/` 由这份整页设计渲染（section / columns / blocks，支持条件区块）；发布后立即生效。
          当前状态：<span class="badge <?= $statusBadge((string) $home['status']) ?>"><?= $statusText((string) $home['status']) ?></span>
        <?php else: ?>
          把首页做成独立的整页设计文档（section / columns / blocks，支持条件区块）。未创建时首页回退旧模板（首页文章 + 模板 body）。
        <?php endif; ?>
      </div>
    </div>
    <div class="row" style="gap:8px;flex-wrap:wrap">
      <?php if ($home): ?>
        <a class="btn btn-primary" href="<?= Str::h($base) ?>/page-designs/<?= Str::h($home['id']) ?>/edit">编辑首页</a>
        <form method="post" action="<?= Str::h($base) ?>/page-designs/<?= Str::h($home['id']) ?>/status" style="display:inline">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <input type="hidden" name="status" value="<?= $home['status'] === 'published' ? 'draft' : 'published' ?>">
          <button class="btn btn-sm" type="submit"><?= $home['status'] === 'published' ? '下线' : '发布' ?></button>
        </form>
      <?php else: ?>
        <a class="btn btn-primary" href="<?= Str::h($base) ?>/page-designs/home">新建首页设计</a>
      <?php endif; ?>
    </div>
  </div>
</div>

<div id="pd-create" class="card" style="display:none">
  <form method="post" action="<?= $base ?>/page-designs">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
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
  <?php foreach ($others as $d): ?>
    <tr>
      <td><code><?= Str::h($d['slug']) ?></code></td>
      <td><?= Str::h($d['name']) ?></td>
      <td><span class="badge <?= $statusBadge((string) $d['status']) ?>"><?= $statusText((string) $d['status']) ?></span></td>
      <td><?= Str::h($d['updated_at']) ?></td>
      <td style="white-space:nowrap">
        <a href="<?= Str::h($base) ?>/page-designs/<?= Str::h($d['id']) ?>/edit">编辑</a>
        <form method="post" action="<?= Str::h($base) ?>/page-designs/<?= Str::h($d['id']) ?>/status" style="display:inline">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <input type="hidden" name="status" value="<?= $d['status'] === 'published' ? 'draft' : 'published' ?>">
          <button type="submit" class="btn btn-sm"><?= $d['status'] === 'published' ? '下线' : '发布' ?></button>
        </form>
        <form method="post" action="<?= Str::h($base) ?>/page-designs/<?= Str::h($d['id']) ?>/delete" style="display:inline" onsubmit="return confirm('确认删除？')">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <button type="submit" class="btn btn-sm btn-danger">删除</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if ($others === []): ?>
    <tr><td colspan="5" class="text-muted">暂无其它设计，点「新建设计」开始</td></tr>
  <?php endif; ?>
  </tbody>
</table>
