<?php
/** @var array $site @var ?array $collection @var array $collections @var array $list @var string $q @var array $variants @var array $souls @var ?string $home_id */
$base = '/admin/s/' . $site['slug'];
$variants = $variants ?? [];
$souls = $souls ?? [];
$home_id = $home_id ?? null;

$colSlug = (string) ($collection['slug'] ?? '');
$items = (array) ($list['items'] ?? []);
$total = (int) ($list['total'] ?? 0);
// WordPress 式命名：posts=文章、pages=页面，其余用集合名
$pageLabel = $colSlug === 'pages' ? '页面' : ($colSlug === 'posts' ? '文章' : (string) ($collection['name'] ?? '内容'));
$newLabel = '新建' . ($colSlug === 'pages' ? '页面' : '文章');

// 每条内容挂了几个版本 —— 列表里直接看出来，不用点进去数
$variantCount = [];
foreach ($variants as $v) {
    if (!empty($v['deleted_at'])) {
        continue;
    }
    $eid = (string) ($v['entry_id'] ?? '');
    if ($eid !== '') {
        $variantCount[$eid] = ($variantCount[$eid] ?? 0) + 1;
    }
}
?>
<div class="page-head">
  <div>
    <h1 style="margin:0 0 var(--s2)"><?= Str::h($pageLabel) ?></h1>
    <div class="sub">
      <?= Str::h((string) ($collection['name'] ?? '内容类型')) ?> · 共 <?= $total ?> 条 ·
      草稿和线上版本分开存，发布后才对外可见
    </div>
  </div>
  <div class="row" style="gap:var(--s2);flex-wrap:wrap">
    <a class="btn btn-sm" href="<?= Str::h($base) ?>/souls">受众条件组<?= $souls ? '（' . count($souls) . '）' : '' ?></a>
    <a class="btn btn-sm" href="<?= Str::h($base) ?>/responses">响应池</a>
    <a class="btn" href="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($colSlug) ?>&amp;partial=1"
       data-drawer="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($colSlug) ?>&amp;partial=1"
       data-title="快速新建">快速新建</a>
      <a class="btn btn-primary" href="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($colSlug) ?>"><?= Str::h($newLabel) ?></a>
  </div>
</div>

<div class="card" style="margin-top:var(--s4)">
  <div class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:center">
    <?php foreach ($collections as $c): ?>
      <a class="btn btn-sm <?= (string) $c['slug'] === $colSlug ? 'btn-primary' : '' ?>"
         href="<?= Str::h($base) ?>/entries?collection=<?= Str::h((string) $c['slug']) ?>"><?= Str::h((string) $c['name']) ?></a>
    <?php endforeach; ?>
    <form method="get" action="<?= Str::h($base) ?>/entries" class="row" style="gap:var(--s2);margin-left:auto">
      <input type="hidden" name="collection" value="<?= Str::h($colSlug) ?>">
      <input class="input" type="search" name="q" value="<?= Str::h($q) ?>" placeholder="全文搜索（标题 / 正文 / 路径 / 媒体名）" style="min-width:280px">
      <button class="btn btn-sm" type="submit">搜索</button>
    </form>
  </div>
</div>

<div class="card" style="margin-top:var(--s3)">
  <?php if (!$items): ?>
    <div class="empty">还没有<?= Str::h($pageLabel) ?>。点右上角「<?= Str::h($newLabel) ?>」开第一条。</div>
  <?php else: ?>
    <table style="width:100%">
      <thead>
        <tr>
          <th style="text-align:left"><?= Str::h($pageLabel) ?></th>
          <th style="text-align:left">状态</th>
          <th style="text-align:left">更新</th>
          <th style="text-align:right">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($items as $e):
          $data = json_decode((string) ($e['data_json'] ?? '{}'), true) ?: [];
          $title = (string) ($data['title'] ?? $e['slug']);
          $eid = (string) $e['id'];
          $isHome = $home_id !== null && (string) $home_id === $eid;
          $published = (string) ($e['status'] ?? '') === 'published';
          $pending = (string) ($e['draft_json'] ?? '') !== '' && (string) ($e['draft_json'] ?? '') !== (string) ($e['data_json'] ?? '');
          $vc = (int) ($variantCount[$eid] ?? 0);
      ?>
        <tr>
          <td>
            <strong><?= Str::h($title) ?></strong>
            <?php if ($isHome): ?><span class="badge badge-success">首页</span><?php endif; ?>
            <div class="mono muted" style="font-size:12px">/<?= Str::h((string) $e['slug']) ?></div>
          </td>
          <td>
            <?php if ($published): ?>
              <span class="badge badge-success">已发布</span>
            <?php else: ?>
              <span class="badge badge-warn">草稿</span>
            <?php endif; ?>
            <?php if ($pending): ?><span class="badge badge-warn">有未发布改动</span><?php endif; ?>
          </td>
          <td class="muted mono" style="font-size:12px"><?= Str::h((string) ($e['updated_at'] ?? '')) ?></td>
          <td style="text-align:right">
            <div class="row" style="gap:var(--s2);justify-content:flex-end;flex-wrap:wrap">
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>?partial=1"
                 data-drawer="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>?partial=1"
                 data-title="预览">预览</a>
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>" title="Elementor 式块编辑器">编辑</a>
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>?basic=1" title="标题 / 字段 / SEO">基础</a>
              <?php if ($published): ?>
                <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/unpublish">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                  <button class="btn btn-sm" type="submit">下线</button>
                </form>
              <?php else: ?>
                <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/publish">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                  <button class="btn btn-sm btn-primary" type="submit">发布</button>
                </form>
              <?php endif; ?>
              <?php if ($isHome): ?>
                <form method="post" action="<?= Str::h($base) ?>/home/clear">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                  <button class="btn btn-sm" type="submit">取消首页</button>
                </form>
              <?php else: ?>
                <form method="post" action="<?= Str::h($base) ?>/home">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="entry_id" value="<?= Str::h($eid) ?>">
                  <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                  <button class="btn btn-sm" type="submit">设首页</button>
                </form>
              <?php endif; ?>
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/variants"><?= $vc > 0 ? '版本 ' . $vc : '配版本' ?></a>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
