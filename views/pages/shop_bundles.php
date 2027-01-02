<?php
/** @var array $site */ /** @var array $bundles */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$products = Shop::list((string) $site['id'], false, true);
$pName = [];
foreach ($products as $p) {
    $pName[(string) $p['id']] = (string) $p['name'];
}
$cur = (string) ($site['currency'] ?? 'CNY');
$money = static fn(int $c): string => number_format($c / 100, 2) . ' ' . $cur;
?>
<div class="page-head">
  <div>
    <h1>捆绑销售</h1>
    <div class="sub">主商品 + 子商品组合，组合价 / 额外立减，成套销售。</div>
  </div>
</div>

<div class="card" style="max-width:640px;margin-bottom:16px">
  <form method="post" action="<?= $base ?>/shop/bundles" style="display:grid;gap:10px">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <label>主商品
      <select name="main_product_id" required style="width:100%">
        <option value="">选择主商品…</option>
        <?php foreach ($products as $p): ?>
          <option value="<?= Str::h((string) $p['id']) ?>"><?= Str::h((string) $p['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>子商品（空格 / 逗号分隔商品 ID 或名称，最多 20）
      <input type="text" name="child_product_ids" style="width:100%" placeholder="商品ID 或 名称">
    </label>
    <div class="row">
      <label style="flex:1">组合价（元，可空=各子商品原价之和）<input type="number" name="bundle_price_yuan" step="0.01" min="0" style="width:100%"></label>
      <label style="flex:1">额外立减（元）<input type="number" name="discount_yuan" step="0.01" min="0" value="0" style="width:100%"></label>
    </div>
    <label>捆绑名（可选）<input type="text" name="name" maxlength="120" style="width:100%"></label>
    <label><input type="checkbox" name="enabled" value="1" checked> 启用</label>
    <div class="row">
      <button class="btn btn-primary" type="submit">创建捆绑</button>
    </div>
  </form>
</div>

<?php if (!$bundles): ?>
  <?= Views::render('partial/empty', ['title' => '还没有捆绑', 'desc' => '在上方创建第一个捆绑组合。']) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th>名称</th>
          <th>主商品</th>
          <th>子商品</th>
          <th style="width:110px">组合价</th>
          <th style="width:90px">立减</th>
          <th style="width:80px">状态</th>
          <th style="width:90px">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($bundles as $b): ?>
        <tr>
          <td><?= Str::h((string) ($b['name'] !== '' ? $b['name'] : $b['main_product_id'])) ?></td>
          <td class="muted"><?= Str::h($pName[(string) $b['main_product_id']] ?? (string) $b['main_product_id']) ?></td>
          <td class="muted">
            <?php $kids = json_decode((string) $b['child_product_ids'], true) ?: []; ?>
            <?= count($kids) . ' 件' ?>
          </td>
          <td><?= $b['bundle_price_cents'] > 0 ? $money((int) $b['bundle_price_cents']) : '—' ?></td>
          <td class="muted"><?= (int) $b['discount_cents'] > 0 ? $money((int) $b['discount_cents']) : '—' ?></td>
          <td><?= (int) $b['enabled'] ? Views::orderBadge('active') : Views::orderBadge('trashed') ?></td>
          <td>
            <form method="post" action="<?= $base ?>/shop/bundles/<?= rawurlencode((string) $b['id']) ?>/delete" style="display:contents">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <button class="btn btn-sm" type="submit" onclick="return confirm('删除该捆绑？')">删除</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
