<?php
/** @var array $site */ /** @var array $zones */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$modeLabels = ['free' => '包邮', 'flat' => '固定运费', 'per_item' => '按件计', 'weight' => '按重量', 'threshold_free' => '满额免邮'];
?>
<div class="page-head">
  <div>
    <h1>运费分区</h1>
    <div class="sub">按城市匹配的运费分区；城市列表留空 = 默认区（未匹配时回落）。未配置分区时走「商城设置」里的全局运费策略。</div>
  </div>
  <div class="row">
    <a class="btn btn-primary" href="<?= $base ?>/shop/shipping/new">新建分区</a>
  </div>
</div>

<?php if (!$zones): ?>
  <?= Views::render('partial/empty', [
      'title' => '还没有运费分区',
      'desc' => '未配置分区时，结算使用「商城设置」中的全局运费策略。',
      'cta' => ['href' => $base . '/shop/shipping/new', 'label' => '新建分区'],
  ]) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
        <tr>
          <th>分区</th>
          <th style="width:180px">城市</th>
          <th style="width:110px">模式</th>
          <th style="width:150px">费率</th>
          <th style="width:70px">排序</th>
          <th style="width:80px">状态</th>
          <th style="width:170px">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($zones as $z): ?>
        <?php
        $cities = Shop::cleanCities((string) ($z['cities'] ?? ''));
        $rate = '';
        switch ((string) $z['mode']) {
            case 'free': $rate = '0'; break;
            case 'per_item': $rate = '¥' . number_format(((int) $z['per_item_cents']) / 100, 2) . '/件'; break;
            case 'weight': $rate = '¥' . number_format(((int) $z['per_kg_cents']) / 100, 2) . '/kg'; break;
            case 'threshold_free': $rate = '满 ¥' . number_format(((int) $z['free_threshold_cents']) / 100, 2) . ' 免 · ¥' . number_format(((int) $z['flat_cents']) / 100, 2); break;
            default: $rate = '¥' . number_format(((int) $z['flat_cents']) / 100, 2); break;
        }
        ?>
        <tr>
          <td>
            <a class="btn btn-sm" href="<?= $base ?>/shop/shipping/<?= rawurlencode((string) $z['id']) ?>"><?= Str::h((string) $z['name']) ?></a>
            <?php if ($cities === ''): ?><span class="muted" style="font-size:12px">（默认区）</span><?php endif; ?>
          </td>
          <td class="muted" style="font-size:13px"><?= $cities !== '' ? Str::h($cities) : '—' ?></td>
          <td><?= Str::h($modeLabels[(string) $z['mode']] ?? (string) $z['mode']) ?></td>
          <td class="mono" style="font-size:12px"><?= Str::h($rate) ?></td>
          <td class="mono muted"><?= (int) ($z['sort_order'] ?? 0) ?></td>
          <td><?= (int) ($z['enabled'] ?? 1) ? Views::orderBadge('active') : Views::orderBadge('cancelled') ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <form method="post" action="<?= $base ?>/shop/shipping/<?= rawurlencode((string) $z['id']) ?>/toggle" style="display:contents">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= (int) ($z['enabled'] ?? 1) ? '停用' : '启用' ?></button>
              </form>
              <form method="post" action="<?= $base ?>/shop/shipping/<?= rawurlencode((string) $z['id']) ?>/delete" style="display:contents"
                    onsubmit="return confirm('确定删除该运费分区？')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm btn-danger" type="submit">删除</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
