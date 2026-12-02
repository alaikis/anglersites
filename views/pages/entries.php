<?php
/** @var array $site */ /** @var array $collection */ /** @var array $collections */ /** @var array $list */ /** @var string $q */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>内容条目 · <?= Str::h($collection['name']) ?></h1>
    <div class="sub">共 <?= (int) $list['total'] ?> 条；草稿与线上版本分开存储。</div>
  </div>
  <div class="row">
    <a class="btn" href="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($collection['slug']) ?>&amp;partial=1"
       data-drawer="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($collection['slug']) ?>&amp;partial=1"
       data-title="快速新建">快速新建</a>
    <a class="btn btn-primary" href="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($collection['slug']) ?>">新建内容</a>
  </div>
</div>

<div class="row" style="margin-bottom:var(--s4);gap:var(--s2);flex-wrap:wrap">
  <?php foreach ($collections as $c): ?>
    <a class="btn btn-sm <?= $c['slug'] === $collection['slug'] ? 'btn-primary' : '' ?>"
       href="<?= Str::h($base) ?>/entries?collection=<?= Str::h($c['slug']) ?>"><?= Str::h($c['name']) ?></a>
  <?php endforeach; ?>
  <form method="get" action="<?= Str::h($base) ?>/entries" class="row" style="margin-left:auto;gap:var(--s2)">
    <input type="hidden" name="collection" value="<?= Str::h($collection['slug']) ?>">
    <input type="text" name="q" value="<?= Str::h($q) ?>" placeholder="搜索标题 / 路径" style="width:220px">
    <button class="btn btn-sm" type="submit">搜索</button>
  </form>
</div>

<div class="card">
  <?php if (!$list['items']): ?>
    <div class="empty">
      <h3>还没有内容</h3>
      <p>点右上角「新建内容」写下第一条。</p>
    </div>
  <?php else: ?>
    <table>
      <thead>
      <tr><th>标题</th><th style="width:110px">状态</th><th style="width:150px">更新时间</th><th style="width:180px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($list['items'] as $e): ?>
        <?php $t = $e['data']['title'] ?? ($e['draft']['title'] ?? $e['slug'] ?? $e['id']); ?>
        <tr>
          <td>
            <a href="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>">
              <?= Str::h((string) $t) ?>
            </a>
            <div class="muted mono" style="font-size:11.5px"><?= Str::h((string) ($e['slug'] ?? '')) ?></div>
          </td>
          <td><?= Views::orderBadge((string) $e['status']) ?><?= (int) $e['has_draft'] === 1 && $e['status'] === 'published' ? ' <span class="badge badge-warn">有草稿</span>' : '' ?><?= ($home_id ?? null) === (string) $e['id'] ? ' <span class="badge badge-success">首页</span>' : '' ?></td>
          <td class="muted"><?= Views::time((string) $e['updated_at']) ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>"
                 data-drawer="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>?partial=1"
                 data-title="<?= Str::h((string) $t) ?>">预览</a>
              <?php if ((string) $e['status'] === 'published'): ?>
                <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>/unpublish" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm" type="submit">下线</button>
                </form>
              <?php else: ?>
                <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>/publish" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm btn-primary" type="submit">发布</button>
                </form>
              <?php endif; ?>
              <?php if (($home_id ?? null) === (string) $e['id']): ?>
                <form method="post" action="<?= Str::h($base) ?>/home/clear" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="back" value="<?= Str::h($base . '/entries?collection=' . $collection['slug']) ?>">
                  <button class="btn btn-sm" type="submit">取消首页</button>
                </form>
              <?php elseif ((string) $e['status'] === 'published'): ?>
                <form method="post" action="<?= Str::h($base) ?>/home" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="entry_id" value="<?= Str::h($e['id']) ?>">
                  <input type="hidden" name="back" value="<?= Str::h($base . '/entries?collection=' . $collection['slug']) ?>">
                  <button class="btn btn-sm" type="submit">设为首页</button>
                </form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
