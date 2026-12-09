<?php
/** @var array $site */ /** @var string $view */ /** @var array $posts */ /** @var ?array $entry */
/** @var array $seo */ /** @var array $menu */
$seo = $seo ?? [];
$menu = $menu ?? [];
$theme = $theme ?? ['tokens' => Templates::defaults()];
$theme_css = $theme_css ?? '';
$tokens = $theme['tokens'] ?? Templates::defaults();
$heroTitle = (string) ($tokens['hero_title'] ?? '');
$footerText = (string) ($tokens['footer_text'] ?? '');
// 广告跟踪配置（同意门控）；总开关关闭时 _ads_head/_consent 直接 return
$ads = Ads::config((string) $site['id']);
?>
<!doctype html>
<html lang="<?= Str::h((string) ($seo['html_lang'] ?? $seo['locale'] ?? 'zh-CN')) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= Str::h((string) ($seo['title'] ?? $site['name'])) ?></title>
<?php if (!empty($seo['description'])): ?>
<meta name="description" content="<?= Str::h((string) $seo['description']) ?>">
<?php endif; ?>
<?php if (!empty($seo['canonical'])): ?>
<link rel="canonical" href="<?= Str::h((string) $seo['canonical']) ?>">
<?php endif; ?>
<?php if (!empty($seo['hreflang'])): ?>
    <?php foreach ((array) $seo['hreflang'] as $hl): ?>
        <?php if (!empty($hl['xDefault'])): ?>
            <link rel="alternate" hreflang="x-default" href="<?= Str::h((string) $hl['href']) ?>">
        <?php else: ?>
            <link rel="alternate" hreflang="<?= Str::h((string) $hl['lang']) ?>" href="<?= Str::h((string) $hl['href']) ?>">
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>
<?php if (isset($seo['indexable']) && $seo['indexable'] === false): ?>
<meta name="robots" content="noindex,nofollow">
<?php endif; ?>
<meta property="og:site_name" content="<?= Str::h((string) $site['name']) ?>">
<meta property="og:title" content="<?= Str::h((string) ($seo['title'] ?? $site['name'])) ?>">
<?php if (!empty($seo['og_description'])): ?>
<meta property="og:description" content="<?= Str::h((string) $seo['og_description']) ?>">
<?php endif; ?>
<meta property="og:type" content="<?= Str::h((string) ($seo['og_type'] ?? ($view === 'post' ? 'article' : 'website'))) ?>">
<?php if (!empty($seo['og_url'])): ?>
<meta property="og:url" content="<?= Str::h((string) $seo['og_url']) ?>">
<?php endif; ?>
<?php if (!empty($seo['og_image'])): ?>
<meta property="og:image" content="<?= Str::h((string) $seo['og_image']) ?>">
<?php endif; ?>
<meta name="twitter:card" content="<?= Str::h((string) ($seo['twitter_card'] ?? 'summary')) ?>">
<?php if (!empty($seo['twitter_site'])): ?>
<meta name="twitter:site" content="<?= Str::h((string) $seo['twitter_site']) ?>">
<?php endif; ?>
<meta name="twitter:title" content="<?= Str::h((string) ($seo['twitter_title'] ?? ($seo['title'] ?? $site['name']))) ?>">
<?php if (!empty($seo['twitter_description'])): ?>
<meta name="twitter:description" content="<?= Str::h((string) $seo['twitter_description']) ?>">
<?php endif; ?>
<?php if (!empty($seo['twitter_image'])): ?>
<meta name="twitter:image" content="<?= Str::h((string) $seo['twitter_image']) ?>">
<?php endif; ?>
<?php if (!empty($seo['jsonld'])): ?>
<script type="application/ld+json"><?= json_encode($seo['jsonld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>
<link rel="stylesheet" href="<?= Str::asset('/assets/app.css') ?>">
<?php if ($theme_css !== ''): ?>
<style id="theme-css"><?= $theme_css /* 已由 Templates::css 净化 */ ?></style>
<?php endif; ?>
<?php require __DIR__ . '/_ads_head.php'; ?>
</head>
<body data-site-id="<?= Str::h((string) ($site['id'] ?? '')) ?>">
<header class="site-header">
  <div class="wrap">
    <a href="/" class="brand" style="color:inherit"><span class="brand-mark"><?= Str::h(mb_substr((string) $site['name'], 0, 1)) ?></span> <?= Str::h((string) $site['name']) ?></a>
    <nav class="row" style="gap:var(--s4);font-size:13.5px">
      <?php foreach ($menu as $m): ?>
        <a href="<?= Str::h((string) $m['href']) ?>"><?= Str::h((string) $m['label']) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
</header>

<main class="site-body">
<?php if (($theme_body ?? '') !== ''): ?>
<?= $theme_body ?>
<?php else: ?>
<div class="site-card">
<?php if ($view === 'post' && $entry): ?>
  <article>
    <div class="post-meta"><?= Views::time((string) ($entry['published_at'] ?? $entry['updated_at'])) ?></div>
    <h1 class="article-title"><?= Str::h((string) ($entry['data']['title'] ?? $entry['slug'] ?? '')) ?></h1>
    <div class="prose"><?= Render::entryBody($entry) ?></div>
  </article>
  <div style="margin-top:var(--s6)"><a href="/" style="font-size:13.5px">← 返回列表</a></div>

<?php elseif ($view === 'page' && $entry): ?>
  <article>
    <h1 class="article-title"><?= Str::h((string) ($entry['data']['title'] ?? '')) ?></h1>
    <div class="prose"><?= Render::entryBody($entry) ?></div>
  </article>

<?php else: ?>
  <?php if ($heroTitle !== ''): ?>
    <div class="site-hero"><h1><?= Str::h($heroTitle) ?></h1></div>
  <?php endif; ?>
  <?php if (!$posts): ?>
    <div class="empty">
      <h3><?= Str::h((string) $site['name']) ?></h3>
      <p>站点已经跑起来了，但还没有发布内容。<br>进后台写第一篇试试。</p>
      <a class="btn btn-primary" href="/admin">进入后台</a>
    </div>
  <?php else: ?>
    <div class="post-list">
      <?php foreach ($posts as $p): ?>
        <?php
          $title = (string) ($p['data']['title'] ?? $p['slug'] ?? '');
          $href = '/' . ($p['collection_slug'] === 'pages' ? 'p/' : 'post/') . rawurlencode((string) ($p['data']['slug'] ?? $p['slug'] ?? ''));
          $excerpt = Render::excerpt($p['data']['body'] ?? '', 120);
        ?>
        <div class="post-item">
          <div class="post-meta"><?= Views::time((string) ($p['published_at'] ?? $p['updated_at'])) ?></div>
          <h2><a href="<?= Str::h($href) ?>" style="color:inherit"><?= Str::h($title) ?></a></h2>
          <?php if ($excerpt !== ''): ?><p><?= Str::h($excerpt) ?></p><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php endif; ?>
</main>

<footer style="border-top:1px solid var(--c-border);margin-top:var(--s7);padding:var(--s5) 0;text-align:center;font-size:12.5px;color:var(--c-muted)">
  <?php if ($footerText !== ''): ?><?= Str::h($footerText) ?><?php else: ?><?= Str::h((string) $site['name']) ?> · 由 渔夫建站 驱动<?php endif; ?>
  <?php
  // 合规页脚链接：隐私政策 / 服务条款（settings 有正文才显示）
  $__cp = \Settings::all((string) $site['id']);
  $__showPrivacy = trim((string) ($__cp['privacy_page'] ?? '')) !== '';
  $__showTerms = trim((string) ($__cp['terms_page'] ?? '')) !== '';
  if ($__showPrivacy || $__showTerms):
  ?>
  <span style="display:block;margin-top:6px">
    <?php if ($__showPrivacy): ?><a href="/privacy" style="color:inherit;text-decoration:none">隐私政策</a><?php endif; ?>
    <?php if ($__showPrivacy && $__showTerms): ?> · <?php endif; ?>
    <?php if ($__showTerms): ?><a href="/terms" style="color:inherit;text-decoration:none">服务条款</a><?php endif; ?>
  </span>
  <?php endif; ?>
</footer>
<?php require __DIR__ . '/_consent.php'; ?>
</body>
</html>
