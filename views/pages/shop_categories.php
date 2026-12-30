<?php
/** @var array $site */ /** @var array $categories */
$base = '/admin/s/' . Str::h((string) $site['slug']);
?>
<div class="page-head">
  <div>
    <h1>商品分类</h1>
    <div class="sub">分类树（父子关系）；商品单归属一个分类；前台分类页 /shop/category/{slug}。</div>
  </div>
  <div class="row">
    <a class="btn btn-primary" href="<?= $base ?>/shop/categories/new">新建分类</a>
  </div>
</div>

<?php if (!$categories): ?>
  <?= Views::render('partial/empty', [
      'title' => '还没有分类',
      'desc' => '先建一个分类试试，或点右上角「新建分类」。',
      'cta' => ['href' => $base . '/shop/categories/new', 'label' => '新建分类'],
  ]) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th>分类</th>
          <th style="width:120px">路径</th>
          <th style="width:80px">排序</th>
          <th style="width:90px">状态</th>
          <th style="width:190px">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($categories as $c): ?>
        <tr>
          <td>
            <span style="display:inline-block;width:<?= ((int) ($c['depth'] ?? 0)) * 16 ?>px"></span>
            <a class="btn btn-sm" href="<?= $base ?>/shop/categories/<?= rawurlencode((string) $c['id']) ?>"><?= Str::h((string) $c['name']) ?></a>
            <?php if ((string) ($c['description'] ?? '') !== ''): ?><div class="muted" style="font-size:12px"><?= Str::h((string) $c['description']) ?></div><?php endif; ?>
          </td>
          <td class="mono muted" style="font-size:11.5px">/shop/category/<?= Str::h((string) $c['slug']) ?></td>
          <td class="mono muted"><?= (int) ($c['sort_order'] ?? 0) ?></td>
          <td><?= (int) ($c['enabled'] ?? 1) ? Views::orderBadge('active') : Views::orderBadge('cancelled') ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <form method="post" action="<?= $base ?>/shop/categories/<?= rawurlencode((string) $c['id']) ?>/toggle" style="display:contents">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= (int) ($c['enabled'] ?? 1) ? '停用' : '启用' ?></button>
              </form>
              <form method="post" action="<?= $base ?>/shop/categories/<?= rawurlencode((string) $c['id']) ?>/delete" style="display:contents"
                    onsubmit="return confirm('确定删除该分类？其子分类上移到父级，商品归为未分类。')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm btn-danger" type="submit">删除</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
