<?php
/** @var array $site */ /** @var array $coupons */
$base = '/admin/s/' . Str::h((string) $site['slug']);
?>
<div class="page-head">
  <div>
    <h1>优惠券</h1>
    <div class="sub">固定立减（分）或折扣（%）；可设门槛与限次，下单时校验并核销。</div>
  </div>
  <div class="row">
    <a class="btn btn-primary" href="<?= $base ?>/shop/coupons/new">新建优惠券</a>
  </div>
</div>

<?php if (!$coupons): ?>
  <?= Views::render('partial/empty', [
      'title' => '还没有优惠券',
      'desc' => '点右上角「新建优惠券」。',
      'cta' => ['href' => $base . '/shop/coupons/new', 'label' => '新建优惠券'],
  ]) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th style="width:140px">券码</th>
          <th style="width:110px">类型</th>
          <th style="width:100px">门槛</th>
          <th style="width:90px">限次</th>
          <th style="width:80px">已用</th>
          <th style="width:90px">状态</th>
          <th style="width:150px">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($coupons as $cp): ?>
        <tr>
          <td class="mono"><?= Str::h((string) $cp['code']) ?></td>
          <td><?= $cp['type'] === 'percent' ? ('减 ' . (int) $cp['value'] . '%') : ('立减 ' . ((int) $cp['value']) / 100) ?></td>
          <td class="muted"><?= ((int) $cp['min_total_cents']) > 0 ? ('≥ ' . number_format(((int) $cp['min_total_cents']) / 100, 2)) : '—' ?></td>
          <td class="muted"><?= ((int) $cp['max_uses']) > 0 ? (int) $cp['max_uses'] : '不限' ?></td>
          <td class="muted"><?= (int) $cp['used_count'] ?></td>
          <td><?= (int) $cp['enabled'] ? Views::orderBadge('active') : Views::orderBadge('trashed') ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <a class="btn btn-sm" href="<?= $base ?>/shop/coupons/<?= rawurlencode((string) $cp['id']) ?>">编辑</a>
              <form method="post" action="<?= $base ?>/shop/coupons/<?= rawurlencode((string) $cp['id']) ?>/toggle" style="display:contents">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= (int) $cp['enabled'] ? '停用' : '启用' ?></button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
