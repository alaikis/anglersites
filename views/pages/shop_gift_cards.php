<?php
/** @var array $site */ /** @var array $cards */ /** @var string $status */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$cur = (string) ($site['currency'] ?? 'CNY');
$statusLabel = ['active' => '可用', 'depleted' => '已用完'];
$statusFilter = [
    ['' => '全部'],
    ['active' => '可用'],
    ['depleted' => '已用完'],
];
?>
<div class="page-head">
  <div>
    <h1>礼品卡</h1>
    <div class="sub">储值礼品卡：后台生成码，买家结算时输入抵扣余额（与优惠券叠加，封顶商品小计）。</div>
  </div>
  <div class="row">
    <a class="btn btn-primary" href="<?= $base ?>/shop/gift-cards/new">生成礼品卡</a>
  </div>
</div>

<div class="row" style="margin:12px 0">
  <?php foreach ($statusFilter as $sKey => $sLabel): ?>
    <a class="btn btn-sm" style="<?= $status === $sKey ? 'outline:2px solid var(--brand);' : '' ?>" href="<?= $base ?>/shop/gift-cards<?= $sKey !== '' ? '?status=' . rawurlencode($sKey) : '' ?>"><?= Str::h($sLabel) ?></a>
  <?php endforeach; ?>
</div>

<?php if (!$cards): ?>
  <?= Views::render('partial/empty', [
      'title' => '还没有礼品卡',
      'desc' => '点右上角「生成礼品卡」。',
      'cta' => ['href' => $base . '/shop/gift-cards/new', 'label' => '生成礼品卡'],
  ]) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th>卡码</th>
          <th style="width:120px">余额</th>
          <th style="width:120px">面值</th>
          <th style="width:90px">状态</th>
          <th style="width:180px">持卡人</th>
          <th style="width:150px">过期</th>
          <th style="width:150px">创建</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($cards as $card): ?>
        <tr>
          <td class="mono"><?= Str::h((string) $card['code']) ?></td>
          <td><?= number_format((int) $card['balance_cents'] / 100, 2) ?> <?= Str::h($cur) ?></td>
          <td class="muted"><?= number_format((int) $card['initial_cents'] / 100, 2) ?> <?= Str::h($cur) ?></td>
          <td><?= Views::orderBadge((string) $card['status']) ?></td>
          <td class="muted"><?= Str::h((string) ($card['owner_email'] ?? '')) ?></td>
          <td class="muted"><?= Str::h((string) ($card['expires_at'] ?? '')) ?></td>
          <td class="muted"><?= Str::h((string) ($card['created_at'] ?? '')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
