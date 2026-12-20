<?php
/** @var array $site @var array $status @var array $platform @var array $platformEnv @var bool $canEditPlatform @var string $csrf */
$base = '/admin/s/' . $site['slug'];
$connected = !empty($status['connected']);
$ts = (array) ($status['token_state'] ?? []);
$daysLeft = $ts['days_left'] ?? null;
$expired = !empty($ts['expired']);
$soon = !empty($ts['soon']);
$accounts = (array) ($status['accounts'] ?? []);
$ready = AdsMeta::ready();
$plat = (array) ($platform ?? []);
$platEnv = (array) ($platformEnv ?? []);
$platSecretSet = !empty($plat['meta_app_secret_set']);
$platSecretMasked = (string) ($plat['meta_app_secret_masked'] ?? '');
$platAppId = (string) ($plat['meta_app_id'] ?? '');
$platRedirect = (string) ($plat['meta_redirect_uri'] ?? '');
?>
<div class="page-head">
  <div>
    <h1>Meta 一键接入</h1>
    <div class="sub">Meta（Facebook）广告授权、令牌状态与多账户管理。</div>
  </div>
  <div class="row" style="gap:8px;flex-wrap:wrap">
    <a class="btn" href="<?= Str::h($base) ?>/settings#ads">← 返回设置</a>
    <a class="btn" href="<?= Str::h($base) ?>/ads/meta/wizard">打开配置向导 →</a>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>连接状态</h2></div>
  <div class="card-pad">
    <div class="row" style="gap:10px;align-items:center;margin-bottom:10px">
      <?php if ($connected && $expired): ?>
        <span class="badge badge-danger"><span class="dot"></span>令牌已过期</span>
      <?php elseif ($connected && $soon): ?>
        <span class="badge badge-warn"><span class="dot"></span>令牌临期（<?= (int) $daysLeft ?> 天）</span>
      <?php elseif ($connected): ?>
        <span class="badge badge-success"><span class="dot"></span>已连接</span>
      <?php else: ?>
        <span class="badge badge-muted"><span class="dot"></span>未连接</span>
      <?php endif; ?>
      <?php if ($connected && $daysLeft !== null && !$expired): ?>
        <span class="muted" style="font-size:12.5px">令牌有效期：<?= (int) $daysLeft ?> 天（<?= Str::h(substr((string) ($ts['expires_at'] ?? ''), 0, 10)) ?>）</span>
      <?php endif; ?>
    </div>

    <div class="row" style="gap:8px;flex-wrap:wrap">
      <?php if ($ready): ?>
        <a class="btn btn-primary" href="<?= Str::h($base) ?>/ads/meta/oauth/start"><?= $connected ? '重新接入' : '一键接入 Meta 广告' ?></a>
      <?php else: ?>
        <a class="btn btn-primary" href="<?= Str::h($base) ?>/ads/meta/wizard">配置 Meta 应用（部署方）</a>
      <?php endif; ?>
      <?php if ($connected): ?>
        <form method="post" action="<?= Str::h($base) ?>/ads/meta/oauth/disconnect" style="display:inline">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <button class="btn btn-sm" type="submit" onclick="return confirm('断开后将清空 Meta Pixel / CAPI 令牌，确定？')">断开</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)" id="platform-config">
  <div class="card-head">
    <h2>修改 Meta 应用配置</h2>
    <span class="muted" style="font-size:12.5px">已配置后可再次修改 App ID / App Secret / 回调地址；平台级配置所有站点共用，.env 已配置时优先 .env</span>
  </div>
  <form method="post" action="<?= Str::h($base) ?>/settings/meta/platform" class="card-pad" style="display:grid;gap:10px">
    <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
    <div class="hint muted" style="font-size:12.5px;line-height:1.7">
      当前实例 .env：App ID <?= !empty($platEnv['app_id']) ? '已配置' : '未配置' ?> ·
      App Secret <?= !empty($platEnv['app_secret']) ? '已配置' : '未配置' ?> ·
      回调地址 <?= !empty($platEnv['redirect_uri']) ? '已配置' : '未配置' ?>。
      <?= $canEditPlatform ? '' : '你当前角色只读，仅 owner/admin 可修改。' ?>
    </div>
    <div class="grid-2">
      <div class="field">
        <label>Meta App ID</label>
        <input type="text" name="meta_app_id" value="<?= Str::h($platAppId) ?>" placeholder="第 1 步复制的 App ID" style="width:100%;margin-top:4px" <?= $canEditPlatform ? '' : 'disabled' ?>>
      </div>
      <div class="field">
        <label>Meta App Secret<?= $platSecretMasked !== '' ? ' <span class="muted" style="font-weight:400">（当前已配置：' . Str::h($platSecretMasked) . '，留空保持）</span>' : '' ?></label>
        <input type="password" name="meta_app_secret" value="" placeholder="<?= $platSecretMasked !== '' ? '留空保持原值' : '第 1 步复制的 App Secret' ?>" style="width:100%;margin-top:4px" <?= $canEditPlatform ? '' : 'disabled' ?>>
      </div>
    </div>
    <div class="field">
      <label>回调地址（可选，默认自动）</label>
      <input type="text" name="meta_redirect_uri" value="<?= Str::h($platRedirect) ?>" placeholder="<?= Str::h(AdsMeta::redirectUri()) ?>" style="width:100%;margin-top:4px" <?= $canEditPlatform ? '' : 'disabled' ?>>
      <div class="hint">留空则按访问域名自动算；多域名/反代场景再写死。</div>
    </div>
    <?php if ($canEditPlatform): ?>
      <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
        <button class="btn btn-primary" type="submit">保存 Meta 应用配置</button>
        <a class="btn" href="<?= Str::h($base) ?>/ads/meta/wizard">打开配置向导 →</a>
      </div>
    <?php else: ?>
      <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
        <span class="muted" style="font-size:12.5px">仅站点所有者/管理员可修改平台级 Meta 配置。</span>
      </div>
    <?php endif; ?>
  </form>
</div>

<div class="card" style="margin-bottom:var(--s4)" id="accounts">
  <div class="card-head">
    <h2>Meta 账户 / 像素</h2>
    <span class="muted" style="font-size:12.5px"><?= count($accounts) ?> 个启用账户</span>
  </div>
  <?php if ($accounts === []): ?>
    <div class="card-pad muted" style="font-size:13px">
      暂无 Meta 账户。点击上方「一键接入」授权后自动发现并写入；也可通过 MCP <code>ads_account_create</code>（platform=meta）手动添加。
    </div>
  <?php else: ?>
    <table class="data-table">
      <thead><tr><th>名称</th><th>Pixel ID</th><th>状态</th><th style="width:120px">操作</th></tr></thead>
      <tbody>
      <?php foreach ($accounts as $a): ?>
        <tr>
          <td><?= Str::h((string) ($a['label'] ?? '')) ?></td>
          <td><code><?= Str::h((string) ($a['pixel_id'] ?? '')) ?></code></td>
          <td>
            <?php if (!empty($a['enabled'])): ?>
              <span class="badge badge-success"><span class="dot"></span>启用</span>
            <?php else: ?>
              <span class="badge badge-muted"><span class="dot"></span>停用</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ((string) ($a['id'] ?? '') !== 'legacy'): ?>
              <form method="post" action="<?= Str::h($base) ?>/ads/meta/accounts/<?= rawurlencode((string) $a['id']) ?>/toggle" style="display:inline">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= !empty($a['enabled']) ? '停用' : '启用' ?></button>
              </form>
            <?php else: ?>
              <span class="muted" style="font-size:12px">legacy（旧 settings）</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <div class="card-pad">
    <div class="hint muted" style="font-size:12px">
      停用/启用影响该账户是否参与服务端 CAPI 转发（fan-out）。多账户的添加/删除请用 MCP 工具 <code>ads_account_create</code> / <code>ads_account_delete</code>，或在此页「一键接入」自动发现后新增。
    </div>
  </div>
</div>
