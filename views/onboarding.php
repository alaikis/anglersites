<?php
/** @var string $csrf */
/** @var string|null $back */
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>新建站点 · 渔夫建站</title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon-180.png">
<link rel="stylesheet" href="<?= Str::asset('/assets/app.css') ?>">
</head>
<body>
<div class="auth-wrap">
  <div class="auth-card">
    <div class="brand" style="margin-bottom:var(--s5)"><img src="/assets/brand/mark.svg" class="brand-logo" alt="渔夫建站" width="26" height="26"> 渔夫建站</div>
    <h1>给你的站点起个名字</h1>
    <p class="sub">一个账号可以管理多个站点，给新站点起个名字就能开始。</p>
    <?php if (!empty($err)): ?>
      <div class="alert alert-error"><?= Str::h((string) $err) ?></div>
    <?php endif; ?>
    <form method="post" action="/onboarding">
      <input type="hidden" name="_csrf" value="<?= Str::h((string) $csrf) ?>">
      <div class="field">
        <label for="site_name">站点名</label>
        <input type="text" id="site_name" name="site_name" placeholder="例如：北岸手冲咖啡" required autofocus>
        <div class="hint">会同时生成一个可用的站内地址，之后可以绑自己的域名。</div>
      </div>
      <button class="btn btn-primary" type="submit" style="width:100%;justify-content:center;padding:9px">创建站点</button>
    </form>
    <div class="auth-foot">
      <?php if (!empty($back)): ?>
        <a class="btn btn-ghost" href="<?= Str::h((string) $back) ?>" style="font-size:13px">← 返回后台</a>
      <?php endif; ?>
      <form method="post" action="/logout" style="display:inline">
        <input type="hidden" name="_csrf" value="<?= Str::h((string) $csrf) ?>">
        <button class="btn btn-ghost" type="submit" style="font-size:13px">退出登录</button>
      </form>
    </div>
  </div>
</div>
</body>
</html>
