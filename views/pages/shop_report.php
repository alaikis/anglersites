<?php
/** @var array $site */ /** @var array $report */ /** @var string $range */ /** @var string $groupBy */ /** @var string $currency */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$rep = $report;
$kpi = $rep['kpi'];
$cur = (string) $currency;
$money = static function (int $c) use ($cur): string {
    return number_format($c / 100, 2) . ' ' . $cur;
};
$statusLabel = ['pending' => '待收款', 'paid' => '已收款', 'shipped' => '已发货', 'cancelled' => '已取消', 'refunded' => '已退款'];
$rangeLabel = ['7d' => '近 7 天', '30d' => '近 30 天', '90d' => '近 90 天', 'all' => '全部'];
$groupByLabel = ['day' => '按日', 'week' => '按周', 'month' => '按月'];
$trend = $rep['trend'];
$maxRev = 0;
foreach ($trend as $t) {
    $maxRev = max($maxRev, (int) $t['revenue_cents']);
}
?>
<div class="page-head">
  <div>
    <h1>销售报表</h1>
    <div class="sub">销售额、订单数、客单价、趋势与商品排行；可导出 CSV。</div>
  </div>
  <div class="row">
    <?php foreach (['7d', '30d', '90d', 'all'] as $r): ?>
      <a class="btn <?= $range === $r ? 'btn-primary' : '' ?>" href="<?= $base ?>/shop/report?range=<?= $r ?>&groupBy=<?= rawurlencode($groupBy) ?>"><?= $rangeLabel[$r] ?></a>
    <?php endforeach; ?>
    <a class="btn" href="<?= $base ?>/shop/report/export.csv?range=<?= rawurlencode($range) ?>">导出 CSV</a>
  </div>
</div>

<div class="stat-grid" style="margin-bottom:var(--s3)">
  <div class="stat">
    <div class="k">销售额（已收款/已发货/已退款）</div>
    <div class="v"><?= Str::h($money($kpi['revenue_cents'])) ?></div>
    <div class="d">折扣 <?= Str::h($money($kpi['discount_cents'])) ?></div>
  </div>
  <div class="stat">
    <div class="k">订单数</div>
    <div class="v"><?= (int) $kpi['orders'] ?></div>
    <div class="d">客单价 <?= Str::h($money($kpi['avg_cents'])) ?></div>
  </div>
  <div class="stat">
    <div class="k">退款额</div>
    <div class="v"><?= Str::h($money($kpi['refunded_cents'])) ?></div>
    <div class="d">含部分/全额退款</div>
  </div>
</div>

<div class="grid-2" style="margin-bottom:var(--s3)">
  <div class="card">
    <div class="card-head">
      <strong>销售趋势（<?= $groupByLabel[$groupBy] ?>）</strong>
      <span class="muted" style="font-size:12px">
        <a href="<?= $base ?>/shop/report?range=<?= rawurlencode($range) ?>&groupBy=day" style="margin-right:8px">日</a>
        <a href="<?= $base ?>/shop/report?range=<?= rawurlencode($range) ?>&groupBy=week" style="margin-right:8px">周</a>
        <a href="<?= $base ?>/shop/report?range=<?= rawurlencode($range) ?>&groupBy=month">月</a>
      </span>
    </div>
    <div class="card-pad">
      <?php if (!$trend): ?>
        <div class="muted">该区间暂无已收款订单。</div>
      <?php else: ?>
        <div style="display:flex;align-items:flex-end;gap:4px;height:140px;padding-top:var(--s2)">
          <?php foreach ($trend as $t): $h = $maxRev > 0 ? max(4, (int) round(((int) $t['revenue_cents'] / $maxRev) * 120)) : 4; ?>
            <div title="<?= Str::h($t['label']) ?>：<?= Str::h($money($t['revenue_cents'])) ?>，<?= (int) $t['orders'] ?> 单"
                 style="flex:1;min-width:8px;background:var(--c-primary);opacity:.85;border-radius:2px 2px 0 0;height:<?= $h ?>px"></div>
          <?php endforeach; ?>
        </div>
        <div style="display:flex;gap:4px;margin-top:var(--s2)">
          <?php foreach ($trend as $t): ?>
            <div style="flex:1;min-width:8px;text-align:center;font-size:11px;color:var(--c-muted)"><?= Str::h(mb_substr($t['label'], 0, 6)) ?></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><strong>维度拆分</strong></div>
    <div class="card-pad" style="display:grid;grid-template-columns:1fr 1fr;gap:var(--s4)">
      <div>
        <div class="muted" style="font-size:12px;margin-bottom:var(--s2)">按订单状态</div>
        <?php if (!$rep['status_breakdown']): ?><div class="muted">无数据</div><?php endif; ?>
        <?php foreach ($rep['status_breakdown'] as $s => $n): ?>
          <div class="row" style="justify-content:space-between;padding:3px 0;border-bottom:1px solid var(--c-border)">
            <span><?= Str::h($statusLabel[$s] ?? $s) ?></span><span><?= (int) $n ?></span>
          </div>
        <?php endforeach; ?>
      </div>
      <div>
        <div class="muted" style="font-size:12px;margin-bottom:var(--s2)">按支付网关</div>
        <?php if (!$rep['gateway_breakdown']): ?><div class="muted">无数据</div><?php endif; ?>
        <?php foreach ($rep['gateway_breakdown'] as $g => $n): ?>
          <div class="row" style="justify-content:space-between;padding:3px 0;border-bottom:1px solid var(--c-border)">
            <span><?= Str::h($g) ?></span><span><?= (int) $n ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-head"><strong>商品排行（销售额 Top <?= count($rep['top_products']) ?>）</strong></div>
  <?php if (!$rep['top_products']): ?>
    <div class="card-pad muted">该区间暂无商品销售。</div>
  <?php else: ?>
    <table>
      <thead><tr><th>#</th><th>商品</th><th style="text-align:right;width:90px">销量</th><th style="text-align:right;width:140px">销售额</th></tr></thead>
      <tbody>
        <?php $i = 0; foreach ($rep['top_products'] as $p): $i++; ?>
          <tr>
            <td class="muted"><?= $i ?></td>
            <td><?= Str::h($p['name'] !== '' ? $p['name'] : ('#' . mb_substr($p['product_id'], 0, 8))) ?></td>
            <td style="text-align:right"><?= (int) $p['qty'] ?></td>
            <td style="text-align:right"><?= Str::h($money($p['revenue_cents'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
