<?php
/**
 * 合规页面：隐私政策 / 服务条款（settings.privacy_page / terms_page，portableText）。
 * @var array $site @var string $title @var string $body @var bool $noindex @var string $path
 */
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= Str::h($title) ?> - <?= Str::h((string) $site['name']) ?></title>
<?php if ($noindex): ?><meta name="robots" content="noindex"><?php endif; ?>
<style>
  body{font:15px/1.8 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC",sans-serif;margin:0;background:#f6f7f9;color:#1a1d21}
  .wrap{max-width:760px;margin:0 auto;padding:40px 20px}
  h1{font-size:24px;margin:0 0 16px}
  .content{background:#fff;border:1px solid #e6e8eb;border-radius:12px;padding:28px 32px}
  .content p{margin:0 0 14px}
  .content h2{font-size:18px;margin:24px 0 8px}
  .content ul,.content ol{margin:0 0 14px;padding-left:22px}
  .foot{margin-top:32px;text-align:center;color:#9ca3af;font-size:12.5px}
  .foot a{color:#2563eb;text-decoration:none}
</style>
</head>
<body>
<div class="wrap">
  <h1><?= Str::h($title) ?></h1>
  <div class="content"><?= $body ?></div>
  <p class="foot"><?= Str::h((string) $site['name']) ?> · <a href="/privacy">隐私政策</a> · <a href="/terms">服务条款</a></p>
</div>
</body>
</html>
