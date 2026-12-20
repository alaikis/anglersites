<?php
/** @var array $site @var array $status @var bool $ready @var string $redirect @var string $env_block */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>Meta 应用配置向导（部署方用）</h1>
    <div class="sub">小白建站后想让广告自动统计，需要在 Meta 建一次开发者应用 + 把配置交给服务器。照着做一遍，之后就不用再管。</div>
  </div>
  <div class="row" style="gap:8px;flex-wrap:wrap">
    <a class="btn" href="<?= Str::h($base) ?>/ads/meta">← 返回 Meta 状态页</a>
  </div>
</div>

<?php if ($ready): ?>
  <div class="alert alert-ok" style="margin-bottom:var(--s4)">
    ✅ 服务器已配置好 Meta 应用凭据。若还没授权广告账户，点下面的「一键接入」即可，配置步骤可跳过。
  </div>
<?php else: ?>
  <div class="alert alert-warn" style="margin-bottom:var(--s4)">
    ⚠️ 服务器尚未配置 Meta 应用凭据（.env 缺 META_APP_ID / META_APP_SECRET）。按下面 4 步做一次，配好后一键接入就亮了。
  </div>
<?php endif; ?>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>第 1 步 · 在 Meta 建一个应用（唯一要人工的点）</h2></div>
  <div class="card-pad">
    <ol style="line-height:1.9;font-size:13.5px">
      <li>打开 <a href="https://developers.facebook.com" target="_blank" rel="noopener">developers.facebook.com</a> → 登录 → 点「创建应用」。</li>
      <li>类型选 <b>其他 / Other</b>（或 业务 / Business），填个名字，下一步。</li>
      <li>进入应用 → 左侧「设置 → 基本信息」，复制 <b>App ID</b> 和 <b>App Secret</b>（App Secret 要点「显示」）。</li>
      <li>左侧「Facebook 登录 → 设置」，在「有效 OAuth 重定向 URI」填下面这一行并保存：
        <div class="env-block" style="margin:8px 0">
          <code>https://你的后台域名/admin/ads/meta/oauth/callback</code>
        </div>
      </li>
      <li>「用户角色 / 应用测试员」里把自己加进去——这样高级权限 ads_management 在你自己的广告账户就能直接用，<b>不用</b>等 Meta 平台审批。</li>
    </ol>
    <p class="muted" style="font-size:12.5px">为什么是"应用"？Meta 的一键授权需要一个应用来发起登录流程，这是 Meta 平台规则，所有做 Meta 接入的系统都要这一步。配好后，终端用户全程只点"授权"，碰不到这些。</p>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>第 2 步 · 把配置交给服务器（可一键复制）</h2></div>
  <div class="card-pad">
    <p style="font-size:13px">复制下面这块，交给部署方写进服务器的 <code>.env</code>（App ID / App Secret 填你第 1 步复制到的值）：</p>
    <div class="env-block" style="position:relative">
      <pre style="white-space:pre-wrap;word-break:break-all;margin:0;font-size:12.5px"><code id="env-block"><?= Str::h($env_block) ?></code></pre>
      <button type="button" class="btn btn-sm" style="position:absolute;top:8px;right:8px" onclick="copyEnvBlock(this)">复制</button>
    </div>
    <p class="muted" style="font-size:12.5px">回调地址这行我已经按当前部署算好了，直接照抄即可。多个站点共用这一个应用即可，不用每个站各配一套。</p>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>第 3 步 · 一键接入广告账户</h2></div>
  <div class="card-pad">
    <p style="font-size:13px">服务器配好 .env 后，进「Meta 状态页」点<b>一键接入 Meta 广告</b> → 用你的 Facebook 授权 → 系统自动发现你的 Pixel / 广告账户 → 自动开启客户端像素 + 服务端 CAPI 双通道转化上报。</p>
    <a class="btn btn-primary" href="<?= Str::h($base) ?>/ads/meta">去 Meta 状态页接入 →</a>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>之后会发生什么</h2></div>
  <div class="card-pad">
    <ul style="line-height:1.9;font-size:13.5px">
      <li>授权拿到的令牌约 60 天有效，<b>系统不自动续</b>；快到期 / 过期时后台首页和「Meta 状态页」会提醒你重新接入。</li>
      <li>多个广告账户 / Pixel 可并存，逐个"一键接入"即可叠加，转化按 event_id 去重不重复计费。</li>
      <li>想关掉某个账户，在「Meta 状态页」停用它，或直接断开。</li>
    </ul>
  </div>
</div>

<script>
function copyEnvBlock(btn) {
  var code = document.getElementById('env-block');
  var txt = code ? code.textContent : '';
  function done() { if (btn) { btn.textContent = '已复制'; setTimeout(function () { btn.textContent = '复制'; }, 1500); } }
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(txt).then(done, function () { window.prompt('手动复制：', txt); });
  } else { window.prompt('手动复制：', txt); }
}
</script>

<style>
.env-block{background:var(--c-bg,#f5f6f8);border:1px solid var(--c-border,#e5e7eb);border-radius:8px;padding:10px 12px}
.env-block pre{background:none;border:none;padding:0}
</style>
