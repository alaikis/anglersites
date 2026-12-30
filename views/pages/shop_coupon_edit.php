<?php
/** @var array $site */ /** @var ?array $coupon */ /** @var array $values */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$isEdit = $coupon !== null;
?>
<div class="page-head">
  <div>
    <h1><?= $isEdit ? '编辑优惠券' : '新建优惠券' ?></h1>
    <div class="sub">折扣 percent 取 0-100；立减 fixed 单位为分（表单里按元填，自动 ×100）。</div>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/shop/coupons">← 返回优惠券</a>
  </div>
</div>

<form method="post" class="card" action="<?= $isEdit ? $base . '/shop/coupons/' . rawurlencode((string) $coupon['id']) : $base . '/shop/coupons' ?>">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <div class="card-pad">
    <div class="grid-2">
      <div class="field">
        <label for="cp-code">券码</label>
        <input type="text" id="cp-code" name="code" value="<?= $isEdit ? Str::h((string) $coupon['code']) : '' ?>" pattern="[A-Z0-9_-]{3,32}" <?= $isEdit ? 'disabled' : 'required' ?>>
        <div class="hint">大写字母/数字/-/_，3-32 位；创建后不可改。</div>
      </div>
      <div class="field">
        <label for="cp-type">类型</label>
        <select id="cp-type" name="type">
          <option value="fixed" <?= $isEdit && $coupon['type'] === 'fixed' ? 'selected' : '' ?>>立减</option>
          <option value="percent" <?= $isEdit && $coupon['type'] === 'percent' ? 'selected' : '' ?>>折扣（%）</option>
        </select>
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="cp-value">数值（立减填金额元 / 折扣填百分比 0-100）</label>
        <input type="number" id="cp-value" name="value" value="<?= $isEdit ? ($coupon['type'] === 'percent' ? (int) $coupon['value'] : number_format(((float) $coupon['value']) / 100, 2, '.', '')) : '' ?>" min="0" step="0.01">
      </div>
      <div class="field">
        <label for="cp-min">使用门槛（元，0 = 无门槛）</label>
        <input type="number" id="cp-min" name="min_total_yuan" value="<?= $isEdit ? number_format(((float) $coupon['min_total_cents']) / 100, 2, '.', '') : '' ?>" min="0" step="0.01">
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="cp-max">限次（0 = 不限）</label>
        <input type="number" id="cp-max" name="max_uses" value="<?= $isEdit ? (int) $coupon['max_uses'] : '0' ?>" min="0">
      </div>
      <div class="field">
        <label for="cp-ends">有效期至（留空 = 长期）</label>
        <input type="date" id="cp-ends" name="ends_at" value="<?= $isEdit && !empty($coupon['ends_at']) ? substr((string) $coupon['ends_at'], 0, 10) : '' ?>">
      </div>
    </div>
    <div class="field">
      <label class="row" style="gap:var(--s2)">
        <input type="checkbox" name="enabled" value="1" <?= (!$isEdit || (int) $coupon['enabled']) ? 'checked' : '' ?>>
        <span>启用</span>
      </label>
    </div>
  </div>
  <div class="card-pad row" style="gap:var(--s2);border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit"><?= $isEdit ? '保存优惠券' : '创建优惠券' ?></button>
    <a class="btn" href="<?= $base ?>/shop/coupons">取消</a>
  </div>
</form>
