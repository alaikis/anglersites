<?php
/** @var array $site */ /** @var array $subs */ /** @var string $status */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$cur = (string) ($site['currency'] ?? 'CNY');
$money = static fn(int $c): string => number_format($c / 100, 2) . ' ' . $cur;
$intervalLabel = ['day' => '每日', 'week' => '每周', 'month' => '每月', 'year' => '每年'];
$statusLabel = ['active' => '活跃', 'paused' => '已暂停', 'cancelled' => '已取消', 'ended' => '已结束'];
$curProducts = [];
foreach (Shop::list((string) $site['id'], false, false) as $p) {
    $curProducts[(string) $p['id']] = (string) $p['name'];
}
$filters = ['' => '全部', 'active' => '活跃', 'paused' => '已暂停', 'cancelled' => '已取消', 'ended' => '已结束'];
?>
<div class="page-head">
  <div>
    <h1>订阅</h1>
    <div class="sub">周期扣费订阅：绑定商品 + 周期（日/周/月/年），到期自动造期订单。</div>
  </div>
</div>

<div class="row" style="margin:12px 0">
  <?php foreach ($filters as $k => $l): ?>
    <a class="btn btn-sm" style="<?= $status === $k ? 'outline:2px solid var(--brand);' : '' ?>" href="<?= $base ?>/shop/subscriptions<?= $k !== '' ? '?status=' . rawurlencode($k) : '' ?>"><?= Str::h($l) ?></a>
  <?php endforeach; ?>
</div>

<?php if (!$subs): ?>
  <?= Views::render('partial/empty', ['title' => '还没有订阅', 'desc' => '订阅经 MCP / API 创建；此处管理生命周期与续费。']) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th>客户</th>
          <th>商品</th>
          <th style="width:110px">每期</th>
          <th style="width:90px">周期</th>
          <th style="width:90px">状态</th>
          <th style="width:150px">下次扣费</th>
          <th style="width:220px">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($subs as $s): ?>
        <tr>
          <td class="mono"><?= Str::h((string) ($s['customer_email'] !== '' ? $s['customer_email'] : $s['id'])) ?></td>
          <td class="muted"><?= Str::h($curProducts[(string) $s['product_id']] ?? (string) $s['product_id']) ?></td>
          <td><?= $money((int) $s['amount_cents']) ?></td>
          <td class="muted"><?= Str::h($intervalLabel[(string) $s['interval']] ?? (string) $s['interval']) ?></td>
          <td><span class="badge <?= (string) $s['status'] === 'active' ? 'badge-success' : 'badge-muted' ?>"><span class="dot"></span><?= Str::h($statusLabel[(string) $s['status']] ?? (string) $s['status']) ?></span></td>
          <td class="muted"><?= Str::h((string) ($s['next_charge_at'] ?? '')) ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <?php if ((string) $s['status'] === 'active'): ?>
                <form method="post" action="<?= $base ?>/shop/subscriptions/<?= rawurlencode((string) $s['id']) ?>/renew" style="display:contents">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm" type="submit">立即续费</button>
                </form>
                <form method="post" action="<?= $base ?>/shop/subscriptions/<?= rawurlencode((string) $s['id']) ?>/status" style="display:contents">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="status" value="paused">
                  <button class="btn btn-sm" type="submit">暂停</button>
                </form>
              <?php elseif ((string) $s['status'] === 'paused'): ?>
                <form method="post" action="<?= $base ?>/shop/subscriptions/<?= rawurlencode((string) $s['id']) ?>/status" style="display:contents">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="status" value="active">
                  <button class="btn btn-sm" type="submit">恢复</button>
                </form>
              <?php endif; ?>
              <form method="post" action="<?= $base ?>/shop/subscriptions/<?= rawurlencode((string) $s['id']) ?>/status" style="display:contents">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="status" value="cancelled">
                <button class="btn btn-sm" type="submit" onclick="return confirm('取消该订阅？')">取消</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
