<?php
/** @var array $site */ /** @var array $collection */ /** @var ?array $entry */
/** @var array $values */ /** @var ?string $error */ /** @var bool $is_home */ /** @var array $types */
$base = '/admin/s/' . $site['slug'];
$isNew = $entry === null;
$listUrl = $base . '/entries?collection=' . rawurlencode((string) $collection['slug']);
$title = $isNew
    ? '新建内容'
    : '编辑 · ' . (string) ($entry['data']['title'] ?? ($entry['draft']['title'] ?? $entry['slug'] ?? $entry['id']));
$rev = $isNew ? 0 : (int) $entry['rev'];
?>
<div class="page-head">
  <div>
    <div class="muted" style="font-size:12px;margin-bottom:4px">
      <a href="<?= Str::h($listUrl) ?>">← 返回列表</a>
    </div>
    <h1><?= Str::h($title) ?></h1>
    <div class="sub">
      集合 <?= Str::h((string) $collection['name']) ?><?= $isNew ? '；保存后进入草稿，不会影响线上内容' : '；整页编辑，保存后回到本页' ?>
    </div>
  </div>
  <div class="row" style="gap:var(--s2)">
    <?php if (!$isNew): ?>
      <a class="btn btn-outline" href="<?= Str::h($base . '/entries/' . rawurlencode((string) $entry['id']) . '/blocks') ?>">页面编辑（块）</a>
    <?php endif; ?>
    <a class="btn" href="<?= Str::h($listUrl) ?>">返回列表</a>
  </div>
</div>

<div class="entry-edit">
  <div class="edit-main">
    <div class="card">
      <div class="card-head"><h2>正文</h2></div>
      <div class="card-pad">
        <?= Views::render('partial/entry_form', [
            'site' => $site,
            'collection' => $collection,
            'entry' => $entry,
            'values' => $values,
            'error' => $error,
            'partial' => false,
            'form_id' => 'entry-form',
            'inline_meta' => false,
            'is_home' => $is_home ?? false,
            'types' => $types ?? [],
        ]) ?>
      </div>
    </div>
  </div>

  <aside class="edit-side">
    <?php if ($isNew): ?>
      <div class="card">
        <div class="card-head"><h2>新建说明</h2></div>
        <div class="card-pad" style="font-size:13px">
          <p class="muted" style="margin:0">填好标题和正文后保存即可。需要先看效果，可以在列表页用「预览」抽屉快速过一遍。</p>
        </div>
      </div>
    <?php else: ?>
      <div class="card">
        <div class="card-head"><h2>状态</h2></div>
        <div class="card-pad" style="font-size:13px">
          <div class="row" style="justify-content:space-between">
            <span class="muted">发布状态</span>
            <span><?= Views::orderBadge((string) $entry['status']) ?><?= ($is_home ?? false) ? ' <span class="badge badge-success">首页</span>' : '' ?></span>
          </div>
          <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">条目 ID</span><span class="mono"><?= Str::h((string) $entry['id']) ?></span></div>
          <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">修订号</span><span class="mono"><?= $rev ?></span></div>
          <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">创建时间</span><span><?= Views::time((string) $entry['created_at']) ?></span></div>
          <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">最近更新</span><span><?= Views::time((string) $entry['updated_at']) ?></span></div>
        </div>
      </div>

      <details class="card" style="margin-top:var(--s5)">
        <summary class="card-head" style="cursor:pointer;list-style:none">
          <h2>字段结构</h2>
          <span class="muted" style="font-size:12.5px">展开编辑（改动立刻生效）</span>
        </summary>
        <div class="card-pad">
          <form id="entry-fields-form" method="post" action="<?= Str::h($base) ?>/collections/<?= Str::h((string) $collection['id']) ?>">
            <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
            <?= Views::render('partial/field_editor', ['rows' => $collection['fields'], 'types' => $types ?? []]) ?>
            <button class="btn btn-sm btn-primary" type="submit" style="margin-top:var(--s3)">保存字段结构</button>
          </form>
        </div>
      </details>
    <?php endif; ?>
  </aside>
</div>
