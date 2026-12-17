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
// 广告跟踪酝置（坌愝门控）；总开关关闭时 _ads_head/_consent 直接 return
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
<link rel="stylesheet" href="<?= Str::asset('/assets/app.v2.css') ?>">
<?php if ($theme_css !== ''): ?>
<style id="theme-css"><?= $theme_css /* 已由 Templates::css 净�?*/ ?></style>
<?php endif; ?>
<?php require __DIR__ . '/_ads_head.php'; ?>
</head>
<body data-site-id="<?= Str::h((string) ($site['id'] ?? '')) ?>">
<?php
  $__siteName = (string) ($site['name'] ?? '');
  $__logoSvg = '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="48" viewBox="0 0 120 48"><defs><linearGradient id="vg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ff6f61"/><stop offset="1" stop-color="#0f6f5c"/></linearGradient></defs><text x="60" y="34" text-anchor="middle" font-family="Trebuchet MS,Segoe UI,-apple-system,BlinkMacSystemFont,PingFang SC,Microsoft YaHei,sans-serif" font-size="30" font-weight="800" letter-spacing="-1" fill="url(#vg)">vintedl</text></svg>';
  $__langs = array_filter(array_map('strval', $langs ?? []));
  $__cur = (string) ($lang ?? '');
  $__path = (string) ($path ?? '');
?>
<header class="vh">
  <div class="vh-inner">
    <a href="/" class="vh-brand">
      <img src="data:image/svg+xml;utf8,<?= rawurlencode($__logoSvg) ?>" alt="<?= Str::h($__siteName) ?>" class="vh-logo">
    </a>
    <nav class="vh-nav">
      <?php foreach ($menu as $m): ?>
        <a href="<?= Str::h((string) $m['href']) ?>" class="vh-link"><?= Str::h((string) $m['label']) ?></a>
      <?php endforeach; ?>
      <?php if (count($__langs) >= 2): ?>
        <div class="vh-lang">
          <svg class="vh-globe" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
          <select data-lang-switch="<?= Str::h($__path) ?>" aria-label="Language">
            <option value="" <?= ($__cur === '' || $__cur === null) ? 'selected' : '' ?>>Auto</option>
            <?php foreach ($__langs as $__l): ?>
              <option value="<?= Str::h($__l) ?>" <?= $__cur === $__l ? 'selected' : '' ?>><?= Str::h((string) $__l) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      <?php endif; ?>
    </nav>
  </div>
</header>
<script>
(function(){
  var h = document.querySelector('.vh');
  if (h) {
    var onScroll = function(){ if(window.scrollY > 8) h.classList.add('scrolled'); else h.classList.remove('scrolled'); };
    onScroll();
    window.addEventListener('scroll', onScroll, {passive:true});
  }
  var s = document.querySelector('select[data-lang-switch]');
  if (!s) return;
  s.addEventListener('change', function () {
    var v = this.value;
    var base = this.getAttribute('data-lang-switch') || '/';
    var target = v ? '/' + v + base : base;
    document.cookie = 'lang_pref=' + (v || '') + ';path=/;max-age=31536000';
    location.href = target;
  });
})();
</script>

<main class="site-body<?= !empty($body_full) ? ' site-body--full' : '' ?>">
<?php if (($theme_body ?? '') !== ''): ?>
<?= $theme_body ?>
<?php else: ?>
<div class="site-card">
<?php if ($view === 'post' && $entry): ?>
  <article>
    <div class="post-meta"><?= Views::time((string) ($entry['published_at'] ?? $entry['updated_at'])) ?></div>
    <h1 class="article-title"><?= Str::h((string) ($entry['data']['title'] ?? $entry['slug'] ?? '')) ?></h1>
    <div class="prose"><?= Render::entryBody($entry, null, false) ?></div>
  </article>
  <div style="margin-top:var(--s6)"><a href="/" style="font-size:13.5px">�?返回列表</a></div>

<?php elseif ($view === 'page' && $entry): ?>
  <article>
    <h1 class="article-title"><?= Str::h((string) ($entry['data']['title'] ?? '')) ?></h1>
    <div class="prose"><?= Render::entryBody($entry, null, false) ?></div>
  </article>

<?php else: ?>
  <?php if ($heroTitle !== ''): ?>
    <div class="site-hero"><h1><?= Str::h($heroTitle) ?></h1></div>
  <?php endif; ?>
  <?php if (!$posts): ?>
    <div class="empty">
      <h3><?= Str::h((string) $site['name']) ?></h3>
      <p>站点已绝跑起来了，但还没有坑布内容�?br>进坎坰写第一篇试试�?/p>
      <a class="btn btn-primary" href="/admin">进入坎坰</a>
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

<footer class="app-footer">
  <div class="wrap app-footer-inner">
    <div class="app-footer-brand">
      <a href="/" class="brand"><img src="data:image/svg+xml;utf8,<?= rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="120" height="48" viewBox="0 0 120 48"><defs><linearGradient id="vg2" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ff6f61"/><stop offset="1" stop-color="#0f6f5c"/></linearGradient></defs><text x="60" y="34" text-anchor="middle" font-family="Trebuchet MS,Segoe UI,-apple-system,BlinkMacSystemFont,PingFang SC,Microsoft YaHei,sans-serif" font-size="30" font-weight="800" letter-spacing="-1" fill="url(#vg2)">vintedl</text></svg>') ?>" alt="vintedl" class="brand-logo"></a>
      <p class="app-footer-tag">The fashion marketplace app · pre-loved, loved again</p>
    </div>
    <div class="app-footer-cols">
      <div class="app-footer-col">
        <h4>Official</h4>
        <a href="https://vintedl.live/">vintedl.live</a>
      </div>
      <div class="app-footer-col">
        <h4>Support</h4>
        <a href="mailto:support@vintedl.com">Contact us</a>
        <?php
          // 坈规页脚链接：隝秝政�?/ 朝务条款（settings 正文优先；未酝置时按已坑布的 pages 条目回蝽�?
          $__cp = \Settings::all((string) $site['id']);
          $__showPrivacy = trim((string) ($__cp['privacy_page'] ?? '')) !== '';
          $__showTerms = trim((string) ($__cp['terms_page'] ?? '')) !== '';
          $__showCookie = trim((string) ($__cp['cookie_page'] ?? '')) !== '';
          if (!$__showPrivacy || !$__showTerms || !$__showCookie):
            $__col = \Db::one("SELECT id FROM collections WHERE site_id = ? AND slug = 'pages' AND deleted_at IS NULL", [(string) $site['id']]);
            if ($__col !== null):
              foreach (['privacy' => &$__showPrivacy, 'terms' => &$__showTerms, 'cookies' => &$__showCookie] as $__slug => &$__flag):
                if (!$__flag):
                  $__e = \Db::one('SELECT id FROM entries WHERE site_id = ? AND collection_id = ? AND slug = ? AND status = ? AND deleted_at IS NULL', [(string) $site['id'], (string) $__col['id'], $__slug, 'published']);
                  $__flag = $__e !== null;
                endif;
              endforeach;
            endif;
          endif;
        ?>
        <?php if ($__showPrivacy): ?><a href="/privacy">Privacy</a><?php endif; ?>
        <?php if ($__showTerms): ?><a href="/terms">Terms</a><?php endif; ?>
        <?php if ($__showCookie): ?><a href="/cookies">Cookie</a><?php endif; ?>
      </div>
    </div>
    <div class="app-footer-bottom">
      <span>© <?= Str::h(date('Y')) ?> vintedl. All rights reserved.</span>
    </div>
  </div>
</footer>
<?php require __DIR__ . '/_consent.php'; ?>
</body>
</html>
