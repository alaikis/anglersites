<?php
/** @var array $site @var array $templates @var array $filters @var string $base */
$typeLabels = ['page' => '整页 page', 'section' => '区块 section', 'container' => '容器 container', 'widget' => '组件 widget'];
$statusLabels = ['draft' => '草稿', 'published' => '已发布'];
$libraryTypes = ['page', 'section', 'container', 'widget'];
$listUrl = $base . '/templates/library';
?>
<div class="page-head">
  <div>
    <h1>模板库</h1>
    <div class="sub">可复用模板（page / section / container / widget）。插入画布默认以 <code>template_ref</code> 链接，可分离展开；修改模板会同步到引用处。</div>
  </div>
  <div>
    <a class="btn" href="<?= Str::h($base . '/templates/transfer') ?>">导入 / 导出</a>
    <a class="btn btn-primary" href="<?= Str::h($listUrl . '/new') ?>">＋ 新建模板</a>
  </div>
</div>

<form class="card" method="get" action="<?= Str::h($listUrl) ?>" style="padding:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <input type="search" name="q" value="<?= Str::h((string) ($filters['q'] ?? '')) ?>" placeholder="搜索模板名称…" style="min-width:200px">
  <select name="type">
    <option value="">全部类型</option>
    <?php foreach ($libraryTypes as $t): ?>
      <option value="<?= Str::h($t) ?>" <?= ($filters['type'] ?? '') === $t ? 'selected' : '' ?>><?= Str::h($typeLabels[$t] ?? $t) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="status">
    <option value="">全部状态</option>
    <?php foreach ($statusLabels as $sv => $sl): ?>
      <option value="<?= Str::h($sv) ?>" <?= ($filters['status'] ?? '') === $sv ? 'selected' : '' ?>><?= Str::h($sl) ?></option>
    <?php endforeach; ?>
  </select>
  <button class="btn btn-sm" type="submit">筛选</button>
  <?php if (($filters['q'] ?? '') !== '' || ($filters['type'] ?? '') !== '' || ($filters['status'] ?? '') !== ''): ?>
    <a class="btn btn-sm btn-outline" href="<?= Str::h($listUrl) ?>">清空</a>
  <?php endif; ?>
  <span class="muted" style="margin-left:auto;font-size:12px">共 <?= count($templates) ?> 个模板</span>
</form>

<div class="card" style="margin-top:12px">
  <?php if ($templates === []): ?>
    <div style="padding:28px;text-align:center" class="muted">
      还没有模板。点击「新建模板」或选中画布节点后使用「存为模板」。
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr><th>名称</th><th>类型</th><th>状态</th><th>优先级</th><th>更新时间</th><th>操作</th></tr>
        </thead>
        <tbody>
          <?php foreach ($templates as $tpl): ?>
            <?php $tid = (string) $tpl['id']; ?>
            <tr>
              <td>
                <strong><?= Str::h((string) $tpl['name']) ?></strong>
                <div class="muted" style="font-size:11px"><?= Str::h($tid) ?></div>
              </td>
              <td><?= Str::h($typeLabels[(string) $tpl['type']] ?? (string) $tpl['type']) ?></td>
              <td><?= Views::orderBadge((string) $tpl['status']) ?></td>
              <td><?= (int) $tpl['priority'] ?></td>
              <td class="muted"><?= Str::h(Views::time((string) ($tpl['updated_at'] ?? ''))) ?></td>
              <td>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                  <a class="btn btn-sm btn-outline" href="<?= Str::h($listUrl . '/' . rawurlencode($tid) . '/edit') ?>">编辑</a>
                  <a class="btn btn-sm btn-outline" href="<?= Str::h($listUrl . '/' . rawurlencode($tid) . '/preview') ?>" target="_blank" rel="noopener">预览</a>
                  <form method="post" action="<?= Str::h($listUrl . '/' . rawurlencode($tid) . '/duplicate') ?>" style="display:inline">
                    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                    <button class="btn btn-sm btn-outline" type="submit">复制</button>
                  </form>
                  <form method="post" action="<?= Str::h($listUrl . '/' . rawurlencode($tid) . '/delete') ?>" style="display:inline" data-confirm="确认删除这个模板？">
                    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                    <button class="btn btn-sm btn-outline" type="submit" onclick="return confirm('确认删除这个模板？')">删除</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
