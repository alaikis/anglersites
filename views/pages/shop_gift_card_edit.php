<?php
/** @var array $site */
$base = '/admin/s/' . Str::h((string) $site['slug']);
?>
<div class="page-head">
  <div>
    <h1>生成礼品卡</h1>
    <div class="sub">批量生成储值礼品卡码，面值单位「元」，自动转分落库。</div>
  </div>
</div>

<div class="card" style="max-width:520px">
  <form method="post" action="<?= $base ?>/shop/gift-cards" style="display:grid;gap:12px">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <label>面值（元，必填）
      <input type="number" name="amount_yuan" step="0.01" min="0.01" required style="width:100%">
    </label>
    <label>生成张数
      <input type="number" name="count" value="1" min="1" max="500" style="width:100%">
    </label>
    <label>持卡人邮箱（可选）
      <input type="email" name="owner_email" maxlength="120" style="width:100%">
    </label>
    <label>备注（可选）
      <input type="text" name="notes" maxlength="200" style="width:100%">
    </label>
    <label>过期时间（可选）
      <input type="datetime-local" name="expires_at" style="width:100%">
    </label>
    <div class="row">
      <button class="btn btn-primary" type="submit">生成</button>
      <a class="btn" href="<?= $base ?>/shop/gift-cards">返回</a>
    </div>
  </form>
</div>
