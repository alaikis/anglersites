<?php
/** @var array $site @var array $status @var bool $ready @var string $redirect @var string $env_block @var array $platform @var string $csrf */
$base = '/admin/s/' . $site['slug'];
$plat = (array) ($platform ?? []);
$appId = (string) ($plat['meta_app_id'] ?? '');
$secretMasked = (string) ($plat['meta_app_secret_masked'] ?? '');
$redirectNow = (string) ($redirect ?? '');
$credSource = $ready ? ($appId !== '' ? 'platform' : 'env') : 'none';
// 步骤完成度：1=在 Meta 建应用并拿到凭据（ready 代表 App ID/Secret 已可发起授权）
// 2=填写应用凭据表单  3=完成一键授权
$step1Done = $ready || !empty($status['connected']);
$step2Done = $step1Done;
$step3Done = $ready && !empty($status['connected']);
// 当前应显示的步骤：只渲染一个内容区（与步骤器同步）
$curStep = $step3Done ? 3 : ($step2Done ? 3 : ($step1Done ? 2 : 1));
// 用户点“我已完成”后进入第 2 步表单；保存后进入第 3 步
$curStep = isset($wizard_ack_app_ready) && $wizard_ack_app_ready ? 2 : $curStep;
?>
<div class="page-head">
  <div>
    <h1>Meta 应用配置向导</h1>
    <div class="sub">三步完成：① 在 Meta 建一次应用 → ② 在这里填 App ID / Secret → ③ 一键授权广告账户。之后无需再管。</div>
  </div>
  <div class="row" style="gap:8px;flex-wrap:wrap">
    <a class="btn" href="<?= Str::h($base) ?>/ads/meta">← Meta 状态页</a>
  </div>
</div>

<?php $connected = !empty($status['connected']); ?>
<?php if ($connected): ?>
  <div class="alert alert-ok" style="margin-bottom:var(--s4)">
    ✅ Meta 已授权连接。当前凭据来源：<?= $credSource === 'env' ? '服务器 .env' : '后台配置' ?>。可在第 3 步管理或重新接入。
  </div>
<?php elseif ($ready): ?>
  <div class="alert alert-ok" style="margin-bottom:var(--s4)">
    ✅ Meta 应用凭据已就绪（来源：<?= $credSource === 'env' ? '服务器 .env' : '后台配置' ?>）。进入第 3 步完成一键授权。
  </div>
<?php else: ?>
  <div class="alert alert-warn" style="margin-bottom:var(--s4)">
    ⚠️ 尚未配置 Meta 应用凭据。完成第 1、2 步后即可一键授权，无需改服务器文件。
  </div>
<?php endif; ?>

<!-- 步骤器 -->
<div class="msteps" style="margin-bottom:var(--s4)">
  <div class="mstep <?= $step1Done ? 'mstep-done' : ($curStep === 1 ? 'mstep-active' : '') ?>">
    <div class="mstep-n"><?= $step1Done ? '✓' : '1' ?></div><div class="mstep-t">在 Meta 建应用</div><div class="mstep-d">人工一次</div>
  </div>
  <div class="mstep-line <?= $step2Done ? 'mstep-line-done' : '' ?>"></div>
  <div class="mstep <?= $step2Done ? 'mstep-done' : ($curStep === 2 ? 'mstep-active' : '') ?>">
    <div class="mstep-n"><?= $step2Done ? '✓' : '2' ?></div><div class="mstep-t">填写应用凭据</div><div class="mstep-d">表单提交</div>
  </div>
  <div class="mstep-line <?= ($ready || $step3Done) ? 'mstep-line-done' : '' ?>"></div>
  <div class="mstep <?= $step3Done ? 'mstep-done' : ($curStep === 3 ? 'mstep-active' : '') ?>">
    <div class="mstep-n"><?= $step3Done ? '✓' : '3' ?></div><div class="mstep-t">一键授权</div><div class="mstep-d"><?= $step3Done ? '已连接' : '点一下' ?></div>
  </div>
</div>

<?php if ($curStep === 1): ?>
<!-- 第 1 步：未确认/未配置 Meta 应用凭据时，只显示“建应用 + 下一步去表单” -->
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>第 1 步 · 在 Meta 建一个应用（唯一人工步骤）</h2></div>
  <div class="card-pad">
    <ol style="line-height:1.9;font-size:13.5px;margin:0 0 10px">
      <li>打开下方「去 Meta 开发者后台」→ 登录 → 创建应用（类型选 <b>其他 / Other</b>）。</li>
      <li>「设置 → 基本信息」复制 <b>App ID</b> 与 <b>App Secret</b>（点“显示”）。</li>
      <li>「Facebook 登录 → 设置 → 有效 OAuth 重定向 URI」填入下面<b>真实回调地址</b>并保存。</li>
      <li>「用户角色 / 应用测试员」把自己加进去，让 ads_management 在你自己的广告账户直接生效。</li>
    </ol>
    <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
      <a class="btn" href="https://developers.facebook.com" target="_blank" rel="noopener">去 Meta 开发者后台 →</a>
      <span class="muted" style="font-size:12.5px">真实回调地址（照抄填入 Meta 后台）：</span>
    </div>
    <div class="urow" style="margin:8px 0">
      <code class="mono"><?= Str::h($redirectNow) ?></code>
      <button type="button" class="btn btn-sm" data-copy="<?= Str::h($redirectNow) ?>">复制</button>
    </div>
    <p class="muted" style="font-size:12.5px;margin:8px 0 12px">为什么必须人工建应用：Meta 平台没有“用 API 创建应用”的接口，这是全行业规则；建好后终端用户全程只点“授权”，碰不到这些。</p>
    <form method="post" action="<?= Str::h($base) ?>/ads/meta/wizard">
      <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
      <input type="hidden" name="wizard_ack_app_ready" value="1">
      <button type="submit" class="btn btn-primary">我已完成，下一步填写凭据 →</button>
    </form>
  </div>
</div>
<?php elseif ($curStep === 2): ?>
<!-- 第 2 步：已确认建应用（或已配过凭据），只显示表单 -->
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>第 2 步 · 填写应用凭据（表单保存，无需改 .env）</h2></div>
  <div class="card-pad">
    <form method="post" action="<?= Str::h($base) ?>/ads/meta/wizard" style="display:grid;gap:10px">
      <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
      <div>
        <label>App ID</label>
        <input type="text" name="meta_app_id" value="<?= Str::h($appId) ?>" placeholder="第 1 步复制的 App ID" style="width:100%;margin-top:4px">
      </div>
      <div>
        <label>App Secret <?= $secretMasked !== '' ? '<span class="muted" style="font-weight:400">（当前已配置：' . Str::h($secretMasked) . '，留空保持）</span>' : '' ?></label>
        <input type="password" name="meta_app_secret" value="" placeholder="<?= $secretMasked !== '' ? '留空保持原值' : '第 1 步复制的 App Secret' ?>" style="width:100%;margin-top:4px">
      </div>
      <div>
        <label>回调地址（可选，默认自动）</label>
        <input type="text" name="meta_redirect_uri" value="<?= Str::h($plat['meta_redirect_uri'] ?? '') ?>" placeholder="<?= Str::h($redirectNow) ?>" style="width:100%;margin-top:4px">
        <p class="muted" style="font-size:12px;margin:4px 0 0">留空则用上方自动算出的真实回调；多域名/反代 Host 不一致时再填。</p>
      </div>
      <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
        <button type="submit" class="btn btn-primary">保存凭据，进入第 3 步 →</button>
        <span class="muted" style="font-size:12.5px">保存后立即生效，无需重启/改服务器文件。</span>
      </div>
    </form>
  </div>
</div>
<?php else: ?>
<!-- 第 3 步：凭据已就绪或已连接，只显示一键授权/管理 -->
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>第 3 步 · 一键授权广告账户</h2></div>
  <div class="card-pad">
    <?php if ($ready): ?>
      <p style="font-size:13.5px;margin:0 0 10px">凭据就绪。点下方按钮会跳到 Facebook 登录并授权，系统自动发现你的 Pixel / 广告账户，开启客户端 + 服务端 CAPI 双通道。</p>
      <div class="row" style="gap:8px;flex-wrap:wrap">
        <a class="btn btn-primary" href="<?= Str::h($base) ?>/ads/meta/oauth/start"><?= $step3Done ? '重新接入 Meta 广告 →' : '一键接入 Meta 广告 →' ?></a>
        <a class="btn" href="<?= Str::h($base) ?>/ads/meta">看 Meta 状态页 →</a>
      </div>
      <?php if ($step3Done): ?>
        <div class="alert alert-ok" style="margin-top:12px">✅ 当前已连接。可随时重新接入或停用账户。</div>
      <?php endif; ?>
    <?php else: ?>
      <p style="font-size:13px;color:var(--c-muted)">完成第 2 步保存凭据后，这里会亮起授权按钮。</p>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<script>
(function(){
  document.querySelectorAll('[data-copy]').forEach(function(b){
    b.addEventListener('click', function(){
      var t = b.getAttribute('data-copy');
      function done(){ b.textContent='已复制'; setTimeout(function(){ b.textContent='复制'; },1500); }
      if(navigator.clipboard && navigator.clipboard.writeText){ navigator.clipboard.writeText(t).then(done, function(){ window.prompt('复制：', t); }); }
      else { window.prompt('复制：', t); }
    });
  });
})();
</script>

<style>
.msteps{display:flex;align-items:flex-start;gap:0;background:var(--c-bg,#f7f8fa);border:1px solid var(--c-border,#e5e7eb);border-radius:10px;padding:14px}
.mstep{display:flex;flex-direction:column;align-items:center;gap:4px;flex:1;min-width:0}
.mstep-n{width:30px;height:30px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:14px;background:#fff;border:2px solid var(--c-border,#e5e7eb);color:var(--c-muted);transition:all .15s}
.mstep-t{font-size:13px;font-weight:600}
.mstep-d{font-size:11.5px;color:var(--c-muted)}
.mstep-active .mstep-n{border-color:var(--c-accent,#4f46e5);color:var(--c-accent,#4f46e5);box-shadow:0 0 0 4px rgba(79,70,229,.12)}
.mstep-done .mstep-n{background:var(--c-accent,#4f46e5);border-color:var(--c-accent,#4f46e5);color:#fff}
.mstep-line{flex:0 0 46px;height:2px;background:var(--c-border,#e5e7eb);margin:13px 4px 0}
.mstep-line-done{background:var(--c-accent,#4f46e5)}
.urow{display:flex;gap:8px;align-items:center;background:rgba(0,0,0,.04);border:1px solid var(--c-border,#e5e7eb);border-radius:8px;padding:8px 10px}
.urow code{flex:1;word-break:break-all;font-size:12.5px}
label{font-size:12.5px;color:var(--c-muted)}
</style>
