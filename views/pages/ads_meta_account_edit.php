<?php
/** @var array $site @var array $account @var array $cfg @var string $csrf */
$base = '/admin/s/' . $site['slug'];
$id = (string) ($account['id'] ?? '');
$label = (string) ($account['label'] ?? '');
$pixel = (string) ($cfg['pixel_id'] ?? '');
$testCode = (string) ($cfg['test_event_code'] ?? '');
$enabled = !empty($account['enabled']);
$hasToken = (string) ($cfg['capi_token'] ?? '') !== '';
?>
<div class="page-head">
  <div>
    <h1>编辑 Meta 账户</h1>
    <div class="sub">Pixel <code><?= Str::h($pixel) ?></code> · 修改名称 / Pixel / 令牌 / 测试码，令牌留空则保持不变</div>
  </div>
  <div class="row" style="gap:8px;flex-wrap:wrap">
    <a class="btn" href="<?= Str::h($base) ?>/ads/meta">← 返回 Meta 账户</a>
  </div>
</div>

<div class="card">
  <form method="post" action="<?= Str::h($base) ?>/ads/meta/accounts/<?= rawurlencode($id) ?>/edit" class="card-pad" style="display:grid;gap:10px">
    <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
    <div class="grid-2">
      <div class="field">
        <label>账户名称</label>
        <input type="text" name="meta_label" value="<?= Str::h($label) ?>" placeholder="如 主像素 / 备用账户" style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>Pixel ID（必填）</label>
        <input type="text" name="meta_pixel_id" value="<?= Str::h($pixel) ?>" placeholder="如 1234567890123456" style="width:100%;margin-top:4px" required>
      </div>
    </div>
    <div class="field">
      <label>CAPI 访问令牌 <?= $hasToken ? '<span class="muted" style="font-weight:400">（已保存，留空保持不变；粘贴新令牌则覆盖）</span>' : '' ?></label>
      <input type="password" name="meta_capi_token" value="" placeholder="<?= $hasToken ? '留空保持当前令牌' : '粘贴 CAPI 访问令牌' ?>" autocomplete="off" style="width:100%;margin-top:4px" <?= $hasToken ? '' : 'required' ?>>
      <div class="hint">Events Manager → 你的 Pixel →「设置 → Conversions API → 生成访问令牌」获取。</div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label>test_event_code（可选）</label>
        <input type="text" name="meta_test_event_code" value="<?= Str::h($testCode) ?>" placeholder="TEST12345" style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>状态</label>
        <label style="display:flex;align-items:center;gap:8px;margin-top:8px">
          <input type="checkbox" name="meta_enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
          <span>启用（参与 CAPI 转发 fan-out）</span>
        </label>
      </div>
    </div>
    <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
      <button class="btn btn-primary" type="submit">保存修改 →</button>
      <a class="btn" href="<?= Str::h($base) ?>/ads/meta">取消</a>
    </div>
  </form>
</div>
