<?php
/** @var array $site */ /** @var array $orders */ /** @var string $status */ /** @var string $currency */
/** @var int $total */ /** @var int $page */ /** @var int $pages */ /** @var string $q */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$label = ['pending' => '待收款', 'paid' => '已收款', 'shipped' => '已发货', 'cancelled' => '已取消', 'refunded' => '已退款'];
$q = (string) ($q ?? '');
$total = (int) ($total ?? count($orders));
$page = (int) ($page ?? 1);
$pages = (int) ($pages ?? 1);
$qs = static function (array $over = []) use ($status, $q, $page): string {
    $p = array_merge(['status' => $status, 'q' => $q, 'page' => $page], $over);
    $parts = [];
    foreach ($p as $k => $v) {
        if ((string) $v !== '' && !($k === 'page' && (int) $v === 1)) {
            $parts[] = rawurlencode($k) . '=' . rawurlencode((string) $v);
        }
    }
    return $parts !== [] ? '?' . implode('&', $parts) : '';
};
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
    <a class="btn btn-sm" href="<?= $base ?>/shop/orders/export.csv<?= $status !== '' ? '?status=' . rawurlencode($status) : '' ?>">导出 CSV</a>
  </div>
</div>

<form method="get" class="card" style="margin-bottom:var(--s3)">
  <div class="card-pad row" style="gap:var(--s2);align-items:center;flex-wrap:wrap">
    <input type="text" name="q" value="<?= Str::h($q) ?>" placeholder="订单号 / 买家 / 邮箱" style="min-width:220px">
    <input type="hidden" name="status" value="<?= Str::h($status) ?>">
    <button class="btn btn-sm" type="submit">搜索</button>
    <?php if ($q !== ''): ?><a class="btn btn-sm" href="<?= $base ?>/shop/orders<?= $status !== '' ? '?status=' . rawurlencode($status) : '' ?>">清除</a><?php endif; ?>
    <span class="muted" style="font-size:12px">共 <?= $total ?> 单</span>
  </div>
</form>

<?php if (!$orders): ?>
  <?= Views::render('partial/empty', [
      'title' => $q !== '' ? '没有匹配的订单' : '还没有订单',
      'desc' => '前台结算下单后，订单会出现在这里（当前筛选：' . (string) ($status !== '' ? $label[$status] : '全部') . ($q !== '' ? '，关键词 ' . $q : '') . '）。',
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
  <?php if ($pages > 1): ?>
    <div class="row" style="gap:var(--s2);margin-top:var(--s3);flex-wrap:wrap">
      <?php for ($i = 1; $i <= $pages; $i++): ?>
        <a class="btn btn-sm <?= $i === $page ? 'btn-primary' : '' ?>" href="<?= $base ?>/shop/orders<?= Str::h($qs(['page' => $i])) ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
