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
<style>
/* 仪表盘 Meta 快速接入警示面板 */
.meta-warn{display:flex;gap:10px;align-items:flex-start;padding:12px 14px;border-radius:8px;border:1px solid var(--c-border,#e5e7eb);font-size:13px}
.meta-warn .meta-warn-title{font-weight:600;margin-bottom:2px}
.meta-warn-reason{color:var(--c-muted,#6b7280);margin-bottom:8px}
.meta-warn-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.meta-warn-err{background:#fdeaea;border-color:#f6c9c9}
.meta-warn-warn{background:#fdf4e7;border-color:#f3dcb6}
.meta-warn-ok{background:#e9f7ef;border-color:#c6e9d3}
.meta-warn-dismiss{background:none;border:none;color:var(--c-muted,#6b7280);font-size:12px;cursor:pointer;text-decoration:underline}
.meta-warn-dismiss:hover{color:var(--c-text,#222)}
.meta-warn-help{font-size:12.5px;color:var(--c-muted,#6b7280)}
.meta-warn-help ol{margin:8px 0 0 16px;padding:0}
.meta-warn-help summary{cursor:pointer;font-weight:600;color:var(--c-text,#222)}
.meta-warn-help code{background:rgba(0,0,0,.05);padding:1px 4px;border-radius:3px}
</style>
<script>
/* 首屏前恢复侧栏展开偏好，避免先折叠再展开的闪烁 */
(function(){try{
  if(localStorage.getItem('anglersites.sidebar')==='open'){document.documentElement.classList.add('side-pref-open');}
}catch(e){}})();
</script>
</head>
<?php if (!empty($immersive)): ?>
<body class="el-immersive">
<?= Views::render($page, $pageData) ?>
</body>
</html>
<?php return; ?>
<?php endif; ?>
<body class="side-collapsed">
<script>if(document.documentElement.classList.contains('side-pref-open')){document.body.classList.remove('side-collapsed');}</script>
<?php require __DIR__ . '/_icons.php'; ?>
<header class="topbar">
  <div class="row" style="gap:var(--s3)">
    <button class="side-toggle" type="button" id="side-toggle" aria-label="收起或展开侧边栏" aria-controls="sidebar" aria-expanded="false" title="收起/展开侧边栏">≡</button>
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
<script>
/* 首屏前恢复分组折叠状态（按站点命名空间，兼容旧 key），避免先展开再收起 */
(function(){try{
  var el=document.getElementById('sidebar');
  var site=(el&&el.getAttribute('data-site'))||'';
  var gs=document.querySelectorAll('.sidebar .nav-group');
  for(var i=0;i<gs.length;i++){
    var g=gs[i],k=g.getAttribute('data-group')||'';
    var v=localStorage.getItem('anglersites.nav.'+(site?site+'.':'')+k);
    if(v===null){v=localStorage.getItem('anglersites.nav.'+k);}
    if(v==='collapsed'&&!g.querySelector('.nav-item.active')){
      g.classList.add('collapsed');
      var h=g.querySelector('.nav-group-head');if(h){h.setAttribute('aria-expanded','false');}
    }
  }
}catch(e){}})();
</script>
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
