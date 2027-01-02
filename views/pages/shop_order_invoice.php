<?php
/** @var array $site */ /** @var array $order */ /** @var string $currency */
$statusLabel = ['pending' => '待付款', 'paid' => '已付款', 'shipped' => '已发货', 'cancelled' => '已取消', 'refunded' => '已退款'];
$cur = (string) $currency;
$siteName = (string) ($site['name'] ?? '');
?>
<div class="no-print" style="text-align:right;margin-bottom:12px">
  <button onclick="window.print()" style="padding:6px 14px;border:1px solid #ccc;background:#fff;cursor:pointer;border-radius:6px">打印</button>
</div>
<h1 style="font-size:22px;margin:0 0 4px"><?= Str::h($siteName) ?> · 订单发票</h1>
<div style="color:#6b7280;font-size:13px;margin-bottom:12px">
  订单号 <span class="mono"><?= Str::h((string) $order['order_no']) ?></span>
  · 状态 <?= Str::h($statusLabel[(string) $order['status']] ?? (string) $order['status']) ?>
  · 创建 <?= Str::h((string) $order['created_at']) ?>
</div>
<table>
  <thead><tr><th>商品</th><th class="num">单价</th><th class="num">数量</th><th class="num">小计</th></tr></thead>
  <tbody>
  <?php foreach ((array) ($order['items'] ?? []) as $it): ?>
    <tr>
      <td><?= Str::h((string) $it['product_name']) ?><?= (string) ($it['variant_label'] ?? '') !== '' ? '（' . Str::h((string) $it['variant_label']) . '）' : '' ?></td>
      <td class="num"><?= number_format(((int) $it['unit_price_cents']) / 100, 2) ?></td>
      <td class="num"><?= (int) $it['qty'] ?></td>
      <td class="num"><?= number_format(((int) $it['line_total_cents']) / 100, 2) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<table>
  <tr><td>商品小计</td><td class="num"><?= number_format(((int) $order['items_total_cents']) / 100, 2) ?></td></tr>
  <tr><td>折扣</td><td class="num">-<?= number_format(((int) $order['discount_cents']) / 100, 2) ?></td></tr>
  <tr><td>运费</td><td class="num"><?= number_format(((int) $order['shipping_cents']) / 100, 2) ?></td></tr>
  <tr><td>税费</td><td class="num"><?= number_format(((int) ($order['tax_cents'] ?? 0)) / 100, 2) ?></td></tr>
  <tr><td>已退款</td><td class="num"><?= number_format(((int) ($order['refunded_cents'] ?? 0)) / 100, 2) ?></td></tr>
  <tr class="tot"><td>合计（<?= Str::h($cur) ?>）</td><td class="num"><?= number_format(((int) $order['total_cents']) / 100, 2) ?></td></tr>
</table>
<div style="font-size:13px;color:#374151">
  收货人：<?= Str::h((string) $order['buyer_name']) ?> · <?= Str::h((string) $order['buyer_phone']) ?><br>
  地址：<?= Str::h((string) ($order['ship_country'] ?? '')) ?> <?= Str::h((string) ($order['ship_province'] ?? '')) ?> <?= Str::h((string) $order['ship_city']) ?> <?= Str::h((string) $order['ship_address']) ?> <?= Str::h((string) $order['ship_postcode']) ?><br>
  <?php if ((string) ($order['tracking_no'] ?? '') !== ''): ?>物流单号：<span class="mono"><?= Str::h((string) $order['tracking_no']) ?></span><?php endif; ?>
</div>
