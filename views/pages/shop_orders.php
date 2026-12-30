<?php
/** @var array $site */ /** @var array $orders */ /** @var string $status */ /** @var string $currency */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$label = ['pending' => '待收款', 'paid' => '已收款', 'shipped' => '已发货', 'cancelled' => '已取消', 'refunded' => '已退款'];
?>
<div class="page-head">
  <div>
    <h1>订单</h1>
    <div class="sub">收款方式为手动核销；在线支付网关为预留接口，后续接入。</div>
  </div>
  <div class="row">
    <a class="btn" href="<?= $base ?>/shop/orders">全部</a>
    <?php foreach ($label as $s => $t): if ($s === 'pending') { continue; } ?>
      <a class="btn <?= $status === $s ? 'btn-primary' : '' ?>" href="<?= $base ?>/shop/orders?status=<?= $s ?>"><?= Str::h($t) ?></a>
    <?php endforeach; ?>
  </div>
</div>

<?php if (!$orders): ?>
  <?= Views::render('partial/empty', [
      'title' => '还没有订单',
      'desc' => '前台结算下单后，订单会出现在这里（当前筛选：' . (string) ($status !== '' ? $label[$status] : '全部') . '）。',
  ]) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th style="width:110px">订单号</th>
          <th>买家</th>
          <th style="width:110px">金额</th>
          <th style="width:90px">状态</th>
          <th style="width:150px">创建时间</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($orders as $o): ?>
        <tr>
          <td><a class="btn btn-sm" href="<?= $base ?>/shop/orders/<?= rawurlencode((string) $o['id']) ?>"><?= Str::h((string) $o['order_no']) ?></a></td>
          <td>
            <?= Str::h((string) $o['buyer_name']) ?>
            <?php if ($o['buyer_email']): ?><div class="mono muted" style="font-size:11.5px"><?= Str::h((string) $o['buyer_email']) ?></div><?php endif; ?>
          </td>
          <td class="mono"><?= Str::h($currency) ?> <?= number_format(((int) $o['total_cents']) / 100, 2) ?></td>
          <td><?= Views::orderBadge((string) $o['status']) ?></td>
          <td class="muted"><?= Views::time((string) $o['created_at']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
