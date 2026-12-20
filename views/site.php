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
// ??????????????????? _ads_head/_consent ?? return
$ads = Ads::config((string) $site['id']);
$__siteName = (string) ($site['name'] ?? '');
$__initial = mb_strlen($__siteName) > 0 ? mb_strtoupper(mb_substr($__siteName, 0, 1)) : '·';
?>
<!doctype html>
<html lang="<?= Str::h((string) ($seo['html_lang'] ?? $seo['locale'] ?? 'zh-CN')) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<script>
(function () {
  try {
    var had = document.cookie.indexOf('client_tz=') !== -1;
    var tz = (window.Intl && Intl.DateTimeFormat) ? (Intl.DateTimeFormat().resolvedOptions().timeZone || '') : '';
    var off = -new Date().getTimezoneOffset();
    var wd = navigator.webdriver ? '1' : '0';
    var touch = (navigator.maxTouchPoints > 0 || 'ontouchstart' in window) ? '1' : '0';
    var coarse = (window.matchMedia && matchMedia('(pointer: coarse)').matches) ? '1' : '0';
    var uaMobile = (navigator.userAgentData && typeof navigator.userAgentData.mobile === 'boolean')
      ? (navigator.userAgentData.mobile ? '1' : '0')
      : ((/Mobi|Android/i.test(navigator.userAgent || '')) ? '1' : '0');
    var platform = navigator.platform || '';
    var ul = (navigator.languages && navigator.languages.length) ? navigator.languages[0] : (navigator.language || '');
    var loc = (window.Intl && Intl.DateTimeFormat) ? (Intl.DateTimeFormat().resolvedOptions().locale || '') : '';
    var sw = (window.screen && screen.width) ? screen.width : 0;
    var sh = (window.screen && screen.height) ? screen.height : 0;
    function setc(k, v) {
      document.cookie = k + '=' + encodeURIComponent(String(v)) + ';path=/;max-age=31536000;SameSite=Lax';
    }
    setc('client_tz', tz);
    setc('client_tz_offset', off);
    setc('client_wd', wd);
    setc('client_touch', touch);
    setc('client_coarse', coarse);
    setc('client_ua_mobile', uaMobile);
    setc('client_platform', platform);
    setc('client_lang', ul);
    setc('client_locale', loc);
    setc('client_screen', sw + 'x' + sh);
    if (!had && (location.search !== '' || location.hash !== '')) {
      location.replace(location.pathname + location.search + location.hash);
    }
  } catch (e) {}
})();
</script>
<title><?= Str::h((string) ($seo['title'] ?? $site['name'])) ?></title>
<?php if (!empty($seo['description'])): ?>
<meta name="description" content="<?= Str::h((string) ($seo['description'])) ?>">
<?php endif; ?>
<?php if (!empty($seo['canonical'])): ?>
<link rel="canonical" href="<?= Str::h((string) ($seo['canonical'])) ?>">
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
<meta property="og:description" content="<?= Str::h((string) ($seo['og_description'])) ?>">
<?php endif; ?>
<meta property="og:type" content="<?= Str::h((string) ($seo['og_type'] ?? ($view === 'post' ? 'article' : 'website'))) ?>">
<?php if (!empty($seo['og_url'])): ?>
<meta property="og:url" content="<?= Str::h((string) ($seo['og_url'])) ?>">
<?php endif; ?>
<?php if (!empty($seo['og_image'])): ?>
<meta property="og:image" content="<?= Str::h((string) ($seo['og_image'])) ?>">
<?php endif; ?>
<meta name="twitter:card" content="<?= Str::h((string) ($seo['twitter_card'] ?? 'summary')) ?>">
<?php if (!empty($seo['twitter_site'])): ?>
<meta name="twitter:site" content="<?= Str::h((string) ($seo['twitter_site'])) ?>">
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
<style id="theme-css"><?= $theme_css /* ?? Templates::css ?? */ ?></style>
<?php endif; ?>
<?php require __DIR__ . '/_ads_head.php'; ?>
</head>
<body data-site-id="<?= Str::h((string) ($site['id'] ?? '')) ?>">
<?php if (!empty($header_html)): ?>
<?= $header_html ?>
<?php else: ?>
<?php
  $__langs = array_filter(array_map('strval', $langs ?? []));
  $__cur = (string) ($lang ?? '');
  $__path = (string) ($path ?? '');
?>
<header class="site-header">
  <div class="site-header-inner">
    <a href="/" class="brand site-brand" aria-label="<?= Str::h($__siteName) ?>">
      <span class="brand-mark"><?= Str::h($__initial) ?></span>
      <span class="brand-name"><?= Str::h($__siteName) ?></span>
    </a>
    <nav class="site-nav">
      <?php foreach ($menu as $m): ?>
        <a href="<?= Str::h((string) $m['href']) ?>" class="site-link"><?= Str::h((string) $m['label']) ?></a>
      <?php endforeach; ?>
      <?php if (count($__langs) >= 2): ?>
        <div class="site-lang">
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
<?php endif; ?>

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
  <div style="margin-top:var(--s6)"><a href="/" style="font-size:13.5px">? ????</a></div>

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
      <p>??????????????????<br>??????????</p>
      <a class="btn btn-primary" href="/admin">????</a>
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
          <div class="post-meta"><?= Views::time((string) ($p['published_at'] ?? '')) ?></div>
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

<?php if (!empty($footer_html)): ?>
<?= $footer_html ?>
<?php else: ?>
<?php
  // ??????????????????????? pages ????
  $__cp = Settings::all((string) $site['id']);
  $__showPrivacy = trim((string) ($__cp['privacy_page'] ?? '')) !== '';
  $__showTerms = trim((string) ($__cp['terms_page'] ?? '')) !== '';
  $__showCookie = trim((string) ($__cp['cookie_page'] ?? '')) !== '';
  if (!$__showPrivacy || !$__showTerms || !$__showCookie):
    $__col = Db::one("SELECT id FROM collections WHERE site_id = ? AND slug = 'pages' AND deleted_at IS NULL", [(string) $site['id']]);
    if ($__col !== null):
      foreach (['privacy' => &$__showPrivacy, 'terms' => &$__showTerms, 'cookies' => &$__showCookie] as $__slug => &$__flag):
        if (!$__flag):
          $__e = Db::one('SELECT id FROM entries WHERE site_id = ? AND collection_id = ? AND slug = ? AND status = ? AND deleted_at IS NULL', [(string) $site['id'], (string) $__col['id'], $__slug, 'published']);
          $__flag = $__e !== null;
        endif;
      endforeach;
    endif;
  endif;
?>
<footer class="site-footer">
  <div class="site-footer-inner">
    <div class="site-footer-brand">
      <a href="/" class="brand site-brand">
        <span class="brand-mark"><?= Str::h($__initial) ?></span>
        <span class="brand-name"><?= Str::h($__siteName) ?></span>
      </a>
      <?php if ($footerText !== ''): ?>
        <p class="site-footer-tag"><?= Str::h($footerText) ?></p>
      <?php endif; ?>
    </div>
    <?php if ($__showPrivacy || $__showTerms || $__showCookie): ?>
    <div class="site-footer-links">
      <?php if ($__showPrivacy): ?><a href="/privacy">Privacy</a><?php endif; ?>
      <?php if ($__showTerms): ?><a href="/terms">Terms</a><?php endif; ?>
      <?php if ($__showCookie): ?><a href="/cookies">Cookie</a><?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="site-footer-bottom">
      <span>© <?= Str::h(date('Y')) ?> <?= Str::h($__siteName) ?></span>
    </div>
  </div>
</footer>
<?php endif; ?>
<?php require __DIR__ . '/_consent.php'; ?>
<?php
// ???????????heat_tracking_enabled=1??? PII????????/?? id/??/?????
$__heatOn = trim((string) (($__cp ?? Settings::all((string) $site['id']))['heat_tracking_enabled'] ?? '1')) !== '0';
if ($__heatOn):
?>
<script>
(function () {
  var cfg = {
    path: <?= json_encode((string) ($path ?? '/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    entrySlug: <?= json_encode((string) ($entry['slug'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    designId: '<?= Str::h((string) ($entry['id'] ?? '')) ?><?= (string) ($view ?? '') !== '' ? '-' . Str::h((string) $view) : '' ?>',
    device: ''
  };
  window.__HEAT = cfg;
  var s = document.createElement('script');
  s.async = true; s.src = '<?= Str::h(Str::asset('/assets/heat.js')) ?>';
  document.head.appendChild(s);
})();
</script>
<?php endif; ?>
</body>
</html>
