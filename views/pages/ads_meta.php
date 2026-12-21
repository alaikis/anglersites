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
    <h1>Meta 账户</h1>
    <div class="sub">想投几个 Facebook 账户就加几个；每个账户一行（Pixel + 令牌）。也可以让 Facebook 授权自动添加。</div>
  </div>
  <div class="row" style="gap:8px;flex-wrap:wrap">
    <a class="btn" href="<?= Str::h($base) ?>/settings#ads">← 返回设置</a>
  </div>
</div>

<div class="card" id="accounts" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>Meta 账户</h2>
    <span class="muted" style="font-size:12.5px">
      <?= count($accounts) ?> 个账户
      <?php if ($connected && $expired): ?> · <span style="color:var(--c-danger)">令牌已过期</span>
      <?php elseif ($connected && $soon): ?> · <span style="color:var(--c-warn)">令牌临期 <?= (int) $daysLeft ?> 天</span>
      <?php endif; ?>
    </span>
  </div>

  <?php if ($accounts === []): ?>
    <div class="card-pad muted" style="font-size:13px">还没有 Meta 账户。在下方添加第一个。</div>
  <?php else: ?>
    <table class="data-table">
      <thead><tr><th>名称</th><th>Pixel ID</th><th>状态</th><th style="width:160px">操作</th></tr></thead>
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
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/ads/meta/accounts/<?= rawurlencode((string) $a['id']) ?>/edit">编辑</a>
              <form method="post" action="<?= Str::h($base) ?>/ads/meta/accounts/<?= rawurlencode((string) $a['id']) ?>/toggle" style="display:inline;margin-left:6px">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= !empty($a['enabled']) ? '停用' : '启用' ?></button>
              </form>
              <?php if ($ready): ?>
                <a class="btn btn-sm" style="margin-left:6px" href="<?= Str::h($base) ?>/ads/meta/oauth/start" title="用 Facebook 重新授权（会刷新/新增发现的 Pixel）">重新授权</a>
              <?php endif; ?>
              <form method="post" action="<?= Str::h($base) ?>/ads/meta/accounts/<?= rawurlencode((string) $a['id']) ?>/delete" style="display:inline;margin-left:6px">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit" onclick="return confirm('删除该 Meta 账户？')">删除</button>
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

  <div class="card-pad" style="border-top:1px solid var(--c-border)">
    <details <?= $accounts === [] ? 'open' : '' ?>>
      <summary style="cursor:pointer;font-weight:700">＋ 添加 Meta 账户</summary>
      <div style="margin-top:12px;display:grid;gap:10px">
        <div class="hint" style="font-size:12px;line-height:1.9;background:rgba(0,0,0,.035);border-radius:8px;padding:9px 11px">
          <div><b>Pixel ID / 令牌在哪拿：</b></div>
          <div>① 打开 <a href="https://business.facebook.com/events_manager2/" target="_blank" rel="noopener">Meta 事件管理器 Events Manager</a></div>
          <div>② 选你的 Pixel →「设置」里复制 <b>Pixel ID / 数据集 ID</b></div>
          <div>③ 同一 Pixel →「设置 → Conversions API」点 <b>生成访问令牌</b>，复制令牌</div>
          <div class="muted">不过期的长期令牌：<a href="https://business.facebook.com/settings/" target="_blank" rel="noopener">商务管理 → 系统用户</a> 生成</div>
          <div class="muted">手动添加不需要开发者应用，也无需申请权限，保存即生效。</div>
          <div class="muted">每个 Pixel 一行；<b>加不同 Pixel 即可多账户叠加投放</b>；同一 Pixel 再保存会覆盖该行。</div>
        </div>
        <form method="post" action="<?= Str::h($base) ?>/ads/meta/manual" style="display:grid;gap:8px">
          <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
          <div class="grid-2">
            <div class="field">
              <label>账户名称（可选）</label>
              <input type="text" name="meta_label" placeholder="Meta 主像素 / 备用账户" style="width:100%;margin-top:4px">
            </div>
            <div class="field">
              <label>Pixel ID（必填）</label>
              <input type="text" name="meta_pixel_id" placeholder="如 1234567890123456" style="width:100%;margin-top:4px" required>
            </div>
          </div>
          <div class="field">
            <label>CAPI 访问令牌（必填）</label>
            <input type="password" name="meta_capi_token" placeholder="EAAG…" autocomplete="off" style="width:100%;margin-top:4px" required>
          </div>
          <div class="field">
            <label>test_event_code（可选）</label>
            <input type="text" name="meta_test_event_code" placeholder="TEST12345" style="width:100%;margin-top:4px">
          </div>
          <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
            <button class="btn btn-primary" type="submit">保存账户 →</button>
            <?php if ($ready): ?>
              <a class="btn" href="<?= Str::h($base) ?>/ads/meta/oauth/start">或让 Facebook 授权自动添加 →</a>
            <?php endif; ?>
          </div>
          <?php if (!$ready): ?>
            <div class="hint muted" style="font-size:12px">「授权自动添加」需先在下方高级设置配置开发者应用（App ID/Secret）。手动添加不需要。</div>
          <?php endif; ?>
        </form>
      </div>
    </details>
  </div>
</div>

<details class="card" id="platform-config" style="margin-bottom:var(--s4)">
  <summary style="cursor:pointer;padding:12px 14px;font-weight:700">高级：开发者应用配置（仅「Facebook 授权自动添加」需要）</summary>
  <form method="post" action="<?= Str::h($base) ?>/settings/meta/platform" class="card-pad" style="display:grid;gap:10px;border-top:1px solid var(--c-border)">
    <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
    <div class="hint muted" style="font-size:12.5px;line-height:1.7">
      平台级配置，所有站点共用；.env 已配置时优先 .env。当前实例 .env：App ID <?= !empty($platEnv['app_id']) ? '已配置' : '未配置' ?> ·
      App Secret <?= !empty($platEnv['app_secret']) ? '已配置' : '未配置' ?> ·
      回调地址 <?= !empty($platEnv['redirect_uri']) ? '已配置' : '未配置' ?>。
      <?= $canEditPlatform ? '' : '你当前角色只读，仅 owner/admin 可修改。' ?>
    </div>
    <div class="grid-2">
      <div class="field">
        <label>Meta App ID</label>
        <input type="text" name="meta_app_id" value="<?= Str::h($platAppId) ?>" placeholder="App ID" style="width:100%;margin-top:4px" <?= $canEditPlatform ? '' : 'disabled' ?>>
      </div>
      <div class="field">
        <label>Meta App Secret<?= $platSecretMasked !== '' ? ' <span class="muted" style="font-weight:400">（当前：' . Str::h($platSecretMasked) . '，留空保持）</span>' : '' ?></label>
        <input type="password" name="meta_app_secret" value="" placeholder="<?= $platSecretMasked !== '' ? '留空保持原值' : 'App Secret' ?>" style="width:100%;margin-top:4px" <?= $canEditPlatform ? '' : 'disabled' ?>>
      </div>
    </div>
    <div class="field">
      <label>回调地址（可选，默认自动）</label>
      <input type="text" name="meta_redirect_uri" value="<?= Str::h($platRedirect) ?>" placeholder="<?= Str::h(AdsMeta::redirectUri()) ?>" style="width:100%;margin-top:4px" <?= $canEditPlatform ? '' : 'disabled' ?>>
    </div>
    <?php if ($canEditPlatform): ?>
      <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
        <button class="btn btn-primary" type="submit">保存应用配置</button>
        <a class="btn" href="<?= Str::h($base) ?>/ads/meta/wizard">配置向导 →</a>
      </div>
    <?php endif; ?>
  </form>
</details>
