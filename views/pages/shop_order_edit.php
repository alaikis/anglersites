<?php
/** @var array $site */ /** @var array $order */ /** @var string $currency */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$status = (string) $order['status'];
$allowed = ['pending' => ['paid', 'cancelled'], 'paid' => ['shipped', 'refunded'], 'shipped' => ['refunded']];
$canMove = $allowed[$status] ?? [];
$label = ['pending' => '待收款', 'paid' => '已收款', 'shipped' => '已发货', 'cancelled' => '已取消', 'refunded' => '已退款'];
$refunds = is_array($refunds ?? null) ? $refunds : [];
$notes = is_array($notes ?? null) ? $notes : [];
$refundedCents = (int) ($order['refunded_cents'] ?? 0);
$remainingRefund = max(0, (int) $order['total_cents'] - $refundedCents);
?>
<div class="page-head">
  <div>
    <h1>订单 <?= Str::h((string) $order['order_no']) ?></h1>
    <div class="sub">状态：<?= Str::h($label[$status] ?? $status) ?> · 创建 <?= Views::time((string) $order['created_at']) ?></div>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/shop/orders/<?= rawurlencode((string) $order['id']) ?>/invoice" target="_blank" rel="noopener">打印发票</a>
    <a class="btn btn-sm" href="<?= $base ?>/shop/orders">← 订单列表</a>
  </div>
</div>

<?php if ($canMove): ?>
  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-pad">
      <div class="row" style="gap:var(--s2);flex-wrap:wrap">
        <form method="post" action="<?= $base ?>/shop/orders/<?= rawurlencode((string) $order['id']) ?>/status" style="display:flex;gap:var(--s2);align-items:center;flex-wrap:wrap">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <select name="to" class="field">
            <?php foreach ($canMove as $to): ?>
              <option value="<?= $to ?>"><?= Str::h($label[$to]) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (in_array('shipped', $canMove, true) || in_array('paid', $canMove, true)): ?>
            <input type="text" name="ref" class="field" style="width:220px" placeholder="<?= in_array('shipped', $canMove, true) ? '发货单号（可选）' : '核销备注（可选）' ?>">
          <?php endif; ?>
          <button class="btn btn-primary btn-sm" type="submit">流转状态</button>
        </form>
      </div>
    </div>
  </div>
<?php endif; ?>

<div class="grid-2" style="gap:var(--s4)">
  <div class="card">
    <div class="card-head"><h2>收货信息</h2></div>
    <div class="card-pad">
      <dl class="kv">
        <dt>姓名</dt><dd><?= Str::h((string) $order['buyer_name']) ?: '—' ?></dd>
        <dt>邮箱</dt><dd class="mono"><?= Str::h((string) $order['buyer_email']) ?: '—' ?></dd>
        <dt>电话</dt><dd class="mono"><?= Str::h((string) $order['buyer_phone']) ?: '—' ?></dd>
        <dt>城市</dt><dd><?= Str::h((string) $order['ship_city']) ?: '—' ?></dd>
        <dt>省 / 州</dt><dd><?= Str::h((string) ($order['ship_province'] ?? '')) ?: '—' ?></dd>
        <dt>国家 / 地区</dt><dd><?= Str::h((string) ($order['ship_country'] ?? '')) ?: '—' ?></dd>
        <dt>地址</dt><dd><?= Str::h((string) $order['ship_address']) ?: '—' ?></dd>
        <dt>邮编</dt><dd><?= Str::h((string) $order['ship_postcode']) ?: '—' ?></dd>
        <dt>备注</dt><dd><?= Str::h((string) $order['ship_note']) ?: '—' ?></dd>
        <dt>运费单号</dt><dd class="mono"><?= Str::h((string) $order['tracking_no']) ?: '—' ?></dd>
        <?php $pj = json_decode((string) ($order['payment_json'] ?? ''), true) ?: []; ?>
        <dt>支付方式</dt><dd><?= Str::h((string) ($pj['gateway_name'] ?? ($pj['gateway'] ?? '—'))) ?></dd>
      </dl>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2>金额</h2></div>
    <div class="card-pad">
      <dl class="kv">
        <dt>商品小计</dt><dd class="mono"><?= Str::h($currency) ?> <?= number_format(((int) $order['items_total_cents']) / 100, 2) ?></dd>
        <dt>折扣（<?= Str::h((string) $order['coupon_code']) ?: '无券' ?>）</dt><dd class="mono">-<?= Str::h($currency) ?> <?= number_format(((int) $order['discount_cents']) / 100, 2) ?></dd>
        <dt>运费</dt><dd class="mono"><?= Str::h($currency) ?> <?= number_format(((int) $order['shipping_cents']) / 100, 2) ?></dd>
        <dt>税费</dt><dd class="mono"><?= Str::h($currency) ?> <?= number_format(((int) ($order['tax_cents'] ?? 0)) / 100, 2) ?></dd>
        <dt><strong>合计</strong></dt><dd class="mono"><strong><?= Str::h($currency) ?> <?= number_format(((int) $order['total_cents']) / 100, 2) ?></strong></dd>
        <dt>已退款</dt><dd class="mono"><?= Str::h($currency) ?> <?= number_format($refundedCents / 100, 2) ?></dd>
        <dt>剩余可退</dt><dd class="mono"><?= Str::h($currency) ?> <?= number_format($remainingRefund / 100, 2) ?></dd>
      </dl>
    </div>
  </div>
</div>

<div class="card" style="margin-top:var(--s4)">
  <div class="card-head"><h2>退款</h2></div>
  <div class="card-pad">
    <?php if (in_array($status, ['paid', 'shipped'], true) && $remainingRefund > 0): ?>
      <form method="post" action="<?= $base ?>/shop/orders/<?= rawurlencode((string) $order['id']) ?>/refund" class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:flex-end">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <label class="field" style="min-width:140px">退款金额（元）
          <input type="number" name="amount_yuan" min="0.01" step="0.01" max="<?= number_format($remainingRefund / 100, 2, '.', '') ?>" value="<?= number_format($remainingRefund / 100, 2, '.', '') ?>" required>
        </label>
        <label class="field" style="min-width:200px">原因
          <input type="text" name="reason" maxlength="200" placeholder="如 买家退货 / 缺货">
        </label>
        <label class="row" style="gap:4px;align-items:center;font-size:13px">
          <input type="checkbox" name="restock" value="1"> 回补库存
        </label>
        <button class="btn btn-primary btn-sm" type="submit">记录退款</button>
      </form>
    <?php else: ?>
      <div class="muted" style="font-size:13px"><?= $remainingRefund <= 0 ? '已全额退款。' : '当前状态（' . Str::h($label[$status] ?? $status) . '）不可退款。' ?></div>
    <?php endif; ?>
    <?php if ($refunds): ?>
      <table style="margin-top:var(--s3)">
        <thead><tr><th>时间</th><th style="width:120px">金额</th><th>原因</th><th style="width:80px">回补库存</th><th style="width:120px">操作人</th></tr></thead>
        <tbody>
        <?php foreach ($refunds as $rf): ?>
          <tr>
            <td class="mono muted" style="font-size:12px"><?= Str::h((string) $rf['created_at']) ?></td>
            <td class="mono"><?= Str::h($currency) ?> <?= number_format(((int) $rf['amount_cents']) / 100, 2) ?></td>
            <td><?= Str::h((string) $rf['reason']) ?: '—' ?></td>
            <td><?= (int) $rf['restock'] ? '是' : '否' ?></td>
            <td class="muted" style="font-size:12px"><?= Str::h((string) $rf['created_by']) ?: '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php else: ?>
      <div class="muted" style="font-size:13px;margin-top:var(--s3)">暂无退款记录。</div>
    <?php endif; ?>
  </div>
</div>

<div class="card" style="margin-top:var(--s4)">
  <div class="card-head"><h2>备注 / 时间线</h2></div>
  <div class="card-pad">
    <form method="post" action="<?= $base ?>/shop/orders/<?= rawurlencode((string) $order['id']) ?>/note" class="row" style="gap:var(--s2);align-items:flex-end;flex-wrap:wrap">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <label class="field" style="flex:1;min-width:240px">添加备注
        <input type="text" name="note" maxlength="500" placeholder="如 已电话确认收货地址">
      </label>
      <button class="btn btn-primary btn-sm" type="submit">添加</button>
    </form>
    <?php if ($notes): ?>
      <div style="margin-top:var(--s3);display:grid;gap:var(--s2)">
      <?php foreach ($notes as $nt): ?>
        <div style="border-left:2px solid var(--line);padding-left:10px">
          <div style="font-size:13px"><?= Str::h((string) $nt['note']) ?></div>
          <div class="muted" style="font-size:11.5px"><?= Str::h((string) $nt['created_at']) ?><?= (string) ($nt['created_by'] ?? '') !== '' ? ' · ' . Str::h((string) $nt['created_by']) : '' ?></div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="muted" style="font-size:13px;margin-top:var(--s3)">暂无备注。</div>
    <?php endif; ?>
  </div>
</div>

<div class="card" style="margin-top:var(--s4)">
  <div class="card-head"><h2>编辑收件信息</h2></div>
  <div class="card-pad">
    <form method="post" action="<?= $base ?>/shop/orders/<?= rawurlencode((string) $order['id']) ?>/shipping">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <div class="grid-2">
        <label class="field">收货人<input type="text" name="buyer_name" value="<?= Str::h((string) $order['buyer_name']) ?>" maxlength="100"></label>
        <label class="field">邮箱<input type="email" name="buyer_email" value="<?= Str::h((string) $order['buyer_email']) ?>" maxlength="200"></label>
      </div>
      <div class="grid-2">
        <label class="field">电话<input type="text" name="buyer_phone" value="<?= Str::h((string) $order['buyer_phone']) ?>" maxlength="40"></label>
        <label class="field">城市<input type="text" name="ship_city" value="<?= Str::h((string) $order['ship_city']) ?>" maxlength="60"></label>
      </div>
      <div class="grid-2">
        <label class="field">邮编<input type="text" name="ship_postcode" value="<?= Str::h((string) $order['ship_postcode']) ?>" maxlength="20"></label>
        <label class="field">备注<input type="text" name="ship_note" value="<?= Str::h((string) $order['ship_note']) ?>" maxlength="200"></label>
      </div>
      <div class="grid-2">
        <label class="field">省 / 州<input type="text" name="ship_province" value="<?= Str::h((string) ($order['ship_province'] ?? '')) ?>" maxlength="60"></label>
        <label class="field">国家 / 地区<input type="text" name="ship_country" value="<?= Str::h((string) ($order['ship_country'] ?? '')) ?>" maxlength="60"></label>
      </div>
      <label class="field">地址<input type="text" name="ship_address" value="<?= Str::h((string) $order['ship_address']) ?>" maxlength="200"></label>
      <button class="btn btn-primary btn-sm" type="submit">保存收件信息</button>
    </form>
  </div>
</div>

<div class="card" style="margin-top:var(--s4)">
  <div class="card-head"><h2>商品行</h2></div>
  <table>
    <thead><tr><th>商品</th><th style="width:100px">单价</th><th style="width:70px">数量</th><th style="width:110px">小计</th></tr></thead>
    <tbody>
    <?php foreach ((array) ($order['items'] ?? []) as $it): ?>
      <tr>
        <td><?= Str::h((string) $it['product_name']) ?><?php if ($it['sku']): ?> <span class="mono muted" style="font-size:11px"><?= Str::h((string) $it['sku']) ?></span><?php endif; ?></td>
        <td class="mono"><?= number_format(((int) $it['unit_price_cents']) / 100, 2) ?></td>
        <td class="mono"><?= (int) $it['qty'] ?></td>
        <td class="mono"><?= number_format(((int) $it['line_total_cents']) / 100, 2) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
