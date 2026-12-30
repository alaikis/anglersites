<?php
/** @var array $site */ /** @var array $products */ /** @var string $currency */
$base = '/admin/s/' . Str::h((string) $site['slug']);
?>
<div class="page-head">
  <div>
    <h1>商品</h1>
    <div class="sub">商品目录（WooCommerce 式独立商品模型）；购物车 / 订单 / 优惠券在后续交付拆分中接入。</div>
  </div>
  <div class="row">
    <a class="btn btn-primary" href="<?= $base ?>/shop/products/new">新建商品</a>
  </div>
</div>

<?php if (!$products): ?>
  <?= Views::render('partial/empty', [
      'title' => '还没有商品',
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
          <th style="width:90px">SKU</th>
          <th style="width:80px">库存</th>
          <th style="width:90px">状态</th>
          <th style="width:150px">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($products as $p): ?>
        <?php $attrs = json_decode((string) ($p['attrs_json'] ?? '{}'), true); ?>
        <tr>
          <td>
            <div class="row" style="gap:var(--s2)">
              <a class="btn btn-sm" href="<?= $base ?>/shop/products/<?= rawurlencode((string) $p['id']) ?>"><?= Str::h((string) $p['name']) ?></a>
              <?php if ($attrs): ?><span class="muted" style="font-size:12px"><?= Str::h(implode(' · ', array_map(static fn($k, $v) => $k . '=' . $v, array_keys($attrs), $attrs))) ?></span><?php endif; ?>
            </div>
            <div class="mono muted" style="font-size:11.5px">/shop/<?= Str::h((string) $p['slug']) ?></div>
          </td>
          <td class="mono"><?= Str::h(Shop::priceLabel($p, $currency)) ?></td>
          <td class="mono muted"><?= Str::h((string) ($p['sku'] !== '' ? $p['sku'] : '—')) ?></td>
          <td><?= (int) $p['stock'] < 0 ? '<span class="muted">不限</span>' : (int) $p['stock'] ?></td>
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
