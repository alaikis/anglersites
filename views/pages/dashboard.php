<?php
/** @var array $site */ /** @var array $stats */ /** @var array $recent */
/** @var array $usage */ /** @var array $domains */ /** @var array $topPaths */ /** @var array $setup */
?>
<div class="page-head">
  <div>
    <h1><?= Str::h($site['name']) ?></h1>
    <div class="sub">站点标识 <span class="mono"><?= Str::h($site['slug']) ?></span> · 状态 <?= Str::h($site['status']) ?></div>
  </div>
  <div class="row">
    <a class="btn" href="/admin/s/<?= Str::h($site['slug']) ?>/entries">写一篇</a>
    <a class="btn btn-primary" href="/admin/s/<?= Str::h($site['slug']) ?>/media">上传媒体</a>
  </div>
</div>

<?php if (!empty($setup) && (int) $setup['done'] < (int) $setup['total']): ?>
  <?php $nextStep = null; foreach ($setup['steps'] as $st) { if (!$st['done']) { $nextStep = $st; break; } } ?>
  <div class="page-hint" style="margin-bottom:var(--s3)">
    <span class="page-hint-what">开通进度 <b><?= (int) $setup['done'] ?>/<?= (int) $setup['total'] ?></b>：还差「<?= Str::h((string) ($nextStep['title'] ?? '')) ?>」就能对外用了。</span>
    <span class="page-hint-next">
      <?php if ($nextStep): ?>
        <a href="<?= Str::h('/admin/s/' . $site['slug'] . (string) $nextStep['cta']['path']) ?>"><?= Str::h((string) $nextStep['cta']['label']) ?> →</a> ·
      <?php endif; ?>
      <a href="/admin/s/<?= Str::h($site['slug']) ?>/setup">看完整四步 →</a>
    </span>
  </div>
<?php endif; ?>

<div class="stat-grid" style="margin-bottom:var(--s5)">
  <div class="stat">
    <div class="k">已发布内容</div>
    <div class="v"><?= (int) $stats['published'] ?></div>
    <div class="d">共 <?= (int) $stats['entries'] ?> 篇，含草稿</div>
  </div>
  <div class="stat">
    <div class="k">待发布草稿</div>
    <div class="v"><?= (int) $stats['drafts'] ?></div>
    <div class="d">草稿不影响线上</div>
  </div>
  <div class="stat">
    <div class="k">今日访问</div>
    <div class="v"><?= (int) $stats['pv_today'] ?></div>
    <div class="d">UV <?= (int) $stats['uv_today'] ?> · 已剔除爬虫</div>
  </div>
  <div class="stat">
    <div class="k">媒体占用</div>
    <div class="v"><?= Views::bytes((int) $usage['used_bytes']) ?></div>
    <div class="d">配额 <?= Views::bytes((int) $usage['quota_bytes']) ?> · <?= $usage['percent'] ?>%</div>
  </div>
</div>

<div class="grid-2">
  <div class="card">
    <div class="card-head"><h2>最近更新</h2><a class="btn btn-sm" href="/admin/s/<?= Str::h($site['slug']) ?>/entries">全部</a></div>
    <?php if (!$recent): ?>
      <div class="empty"><h3>还没有内容</h3><p>建一个集合，然后写第一篇。</p></div>
    <?php else: ?>
      <table>
        <thead><tr><th>标题</th><th>状态</th><th>更新时间</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $r): ?>
          <tr>
            <td>
              <a href="/admin/s/<?= Str::h($site['slug']) ?>/entries/<?= Str::h($r['id']) ?>"
                 data-drawer="/admin/s/<?= Str::h($site['slug']) ?>/entries/<?= Str::h($r['id']) ?>"
                 data-title="编辑内容"><?= Str::h($r['data']['title'] ?? $r['draft']['title'] ?? $r['slug']) ?></a>
            </td>
            <td><?= Views::orderBadge($r['status']) ?></td>
            <td class="muted"><?= Views::time($r['updated_at']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head"><h2>域名</h2><a class="btn btn-sm" href="/admin/s/<?= Str::h($site['slug']) ?>/domains">管理</a></div>
    <?php if (!$domains): ?>
      <div class="empty">
        <h3>尚未绑定域名</h3>
        <p>先绑一个域名，前台才有对外地址。</p>
        <a class="btn btn-primary btn-sm" href="/admin/s/<?= Str::h($site['slug']) ?>/domains">绑定域名</a>
      </div>
    <?php else: ?>
      <table>
        <thead><tr><th>域名</th><th>角色</th><th>解析</th></tr></thead>
        <tbody>
        <?php foreach ($domains as $d): ?>
          <tr>
            <td class="mono"><?= Str::h($d['hostname']) ?><?= (int) $d['is_primary'] === 1 ? ' <span class="badge badge-success">主域</span>' : '' ?></td>
            <td class="muted"><?= Str::h($d['role']) ?></td>
            <td><?= $d['cf_status'] === 'active' ? '<span class="badge badge-success"><span class="dot"></span>已生效</span>' : '<span class="badge badge-warn"><span class="dot"></span>待生效</span>' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</div>

<?php if ($topPaths): ?>
<div class="card" style="margin-top:var(--s4)">
  <div class="card-head"><h2>近 7 天热门页面</h2></div>
  <table>
    <thead><tr><th>路径</th><th style="width:120px">PV</th><th style="width:120px">UV</th></tr></thead>
    <tbody>
    <?php foreach ($topPaths as $p): ?>
      <tr><td class="mono"><?= Str::h($p['path']) ?></td><td><?= (int) $p['pv'] ?></td><td><?= (int) $p['uv'] ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
