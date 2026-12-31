<?php
/** @var array $site */ /** @var array $products */ /** @var string $currency */ /** @var array $categories */ /** @var string $categoryId */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$categories = is_array($categories ?? null) ? $categories : [];
$categoryId = (string) ($categoryId ?? '');
$filters = is_array($filters ?? null) ? $filters : ['tag' => '', 'vendor' => '', 'type' => '', 'q' => ''];
foreach (['tag', 'vendor', 'type', 'q'] as $fk) {
    if (!array_key_exists($fk, $filters)) {
        $filters[$fk] = '';
    }
}
$catMap = [];
foreach ($categories as $c) {
    $catMap[(string) $c['id']] = $c;
}
?>
<div class="page-head">
  <div>
    <h1>商品</h1>
    <div class="sub">商品目录（WooCommerce 式独立商品模型）；购物车 / 订单 / 优惠券在后续交付拆分中接入。</div>
    <?php if ((int) ($lowStockCount ?? 0) > 0): ?><div class="sub" style="color:#b45309">低库存预警：<?= (int) $lowStockCount ?> 个商品</div><?php endif; ?>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/shop/categories">分类</a>
    <a class="btn btn-sm" href="<?= $base ?>/shop/products/template.csv">CSV 模板</a>
    <a class="btn btn-sm" href="<?= $base ?>/shop/products/export.csv">导出 CSV</a>
    <form method="post" action="<?= $base ?>/shop/products/import" enctype="multipart/form-data" class="inline">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <input type="file" name="csv" accept=".csv,text/csv" style="display:none" id="csv-import-file">
      <label class="btn btn-sm" for="csv-import-file">导入 CSV</label>
    </form>
    <a class="btn btn-primary" href="<?= $base ?>/shop/products/new">新建商品</a>
  </div>
</div>

<?php if ($categories || $filters['vendor'] !== '' || $filters['type'] !== '' || $filters['tag'] !== '' || $filters['q'] !== ''): ?>
  <form method="get" class="card" style="margin-bottom:var(--s3)">
    <div class="card-pad row" style="gap:var(--s2);align-items:center;flex-wrap:wrap">
      <?php if ($categories): ?>
        <label for="cat-filter" class="muted" style="font-size:13px">按分类筛选</label>
        <select id="cat-filter" name="category" onchange="this.form.submit()" style="min-width:200px">
          <option value="">全部分类</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= Str::h((string) $c['id']) ?>" <?= (string) $c['id'] === $categoryId ? 'selected' : '' ?>>
              <?= Str::h(str_repeat('　', (int) ($c['depth'] ?? 0)) . (string) $c['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      <?php endif; ?>
      <input type="text" name="vendor" value="<?= Str::h((string) ($filters['vendor'] ?? '')) ?>" placeholder="品牌" style="width:120px">
      <input type="text" name="type" value="<?= Str::h((string) ($filters['type'] ?? '')) ?>" placeholder="类型" style="width:120px">
      <input type="text" name="tag" value="<?= Str::h((string) ($filters['tag'] ?? '')) ?>" placeholder="标签" style="width:120px">
      <input type="text" name="q" value="<?= Str::h((string) ($filters['q'] ?? '')) ?>" placeholder="名称/SKU" style="width:160px">
      <button class="btn btn-sm" type="submit">筛选</button>
      <?php if ($categoryId !== '' || $filters['vendor'] !== '' || $filters['type'] !== '' || $filters['tag'] !== '' || $filters['q'] !== ''): ?>
        <a class="btn btn-sm" href="<?= $base ?>/shop/products">清除</a>
      <?php endif; ?>
    </div>
  </form>
<?php endif; ?>

<?php if (!$products): ?>
  <?= Views::render('partial/empty', [
      'title' => $categoryId !== '' ? '该分类下还没有商品' : '还没有商品',
      'desc' => '先建一个商品试试，或点右上角「新建商品」。',
      'cta' => ['href' => $base . '/shop/products/new', 'label' => '新建商品'],
  ]) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th>商品</th>
          <th style="width:110px">价格</th>
          <th style="width:120px">分类</th>
          <th style="width:90px">SKU</th>
          <th style="width:80px">库存</th>
          <th style="width:90px">状态</th>
          <th style="width:150px">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($products as $p): ?>
        <?php $attrs = json_decode((string) ($p['attrs_json'] ?? '{}'), true); ?>
        <?php $pc = $catMap[(string) ($p['category_id'] ?? '')] ?? null; ?>
        <?php $pTags = Shop::tags($p); ?>
        <tr>
          <td>
            <div class="row" style="gap:var(--s2)">
              <a class="btn btn-sm" href="<?= $base ?>/shop/products/<?= rawurlencode((string) $p['id']) ?>"><?= Str::h((string) $p['name']) ?></a>
              <?php if ($attrs): ?><span class="muted" style="font-size:12px"><?= Str::h(implode(' · ', array_map(static fn($k, $v) => $k . '=' . $v, array_keys($attrs), $attrs))) ?></span><?php endif; ?>
            </div>
            <?php if ((string) ($p['vendor'] ?? '') !== '' || (string) ($p['product_type'] ?? '') !== '' || $pTags): ?>
              <div class="muted" style="font-size:12px">
                <?= Str::h((string) ($p['vendor'] ?? '')) ?><?= (string) ($p['product_type'] ?? '') !== '' ? ((string) ($p['vendor'] ?? '') !== '' ? ' · ' : '') . Str::h((string) $p['product_type']) : '' ?>
                <?= $pTags ? ' · #' . Str::h(implode(' #', $pTags)) : '' ?>
              </div>
            <?php endif; ?>
            <div class="mono muted" style="font-size:11.5px">/shop/<?= Str::h((string) $p['slug']) ?></div>
          </td>
          <td class="mono"><?= Str::h(Shop::priceLabel($p, $currency)) ?></td>
          <td class="muted" style="font-size:13px"><?= $pc !== null ? Str::h((string) $pc['name']) : '—' ?></td>
          <td class="mono muted"><?= Str::h((string) ($p['sku'] !== '' ? $p['sku'] : '—')) ?></td>
          <td>
            <?php $st = (int) $p['stock']; $low = (int) ($p['low_stock_threshold'] ?? 0); ?>
            <?= $st < 0 ? '<span class="muted">不限</span>' : $st ?>
            <?php if ($low > 0 && $st >= 0 && $st <= $low): ?><span class="badge badge-warn" style="margin-left:6px">低库存</span><?php endif; ?>
            <?php if (!empty($p['allow_backorder'])): ?><span class="badge badge-muted" style="margin-left:6px">缺货可订</span><?php endif; ?>
          </td>
          <td><?= (int) $p['enabled'] ? Views::orderBadge('active') : Views::orderBadge('cancelled') ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <form method="post" action="<?= $base ?>/shop/products/<?= rawurlencode((string) $p['id']) ?>/toggle" style="display:contents">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= (int) $p['enabled'] ? '下架' : '上架' ?></button>
              </form>
              <form method="post" action="<?= $base ?>/shop/products/<?= rawurlencode((string) $p['id']) ?>/delete" style="display:contents"
                    onsubmit="return confirm('确定删除该商品？删除后前台不可见，历史订单保留商品快照。')">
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
