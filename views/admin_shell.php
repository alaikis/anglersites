<?php
/** @var array $site */ /** @var array $sites */ /** @var array $user */
/** @var string $active */ /** @var string $page */ /** @var array $pageData */ /** @var array $flash */
/**
 * 侧边栏导航：置顶概览 + 4 个业务分组，数据统一放在 views/_nav.php。
 * 每项 icon 对应 views/_icons.php 中的 symbol id（i-<icon>）。
 * 分组规则：内容 = 数据生产；运营 = 运行时表现；外观 = 呈现层；系统 = 配置与开发接入。
 */
require __DIR__ . '/_nav.php';

$host = Sites::primaryHost($site['id']);
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= Str::h($title ?: '后台') ?> · <?= Str::h($site['name']) ?></title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon-180.png">
<link rel="stylesheet" href="<?= Str::asset('/assets/app.css') ?>">
</head>
<?php if (!empty($immersive)): ?>
<body class="el-immersive">
<?= Views::render($page, $pageData) ?>
</body>
</html>
<?php return; ?>
<?php endif; ?>
<body class="side-collapsed">
<?php require __DIR__ . '/_icons.php'; ?>
<header class="topbar">
  <div class="row" style="gap:var(--s3)">
    <button class="side-toggle" type="button" id="side-toggle" aria-label="收起或展开侧边栏" aria-controls="sidebar" aria-expanded="true" title="收起/展开侧边栏">≡</button>
    <div class="brand"><img src="/assets/brand/mark.svg" class="brand-logo" alt="渔夫建站" width="26" height="26"><span class="brand-text"> 渔夫建站</span></div>
    <details class="site-switch">
      <summary>
        <span class="dot" style="color:var(--c-success)"></span>
        <?= Str::h($site['name']) ?>
        <span style="color:var(--c-muted);font-weight:400">▾</span>
      </summary>
      <div class="site-menu">
        <div class="side-title" style="padding:var(--s2) 10px">切换站点</div>
        <?php foreach ($sites as $s): ?>
          <a class="<?= $s['id'] === $site['id'] ? 'cur' : '' ?>" href="/admin/s/<?= Str::h($s['slug']) ?>">
            <?= Str::h($s['name']) ?><?= $s['id'] === $site['id'] ? ' · 当前' : '' ?>
          </a>
        <?php endforeach; ?>
        <div class="divider"></div>
        <a href="/onboarding">＋ 新建站点</a>
      </div>
    </details>
  </div>
  <div class="row" style="gap:var(--s3)">
    <?php if ($host): ?>
      <a class="btn btn-sm" href="https://<?= Str::h($host) ?>" target="_blank" rel="noopener">查看站点 ↗</a>
    <?php endif; ?>
    <span class="muted" style="font-size:12.5px"><?= Str::h($user['email']) ?></span>
    <form method="post" action="/logout" style="margin:0">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <button class="btn btn-sm" type="submit">退出</button>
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
    // 每页一句「这页能做什么 / 下一步点什么」，数据在 views/_hints.php
    $hint = require __DIR__ . '/_hints.php';
    ?>
    <?php if (!empty($hint['what'])): ?>
      <div class="page-hint">
        <span class="page-hint-what"><?= Str::h($hint['what']) ?></span>
        <?php if (!empty($hint['next'])): ?>
          <span class="page-hint-next">
            <?php foreach ($hint['next'] as $i => $nx): ?>
              <?= $i > 0 ? ' · ' : '' ?><a href="<?= Str::h($base . (string) $nx['path']) ?>"><?= Str::h((string) $nx['label']) ?> →</a>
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
    <h2 id="drawer-title">编辑</h2>
    <button class="btn btn-sm" type="button" onclick="AnglerSites.closeDrawer()">关闭</button>
  </div>
  <div class="drawer-body" id="drawer-body"></div>
  <div class="save-bar" id="drawer-bar" style="display:none">
    <span class="meta" id="drawer-meta"></span>
    <button class="btn btn-primary" type="submit" form="drawer-form">保存</button>
  </div>
</div>
<script src="<?= Str::asset('/assets/admin.js') ?>"></script>
</body>
</html>
