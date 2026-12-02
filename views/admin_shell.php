<?php
/** @var array $site */ /** @var array $sites */ /** @var array $user */
/** @var string $active */ /** @var string $page */ /** @var array $pageData */ /** @var array $flash */
$nav = [
    ['key' => 'dashboard',   'label' => '仪表盘', 'href' => '/admin/s/' . $site['slug']],
    ['key' => 'collections', 'label' => '内容模型', 'href' => '/admin/s/' . $site['slug'] . '/collections'],
    ['key' => 'entries',     'label' => '内容条目', 'href' => '/admin/s/' . $site['slug'] . '/entries'],
    ['key' => 'media',       'label' => '媒体库', 'href' => '/admin/s/' . $site['slug'] . '/media'],
    ['key' => 'responses',   'label' => '动态响应', 'href' => '/admin/s/' . $site['slug'] . '/responses'],
    ['key' => 'taxonomy',    'label' => '分类标签', 'href' => '/admin/s/' . $site['slug'] . '/taxonomy'],
    ['key' => 'routes',      'label' => '短链路由', 'href' => '/admin/s/' . $site['slug'] . '/routes'],
    ['key' => 'templates',   'label' => '模板外观', 'href' => '/admin/s/' . $site['slug'] . '/templates'],
    ['key' => 'analytics',   'label' => '访问统计', 'href' => '/admin/s/' . $site['slug'] . '/analytics'],
    ['key' => 'domains',     'label' => '域名', 'href' => '/admin/s/' . $site['slug'] . '/domains'],
    ['key' => 'settings',    'label' => '设置与令牌', 'href' => '/admin/s/' . $site['slug'] . '/settings'],
    ['key' => 'docs',        'label' => '使用文档', 'href' => '/admin/s/' . $site['slug'] . '/docs'],
];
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
<body>
<header class="topbar">
  <div class="row" style="gap:var(--s4)">
    <div class="brand"><img src="/assets/brand/mark.svg" class="brand-logo" alt="渔夫建站" width="26" height="26"> 渔夫建站</div>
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
  <aside class="sidebar">
    <div class="side-title">站点</div>
    <?php foreach ($nav as $n): ?>
      <a class="nav-item <?= $active === $n['key'] ? 'active' : '' ?>" href="<?= Str::h($n['href']) ?>"><?= Str::h($n['label']) ?></a>
    <?php endforeach; ?>
    <div style="flex:1"></div>
    <div class="side-title">开发</div>
    <a class="nav-item" href="/admin/s/<?= Str::h($site['slug']) ?>/settings#tokens">API 令牌</a>
    <a class="nav-item" href="/mcp" target="_blank" rel="noopener">MCP 端点</a>
  </aside>

  <main class="main">
    <?php if (!empty($flash['ok'])): ?><div class="alert alert-ok"><?= Str::h($flash['ok']) ?></div><?php endif; ?>
    <?php if (!empty($flash['err'])): ?><div class="alert alert-error"><?= Str::h($flash['err']) ?></div><?php endif; ?>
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
