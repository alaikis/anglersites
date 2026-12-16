<?php
/** @var array $site @var array $pixels */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>选择 Meta Pixel</h1>
    <div class="sub">授权成功，发现 <?= count($pixels) ?> 个可用 Pixel。选择要接入本站点的 Pixel。</div>
  </div>
  <a class="btn" href="<?= Str::h($base) ?>/settings#ads">← 返回设置</a>
</div>

<form method="post" action="<?= Str::h($base) ?>/ads/meta/oauth/pick" class="card">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <table class="data-table">
    <thead><tr><th style="width:40px"></th><th>Pixel 名称</th><th>Pixel ID</th><th>广告账户</th></tr></thead>
    <tbody>
    <?php foreach ($pixels as $i => $p): ?>
      <tr>
        <td><input type="radio" name="pixel_id" value="<?= Str::h((string) ($p['id'] ?? '')) ?>" <?= $i === 0 ? 'checked' : '' ?> required></td>
        <td><?= Str::h((string) ($p['name'] ?? '')) ?></td>
        <td><code><?= Str::h((string) ($p['id'] ?? '')) ?></code></td>
        <td>
          <?= Str::h((string) ($p['account_name'] ?? '')) ?>
          <?php if ((string) ($p['account_id'] ?? '') !== ''): ?>
            <span class="muted">(<?= Str::h((string) $p['account_id']) ?>)</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="card-pad">
    <button type="submit" class="btn btn-primary">接入所选 Pixel</button>
    <span class="muted" style="font-size:12px;margin-left:8px">接入后会开启广告跟踪与 CAPI 服务端转发；长期令牌写入该站点设置。</span>
  </div>
</form>
