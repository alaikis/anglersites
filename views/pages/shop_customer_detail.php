<?php
/** @var array $site */ /** @var array $customer */ /** @var array $addresses */ /** @var array $wishlist */ /** @var array $order_stats */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$cid = (string) $customer['id'];
$os = $order_stats[0] ?? ['n' => 0, 'total' => 0];
?>
<div class="page-head">
  <div>
    <h1><?= Str::h((string) ($customer['name'] !== '' ? $customer['name'] : $customer['email'])) ?></h1>
    <div class="sub mono" style="font-size:13px"><?= Str::h((string) $customer['email']) ?> · 注册 <?= Str::h((string) $customer['created_at']) ?></div>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/shop/customers">← 客户列表</a>
  </div>
</div>

<div class="grid-3" style="margin-bottom:var(--s3)">
  <div class="stat"><div class="k">手机</div><div class="v" style="font-size:16px"><?= Str::h((string) ($customer['phone'] !== '' ? $customer['phone'] : '—')) ?></div></div>
  <div class="stat"><div class="k">订单数</div><div class="v" style="font-size:16px"><?= (int) $os['n'] ?></div><div class="d">累计金额 <?= number_format((int) $os['total'] / 100, 2) ?></div></div>
  <div class="stat"><div class="k">心愿单 / 地址</div><div class="v" style="font-size:16px"><?= count($wishlist) ?> / <?= count($addresses) ?></div></div>
</div>

<div class="grid-2">
  <div class="card">
    <div class="card-head"><strong>地址簿（<?= count($addresses) ?>）</strong></div>
    <?php if (!$addresses): ?><div class="card-pad muted">无地址。</div><?php else: ?>
      <table>
        <thead><tr><th>收件人</th><th>电话</th><th>地址</th><th style="width:60px">默认</th></tr></thead>
        <tbody>
          <?php foreach ($addresses as $a): ?>
            <tr>
              <td><?= Str::h((string) $a['recipient']) ?></td>
              <td><?= Str::h((string) ($a['phone'] !== '' ? $a['phone'] : '—')) ?></td>
              <td style="font-size:12px"><?= Str::h((string) $a['address']) ?> <?= Str::h((string) $a['city']) ?> <?= Str::h((string) $a['postcode']) ?></td>
              <td><?= (int) $a['is_default'] === 1 ? '<span class="badge badge-success">默认</span>' : '' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head"><strong>心愿单（<?= count($wishlist) ?>）</strong></div>
    <?php if (!$wishlist): ?><div class="card-pad muted">心愿单为空。</div><?php else: ?>
      <table>
        <thead><tr><th>商品</th><th>当前价</th><th style="width:90px">状态</th></tr></thead>
        <tbody>
          <?php foreach ($wishlist as $w): $cur = (string) ($w['currency'] ?? 'CNY'); ?>
            <tr>
              <td><?= Str::h((string) $w['product_name']) ?><?php if (!empty($w['on_sale'])) { echo ' <span class="badge badge-success">已降价</span>'; } ?><?php if (empty($w['in_stock'])) { echo ' <span class="badge badge-muted">缺货</span>'; } ?></td>
              <td style="text-align:right;font-weight:600"><?= number_format((int) $w['price_cents'] / 100, 2) ?> <?= Str::h($cur) ?></td>
              <td style="font-size:12px;color:var(--c-muted)"><?= Str::h((string) $w['wlist_status']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</div>
