<?php
/** @var array $site */ /** @var array $carts */ /** @var string $q */ /** @var int $min_age_minutes */ /** @var bool $abandoned_remind_enabled */ /** @var string $currency */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$csrf = Str::h((string) \Auth::csrf());
$statusLabel = ['new' => '未处理', 'reminded' => '已提醒', 'converted' => '已成交', 'ignored' => '已忽略'];
?>
<div class="page-head">
  <div>
    <h1>弃单挽回</h1>
    <div class="sub">有商品但未下单的购物车（30 天内）；可对留过邮箱的弃车发挽回邮件。</div>
  </div>
</div>

<form method="get" class="card" style="margin-bottom:var(--s3)">
  <div class="card-pad row" style="gap:var(--s2);align-items:center;flex-wrap:wrap">
    <input type="text" name="q" value="<?= Str::h($q) ?>" placeholder="买家邮箱 / 车 id" style="min-width:220px">
    <label style="font-size:13px;color:var(--c-muted)">至少滞留
      <input type="number" name="min_age_minutes" value="<?= (int) $min_age_minutes ?>" min="0" style="width:90px"> 分钟
    </label>
    <button class="btn btn-sm" type="submit">筛选</button>
    <span class="muted" style="font-size:12px">共 <?= count($carts) ?> 个弃车</span>
  </div>
</form>

<?php if ($abandoned_remind_enabled === false): ?>
  <div class="alert alert-warn">弃单提醒开关未开启（商城设置 → 弃单提醒）。请开启后再发邮件。</div>
<?php endif; ?>

<?php if (!$carts): ?>
  <?= Views::render('partial/empty', ['title' => $q !== '' ? '没有匹配的弃车' : '暂无弃单', 'desc' => '购物车有商品但未下单即出现在这里；成交或被清空后移除。']) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th style="width:20%">车 / 邮箱</th>
          <th>商品</th>
          <th style="text-align:right;width:120px">合计</th>
          <th style="width:90px">状态</th>
          <th style="width:150px">操作</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($carts as $cart): $st = $cart['reminder_status'] ?? 'new'; ?>
          <tr>
            <td>
              <div class="mono" style="font-size:12px">#<?= Str::h(substr((string) $cart['id'], 0, 8)) ?></div>
              <div style="font-size:12.5px"><?= $cart['buyer_email'] !== '' ? Str::h($cart['buyer_email']) : '<span class="muted">无邮箱</span>' ?></div>
            </td>
            <td style="font-size:13px">
              <?= count($cart['lines']) ?> 件 ·
              <?php foreach (array_slice($cart['lines'], 0, 3) as $ln): ?>
                <?= Str::h((string) ($ln['name'] ?? '')) ?>×<?= (int) $ln['qty'] ?><?php if (count($cart['lines']) > 3 && $ln === end($cart['lines'])) { break; } ?><?php if (count($cart['lines']) > 1 && $ln !== end($cart['lines'])) { echo ' · '; } ?>
              <?php endforeach; ?>
              <?php if (count($cart['lines']) > 3) { echo '…'; } ?>
            </td>
            <td style="text-align:right;font-weight:600"><?= number_format((int) $cart['total_cents'] / 100, 2) ?> <?= Str::h((string) $currency) ?></td>
            <td><span class="badge badge-muted"><?= Str::h($statusLabel[$st] ?? $st) ?></span></td>
            <td>
              <?php if ($st === 'converted' || $st === 'ignored'): ?>
                <span class="muted" style="font-size:12px">—</span>
              <?php else: ?>
                <form method="post" action="<?= $base ?>/shop/abandoned/remind" style="display:inline" onsubmit="return this.querySelector('input[name=email]').value.trim()===''">
                  <input type="hidden" name="_csrf" value="<?= $csrf ?>">
                  <input type="hidden" name="cart_id" value="<?= Str::h((string) $cart['id']) ?>">
                  <input type="email" name="email" value="<?= Str::h((string) $cart['buyer_email']) ?>" placeholder="收件邮箱" style="width:150px;font-size:12px">
                  <button class="btn btn-sm" type="submit">提醒</button>
                </form>
                <form method="post" action="<?= $base ?>/shop/abandoned/mark" style="display:inline;margin-left:6px">
                  <input type="hidden" name="_csrf" value="<?= $csrf ?>">
                  <input type="hidden" name="cart_id" value="<?= Str::h((string) $cart['id']) ?>">
                  <button class="btn btn-sm" type="submit">忽略</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
