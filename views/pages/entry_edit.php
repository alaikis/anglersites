<?php
/** @var array $site */ /** @var array $collection */ /** @var ?array $entry */
/** @var array $values */ /** @var ?string $error */ /** @var bool $is_home */ /** @var array $types */
$base = '/admin/s/' . $site['slug'];
$isNew = $entry === null;
$listUrl = $base . '/entries?collection=' . rawurlencode((string) $collection['slug']);
$entryTitle = $isNew
    ? '新建文章'
    : '编辑 · ' . (string) ($entry['data']['title'] ?? ($entry['draft']['title'] ?? $entry['slug'] ?? $entry['id']));
$rev = $isNew ? 0 : (int) $entry['rev'];
$bodyValue = (isset($values['body']) && is_string($values['body'])) ? ltrim($values['body']) : '';
$hideBodyHtml = !$isNew && $bodyValue !== '' && str_starts_with($bodyValue, '<');
$variants = is_array($variants ?? null) ? $variants : ['total' => 0, 'items' => [], 'url' => '', 'direct' => ''];
?>
<div class="page-head" style="margin-bottom:var(--s3);align-items:center">
  <div class="row" style="gap:var(--s2);align-items:center">
    <a class="btn btn-sm" href="<?= Str::h($listUrl) ?>">← 返回列表</a>
    <span class="muted" style="font-size:12.5px">内容类型 <?= Str::h((string) $collection['name']) ?></span>
  </div>
  <div class="row" style="gap:var(--s2)">
    <?php if (!$isNew): ?>
      <a class="btn btn-sm btn-outline" href="<?= Str::h($base . '/entries/' . rawurlencode((string) $entry['id']) . '?blocks=1') ?>">← 返回块编辑</a>
    <?php endif; ?>
  </div>
</div>

<?php if (!$isNew && !empty($variants['total'])): ?>
<div class="card" style="margin-bottom:var(--s3)">
  <div class="card-head">
    <h2>分身 / 内容变体（<?= (int) $variants['total'] ?>）</h2>
    <div class="row" style="gap:8px">
      <a class="btn btn-sm btn-primary" href="<?= Str::h($base . '/entries/' . rawurlencode((string) $entry['id']) . '/variants/new') ?>">＋ 新建分身</a>
      <a class="btn btn-sm" href="<?= Str::h((string) $variants['url']) ?>">管理变体</a>
    </div>
  </div>
  <div class="card-pad" style="display:flex;gap:8px;flex-wrap:wrap">
    <div class="row" style="gap:8px;align-items:center;padding:6px 10px;border:1px solid var(--c-border);border-radius:8px">
      <span class="badge badge-success">本体</span>
      <span style="font-size:13px"><?= Str::h((string) ($entry['data']['title'] ?? $entry['slug'])) ?></span>
    </div>
    <?php foreach ($variants['items'] as $vv): $vid = (string) $vv['id']; $on = (string) $vv['status'] === 'active'; ?>
      <div class="row" style="gap:8px;align-items:center;padding:6px 10px;border:1px solid var(--c-border);border-radius:8px">
        <span class="badge badge-warn">分身</span>
        <span style="font-size:13px"><?= Str::h((string) $vv['name']) ?></span>
        <?php if ((string) $vv['soul'] !== ''): ?><span class="muted" style="font-size:12px">受众：<?= Str::h((string) $vv['soul']) ?></span><?php endif; ?>
        <?php if (!$on): ?><span class="badge badge-muted">停用</span><?php endif; ?>
        <a class="btn btn-sm btn-primary" href="<?= Str::h((string) $vv['edit']) ?>">切换 / 编辑</a>
        <a class="btn btn-sm" href="<?= Str::h($base . '/entries/' . rawurlencode((string) $entry['id']) . '?variant=' . rawurlencode($vid)) ?>">编辑器</a>
        <?php if ((string) $vv['preview'] !== ''): ?>
          <a class="btn btn-sm" target="_blank" rel="noopener" href="<?= Str::h((string) $vv['preview']) ?>">预览</a>
        <?php endif; ?>
        <form method="post" action="<?= Str::h($base) ?>/variants/<?= Str::h($vid) ?>/toggle" style="margin:0">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <button class="btn btn-sm" type="submit"><?= $on ? '停用' : '启用' ?></button>
        </form>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
<div class="entry-edit">
  <div class="edit-main">
    <?php if (!$isNew && $hideBodyHtml): ?>
      <div class="card" id="slot-editor-card">
        <div class="card-head"><h2>元素化编辑</h2><span class="muted" style="font-size:12.5px">自动提取可编辑元素 · 傻瓜改文案/链接/按钮/图片</span></div>
        <div class="card-pad" id="slot-editor" data-entry="<?= Str::h((string) $entry['id']) ?>" data-rev="<?= $rev ?>">
          <div class="slot-editor-hint">加载中…</div>
        </div>
      </div>
      <script>window.__SLOT_EDITOR = { siteSlug: <?= Str::h(json_encode($site['slug'])) ?>, entryId: <?= Str::h(json_encode((string) $entry['id'])) ?>, csrf: <?= Str::h(json_encode(Auth::csrf())) ?> };</script>
      <script src="<?= Str::h(Str::asset('/assets/slots.js')) ?>" defer></script>
    <?php endif; ?>

    <div class="card">
      <div class="card-head"><h2><?= $hideBodyHtml ? '基础信息' : '正文' ?></h2></div>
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
            'external_actions' => true,
            'hide_body_html' => $hideBodyHtml,
        ]) ?>
      </div>
    </div>
  </div>

  <aside class="edit-side">
    <div class="card" style="position:sticky;top:calc(var(--topbar-h) + 12px)">
      <div class="card-head"><h2>发布</h2></div>
      <div class="card-pad" style="font-size:13px">
        <div class="row" style="justify-content:space-between">
          <span class="muted">状态</span>
          <span><?= $isNew ? '<span class="badge">草稿</span>' : Views::orderBadge((string) $entry['status']) . (($is_home ?? false) ? ' <span class="badge badge-success">首页</span>' : '') ?></span>
        </div>
        <?php if (!$isNew): ?>
          <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">文章 ID</span><span class="mono" style="font-size:11px"><?= Str::h((string) $entry['id']) ?></span></div>
          <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">修订号</span><span class="mono"><?= $rev ?></span></div>
          <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">最近更新</span><span><?= Views::time((string) $entry['updated_at']) ?></span></div>
        <?php endif; ?>
        <div class="row" style="gap:8px;margin-top:var(--s3);flex-wrap:wrap">
          <button class="btn" type="submit" form="entry-form" name="publish_now" value="0">保存草稿</button>
          <button class="btn btn-primary" type="submit" form="entry-form" name="publish_now" value="1">保存并发布</button>
        </div>
        <div style="margin-top:8px"><a class="btn btn-sm" href="<?= Str::h($listUrl) ?>">返回列表</a></div>
      </div>
    </div>

    <?php if (!$isNew): ?>
      <details class="card" style="margin-top:var(--s5)">
        <summary class="card-head" style="cursor:pointer;list-style:none">
          <h2>字段结构</h2>
          <span class="muted" style="font-size:12.5px">展开编辑</span>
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
