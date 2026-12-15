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
<header class="site-header app-header">
  <div class="wrap app-header-inner">
    <a href="/" class="brand" aria-label="<?= Str::h((string) $site['name']) ?>">
      <?php $__name = (string) ($site['name'] ?? ''); $__initial = mb_strlen($__name) > 0 ? mb_substr($__name, 0, 1) : 'V'; ?>
      <img src="data:image/svg+xml;utf8,<?= urlencode('<svg xmlns="http://www.w3.org/2000/svg" width="46" height="46" viewBox="0 0 46 46"><defs><linearGradient id="vg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ff6f61"/><stop offset="1" stop-color="#0f6f5c"/></linearGradient></defs><rect width="46" height="46" rx="13" fill="url(#vg)"/><circle cx="23" cy="23" r="15" fill="none" stroke="#fff" stroke-width="2.4" opacity=".85"/><path d="M16.5 29.5c3.2.4 5.6-1.6 6.4-4.1.5-1.6-.2-3.3.9-3.9 2.2-.4 1.1-1.4 1.7-2.5 1.5-1.5-.2-2.6-1.3-2.8-2.7-.3-2.2 1.6-4 4-4.4M22.6 17.4c-4.6 0-8.3 3.7-8.3 8.3 0 4.6 3.7 8.3 8.3 8.3s8.3-3.7 8.3-8.3c0-4.6-3.7-8.3-8.3-8.3z" fill="#fff"/></svg>') ?>" alt="<?= Str::h($__initial) ?>" class="brand-logo">
      <span class="brand-name"><?= Str::h($__name) ?></span>
    </a>
    <nav class="app-nav">
      <?php foreach ($menu as $m): ?>
        <a href="<?= Str::h((string) $m['href']) ?>"><?= Str::h((string) $m['label']) ?></a>
      <?php endforeach; ?>
      <?php
        // 多语言切换器：站点注册了 ≥2 语言时显示。浏览器自动识别已由 Accept-Language 完成，
        // 这里提供人工下拉；选项走 /{lang}/{path} 前缀路由（写 lang_pref cookie 后跳转）。
        $__langs = array_filter(array_map('strval', $langs ?? []));
        $__cur = (string) ($lang ?? '');
        $__path = (string) ($path ?? '');
        if (count($__langs) >= 2):
        ?>
        <div class="lang-switch">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
          <select data-lang-switch="<?= Str::h($__path) ?>" aria-label="Language">
            <option value="" <?= ($__cur === '' || $__cur === null) ? 'selected' : '' ?>>自动识别 / Auto</option>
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

<footer class="app-footer">
  <div class="wrap app-footer-inner">
    <div class="app-footer-brand">
      <a href="/" class="brand"><img src="data:image/svg+xml;utf8,<?= urlencode('<svg xmlns="http://www.w3.org/2000/svg" width="46" height="46" viewBox="0 0 46 46"><defs><linearGradient id="vg2" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ff6f61"/><stop offset="1" stop-color="#0f6f5c"/></linearGradient></defs><rect width="46" height="46" rx="13" fill="url(#vg2)"/><circle cx="23" cy="23" r="15" fill="none" stroke="#fff" stroke-width="2.4" opacity=".85"/><path d="M16.5 29.5c3.2.4 5.6-1.6 6.4-4.1.5-1.6-.2-3.3.9-3.9 2.2-.4 1.1-1.4 1.7-2.5 1.5-1.5-.2-2.6-1.3-2.8-2.7-.3-2.2 1.6-4 4-4.4M22.6 17.4c-4.6 0-8.3 3.7-8.3 8.3 0 4.6 3.7 8.3 8.3 8.3s8.3-3.7 8.3-8.3c0-4.6-3.7-8.3-8.3-8.3z" fill="#fff"/></svg>') ?>" alt="v" class="brand-logo"><span class="brand-name"><?= Str::h((string) $site['name']) ?></span></a>
      <p class="app-footer-tag"><?= Str::h($footerText !== '' ? $footerText : ((string) $site['name']) . ' · 由 渔夫建站 驱动') ?></p>
    </div>
    <div class="app-footer-cols">
      <div class="app-footer-col">
        <h4>公式 / Official</h4>
        <a href="https://www.mercari.com/">mercari.com</a>
        <a href="https://jp.mercari.com/">jp.mercari.com</a>
      </div>
      <div class="app-footer-col">
        <h4>サポート / Support</h4>
        <a href="mailto:support@meicaier.com">お問い合わせ / Contact</a>
        <?php
          // 合规页脚链接：隐私政策 / 服务条款（settings 正文优先；未配置时按已发布的 pages 条目回落）
          $__cp = \Settings::all((string) $site['id']);
          $__showPrivacy = trim((string) ($__cp['privacy_page'] ?? '')) !== '';
          $__showTerms = trim((string) ($__cp['terms_page'] ?? '')) !== '';
          if (!$__showPrivacy || !$__showTerms):
            $__col = \Db::one("SELECT id FROM collections WHERE site_id = ? AND slug = 'pages' AND deleted_at IS NULL", [(string) $site['id']]);
            if ($__col !== null):
              foreach (['privacy' => &$__showPrivacy, 'terms' => &$__showTerms] as $__slug => &$__flag):
                if (!$__flag):
                  $__e = \Db::one('SELECT id FROM entries WHERE site_id = ? AND collection_id = ? AND slug = ? AND status = ? AND deleted_at IS NULL', [(string) $site['id'], (string) $__col['id'], $__slug, 'published']);
                  $__flag = $__e !== null;
                endif;
              endforeach;
            endif;
          endif;
        ?>
        <?php if ($__showPrivacy): ?><a href="/privacy">プライバシーポリシー / Privacy</a><?php endif; ?>
        <?php if ($__showTerms): ?><a href="/terms">利用規約 / Terms</a><?php endif; ?>
      </div>
    </div>
    <div class="app-footer-bottom">
      <span>© <?= Str::h((string) (isset($seo['jsonld']['datePublished']) ? date('Y') : date('Y'))) ?> Meicaier. All rights reserved.</span>
      <span class="app-footer-made">由 渔夫建站 提供技术支持</span>
    </div>
  </div>
</footer>
<?php require __DIR__ . '/_consent.php'; ?>
</body>
</html>
