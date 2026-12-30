<?php
/** @var array $site */ /** @var ?array $zone */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$isEdit = $zone !== null;
$name = (string) ($zone['name'] ?? '');
$cities = Shop::cleanCities((string) ($zone['cities'] ?? ''));
$mode = (string) ($zone['mode'] ?? 'flat');
$flat = number_format(((int) ($zone['flat_cents'] ?? 0)) / 100, 2, '.', '');
$perItem = number_format(((int) ($zone['per_item_cents'] ?? 0)) / 100, 2, '.', '');
$perKg = number_format(((int) ($zone['per_kg_cents'] ?? 0)) / 100, 2, '.', '');
$threshold = number_format(((int) ($zone['free_threshold_cents'] ?? 0)) / 100, 2, '.', '');
$sort = (string) ($zone['sort_order'] ?? '0');
$enabled = $isEdit ? !empty($zone['enabled']) : true;
$modes = ['free' => '包邮', 'flat' => '固定运费', 'per_item' => '按件计', 'weight' => '按重量', 'threshold_free' => '满额免邮'];
?>
<div class="page-head">
  <div>
    <h1><?= $isEdit ? '编辑运费分区' : '新建运费分区' ?></h1>
    <div class="sub">城市列表逗号分隔（如 浙江,上海,江苏）；留空 = 默认区（未匹配到具体城市时回落）。</div>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/shop/shipping">← 返回分区</a>
  </div>
</div>

<form method="post" class="card" action="<?= $isEdit ? $base . '/shop/shipping/' . rawurlencode((string) $zone['id']) : $base . '/shop/shipping/new' ?>">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <div class="card-pad">
    <div class="grid-2">
      <div class="field">
        <label for="z-name">分区名称</label>
        <input type="text" id="z-name" name="name" value="<?= Str::h($name) ?>" required maxlength="60" placeholder="如 江浙沪 / 默认区">
      </div>
      <div class="field">
        <label for="z-cities">城市（逗号分隔，留空=默认区）</label>
        <input type="text" id="z-cities" name="cities" value="<?= Str::h($cities) ?>" maxlength="1000" placeholder="浙江,上海,江苏">
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="z-mode">运费模式</label>
        <select id="z-mode" name="mode">
          <?php foreach ($modes as $mv => $ml): ?>
            <option value="<?= $mv ?>" <?= $mode === $mv ? 'selected' : '' ?>><?= Str::h($ml) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="z-sort">排序（小先匹配）</label>
        <input type="number" id="z-sort" name="sort_order" value="<?= Str::h($sort) ?>">
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="z-flat">固定运费（元）</label>
        <input type="number" id="z-flat" name="flat_yuan" value="<?= Str::h($flat) ?>" min="0" step="0.01">
      </div>
      <div class="field">
        <label for="z-per">单件运费（元，按件计用）</label>
        <input type="number" id="z-per" name="per_item_yuan" value="<?= Str::h($perItem) ?>" min="0" step="0.01">
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="z-wkg">按重量运费（元/公斤）</label>
        <input type="number" id="z-wkg" name="per_kg_yuan" value="<?= Str::h($perKg) ?>" min="0" step="0.01">
        <div class="hint">按重量模式：运费 = 订单总重量(克)/1000 × 该值；无重量回落固定运费。</div>
      </div>
      <div class="field">
        <label for="z-th">满额免邮门槛（元，0=不启用）</label>
        <input type="number" id="z-th" name="free_threshold_yuan" value="<?= Str::h($threshold) ?>" min="0" step="0.01">
      </div>
    </div>
    <div class="field">
      <label class="row" style="gap:var(--s2)">
        <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
        <span>启用（参与匹配）</span>
      </label>
    </div>
  </div>
  <div class="card-pad row" style="gap:var(--s2);border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit"><?= $isEdit ? '保存分区' : '创建分区' ?></button>
    <a class="btn" href="<?= $base ?>/shop/shipping">取消</a>
  </div>
</form>
