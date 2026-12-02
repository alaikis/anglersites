<?php
/**
 * 主域名根路径 / 未绑定域名回落的产品落地页。
 * 只讲系统本身：是什么、能建什么站、已有能力、注册与登录入口。
 * 样式全部走 /assets/app.css，不引入任何外部 CDN 或网络字体。
 */
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>渔夫建站 · 自托管多站点建站系统</title>
<meta name="description" content="渔夫建站是一套自托管的多站点建站系统：一个账号管多个站点，每个站点绑定自己的域名，后台写内容，前台直接出页面。">
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon-180.png">
<link rel="stylesheet" href="<?= Str::asset('/assets/app.css') ?>">
</head>
<body class="landing">
<header class="landing-head">
  <div class="landing-wrap landing-bar">
    <div class="brand"><img src="/assets/brand/mark.svg" class="brand-logo" alt="渔夫建站" width="26" height="26"> 渔夫建站</div>
    <div class="row">
      <a class="btn" href="/login">登录</a>
      <a class="btn btn-primary" href="/register">注册</a>
    </div>
  </div>
</header>

<main class="landing-wrap landing-main">
  <section class="landing-hero">
    <h1>自己想写的内容，放在自己的服务器上</h1>
    <p class="lede">渔夫建站是一套自托管的多站点建站系统。一个账号可以管多个站点，每个站点绑定自己的域名；在后台写内容、传图片，前台就按域名直接出页面。</p>
    <p class="lede muted">前后台跑在同一个 PHP 进程里，没有插件市场，也不从外部 CDN 拉样式和字体——断网的内网环境照样能用。</p>
    <div class="row landing-actions">
      <a class="btn btn-primary" href="/register">注册并创建站点</a>
      <a class="btn" href="/login">已有账号，登录</a>
    </div>
  </section>

  <section class="landing-grid" aria-label="能建什么类型的站">
    <div class="card card-pad">
      <h3>企业 / 团队展示站</h3>
      <p class="muted">首页加几个独立页面（关于、服务、联系方式），再配一组动态，适合放公司或团队的对外介绍。</p>
    </div>
    <div class="card card-pad">
      <h3>个人博客 / 专栏</h3>
      <p class="muted">文章按时间倒序，支持摘要、封面与发布时间；写完先存草稿，确认后再发布。</p>
    </div>
    <div class="card card-pad">
      <h3>作品集</h3>
      <p class="muted">图片放媒体库，按项目或系列分篇；图片走站点自己的地址直出，不借第三方图床。</p>
    </div>
    <div class="card card-pad">
      <h3>活动 / 资料页</h3>
      <p class="muted">一两页把一件事说清楚：时间、地点、参与方式，不必为了一个页面搭一整套框架。</p>
    </div>
  </section>

  <section class="card card-pad landing-about">
    <h2>系统里已经有的</h2>
    <ul class="landing-list">
      <li><b>多站点与独立域名</b>：一个账号可建多个站点，站点绑定域名后按 Host 直接命中，域名归属可校验。</li>
      <li><b>内容集合与独立页面</b>：文章、页面各有自己的字段，草稿与发布分开，后台可预览未发布内容。</li>
      <li><b>媒体库</b>：大文件支持分片上传，前台按站点域名读取，不依赖第三方存储的公开链接。</li>
      <li><b>访问概览</b>：看每日 PV / UV，爬虫流量已剔除。</li>
      <li><b>审计日志</b>：后台关键操作留痕，出问题能回查。</li>
      <li><b>升级与回滚</b>：版本更新前自动备份代码，升级失败可回滚，不动站点数据。</li>
    </ul>
  </section>

  <section class="landing-cta">
    <h2>开始用</h2>
    <p class="muted">注册只要邮箱、密码和一个站点名，登录后直接进后台；站点绑好域名之后，访客打开域名看到的就是你的站。</p>
    <div class="row landing-actions">
      <a class="btn btn-primary" href="/register">注册并创建站点</a>
      <a class="btn" href="/login">登录</a>
    </div>
  </section>
</main>

<footer class="landing-foot">
  <div class="landing-wrap">渔夫建站 · 自托管多站点建站系统</div>
</footer>
</body>
</html>
