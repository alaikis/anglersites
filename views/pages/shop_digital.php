<?php
/** @var array $site */ /** @var array $products */
$base = '/admin/s/' . Str::h((string) $site['slug']);
?>
<div class="page-head">
  <div>
    <h1>数字商品</h1>
    <div class="sub">数字商品标记 + 可下载文件 + 下载次数限制。下单后自动发放限时下载链接（/shop/dl/单号/行）。</div>
  </div>
</div>

<?php if (!$products): ?>
  <?= Views::render('partial/empty', [
      'title' => '还没有数字商品',
      'desc' => '在「商品」编辑页勾选「数字商品」并绑定媒体库文件即可。',
      'cta' => ['href' => $base . '/shop/products', 'label' => '去商品页'],
  ]) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th>商品</th>
          <th style="width:120px">价格</th>
          <th style="width:120px">下载文件</th>
          <th style="width:90px">次数上限</th>
          <th style="width:120px">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($products as $p): ?>
        <tr>
          <td><?= Str::h((string) $p['name']) ?> <span class="muted mono"><?= Str::h((string) ($p['sku'] ?? '')) ?></span></td>
          <td><?= number_format((int) $p['price_cents'] / 100, 2) ?></td>
          <td class="muted mono"><?= Str::h((string) ($p['digital_media_id'] !== '' ? $p['digital_media_id'] : '未绑定')) ?></td>
          <td class="muted"><?= (int) $p['download_limit'] ?></td>
          <td><a class="btn btn-sm" href="<?= $base ?>/shop/products/<?= rawurlencode((string) $p['id']) ?>">编辑</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
