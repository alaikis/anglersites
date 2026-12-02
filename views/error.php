<?php /** @var int $code */ /** @var string $message */ ?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= (int) $code ?> · <?= Str::h($message) ?></title>
<link rel="stylesheet" href="<?= Str::asset('/assets/app.css') ?>">
</head>
<body>
<div class="auth-wrap">
  <div class="auth-card" style="text-align:center">
    <div style="font-size:40px;font-weight:700;letter-spacing:-.03em;color:var(--c-primary)"><?= (int) $code ?></div>
    <h1 style="margin-top:var(--s2)"><?= Str::h($message) ?></h1>
    <p class="muted" style="font-size:13px;margin:var(--s3) 0 var(--s5)">页面不存在，或者你访问的站点还没有绑定到这个地址。</p>
    <a class="btn btn-primary" href="/admin">回到后台</a>
  </div>
</div>
</body>
</html>
