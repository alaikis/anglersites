<?php
/** @var array $site */ /** @var array $sites */ /** @var array $user */
/** @var string $active */ /** @var string $page */ /** @var array $pageData */ /** @var array $flash */
/**
 * 渚ц竟鏍忓鑸細缃《姒傝 + 4 涓笟鍔″垎缁勶紝鏁版嵁缁熶竴鏀惧湪 views/_nav.php銆? * 姣忛」 icon 瀵瑰簲 views/_icons.php 涓殑 symbol id锛坕-<icon>锛夈€? * 鍒嗙粍瑙勫垯锛氬唴瀹?= 鏁版嵁鐢熶骇锛涜繍钀?= 杩愯鏃惰〃鐜帮紱澶栬 = 鍛堢幇灞傦紱绯荤粺 = 閰嶇疆涓庡紑鍙戞帴鍏ャ€? */
require __DIR__ . '/_nav.php';

$host = Sites::primaryHost($site['id']);
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= Str::h($title ?: '鍚庡彴') ?> 路 <?= Str::h($site['name']) ?></title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon-180.png">
<link rel="stylesheet" href="<?= Str::asset('/assets/app.css') ?>">
</head>
<body class="side-collapsed">
<?php require __DIR__ . '/_icons.php'; ?>
<header class="topbar">
  <div class="row" style="gap:var(--s3)">
    <button class="side-toggle" type="button" id="side-toggle" aria-label="鏀惰捣鎴栧睍寮€渚ц竟鏍? aria-controls="sidebar" aria-expanded="true" title="鏀惰捣/灞曞紑渚ц竟鏍?>鈮?/button>
    <div class="brand"><img src="/assets/brand/mark.svg" class="brand-logo" alt="娓斿か寤虹珯" width="26" height="26"> 娓斿か寤虹珯</div>
    <details class="site-switch">
      <summary>
        <span class="dot" style="color:var(--c-success)"></span>
        <?= Str::h($site['name']) ?>
        <span style="color:var(--c-muted);font-weight:400">鈻?/span>
      </summary>
      <div class="site-menu">
        <div class="side-title" style="padding:var(--s2) 10px">鍒囨崲绔欑偣</div>
        <?php foreach ($sites as $s): ?>
          <a class="<?= $s['id'] === $site['id'] ? 'cur' : '' ?>" href="/admin/s/<?= Str::h($s['slug']) ?>">
            <?= Str::h($s['name']) ?><?= $s['id'] === $site['id'] ? ' 路 褰撳墠' : '' ?>
          </a>
        <?php endforeach; ?>
        <div class="divider"></div>
        <a href="/onboarding">锛?鏂板缓绔欑偣</a>
      </div>
    </details>
  </div>
  <div class="row" style="gap:var(--s3)">
    <?php if ($host): ?>
      <a class="btn btn-sm" href="https://<?= Str::h($host) ?>" target="_blank" rel="noopener">鏌ョ湅绔欑偣 鈫?/a>
    <?php endif; ?>
    <span class="muted" style="font-size:12.5px"><?= Str::h($user['email']) ?></span>
    <form method="post" action="/logout" style="margin:0">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <button class="btn btn-sm" type="submit">閫€鍑?/button>
    </form>
  </div>
</header>

<div class="shell">
<?php require __DIR__ . '/_sidebar.php'; ?>
  <div class="side-backdrop" id="side-backdrop"></div>

  <main class="main">
    <?php if (!empty($flash['ok'])): ?><div class="alert alert-ok"><?= Str::h($flash['ok']) ?></div><?php endif; ?>
    <?php if (!empty($flash['err'])): ?><div class="alert alert-error"><?= Str::h($flash['err']) ?></div><?php endif; ?>
    <?php
    // 姣忛〉涓€鍙ャ€岃繖椤佃兘鍋氫粈涔?/ 涓嬩竴姝ョ偣浠€涔堛€嶏紝鏁版嵁鍦?views/_hints.php
    $hint = require __DIR__ . '/_hints.php';
    ?>
    <?php if (!empty($hint['what'])): ?>
      <div class="page-hint">
        <span class="page-hint-what"><?= Str::h($hint['what']) ?></span>
        <?php if (!empty($hint['next'])): ?>
          <span class="page-hint-next">
            <?php foreach ($hint['next'] as $i => $nx): ?>
              <?= $i > 0 ? ' 路 ' : '' ?><a href="<?= Str::h($base . (string) $nx['path']) ?>"><?= Str::h((string) $nx['label']) ?> 鈫?/a>
            <?php endforeach; ?>
          </span>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?= Views::render($page, $pageData) ?>
  </main>
</div>

<div class="drawer-backdrop" id="backdrop"></div>
<div class="drawer" id="drawer">
  <div class="drawer-head">
    <h2 id="drawer-title">缂栬緫</h2>
    <button class="btn btn-sm" type="button" onclick="AnglerSites.closeDrawer()">鍏抽棴</button>
  </div>
  <div class="drawer-body" id="drawer-body"></div>
  <div class="save-bar" id="drawer-bar" style="display:none">
    <span class="meta" id="drawer-meta"></span>
    <button class="btn btn-primary" type="submit" form="drawer-form">淇濆瓨</button>
  </div>
</div>
<script src="<?= Str::asset('/assets/admin.js') ?>"></script>
</body>
</html>
