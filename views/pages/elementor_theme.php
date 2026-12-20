<?php
/** @var array $site @var array $templates @var array $filters @var string $base */
$themeTypes = [
    'header' => 'Header 页头',
    'footer' => 'Footer 页脚',
    'single' => 'Single 文章页',
    'archive' => 'Archive 归档页',
    'page' => 'Page 页面',
    '404' => '404 页面',
];
$statusLabels = ['draft' => '草稿', 'published' => '已发布'];
$listUrl = $base . '/templates/theme';
$filterType = (string) ($filters['type'] ?? '');
$grouped = [];
foreach ($templates as $tpl) {
    $grouped[(string) $tpl['type']][] = $tpl;
}
?>
<div class="page-head">
  <div>
    <h1>主题模板</h1>
    <div class="sub">主题部件模板（header / footer / single / archive / page / 404）：按显示条件与优先级命中并替换前台对应部件，未命中回退旧渲染。</div>
  </div>
  <div>
    <a class="btn" href="<?= Str::h($base . '/templates/transfer') ?>">导入 / 导出</a>
    <a class="btn btn-primary" href="<?= Str::h($listUrl . '/new') ?>">＋ 新建主题模板</a>
  </div>
</div>

<form class="card" method="get" action="<?= Str::h($listUrl) ?>" style="padding:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <input type="search" name="q" value="<?= Str::h((string) ($filters['q'] ?? '')) ?>" placeholder="搜索模板名称…" style="min-width:200px">
  <select name="type">
    <option value="">全部部件类型</option>
    <?php foreach ($themeTypes as $t => $label): ?>
      <option value="<?= Str::h($t) ?>" <?= $filterType === $t ? 'selected' : '' ?>><?= Str::h($label) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="status">
    <option value="">全部状态</option>
    <?php foreach ($statusLabels as $sv => $sl): ?>
      <option value="<?= Str::h($sv) ?>" <?= ($filters['status'] ?? '') === $sv ? 'selected' : '' ?>><?= Str::h($sl) ?></option>
    <?php endforeach; ?>
  </select>
  <button class="btn btn-sm" type="submit">筛选</button>
  <?php if (($filters['q'] ?? '') !== '' || $filterType !== '' || ($filters['status'] ?? '') !== ''): ?>
    <a class="btn btn-sm btn-outline" href="<?= Str::h($listUrl) ?>">清空</a>
  <?php endif; ?>
  <span class="muted" style="margin-left:auto;font-size:12px">共 <?= count($templates) ?> 个主题模板</span>
</form>

<?php
$shownAny = false;
foreach ($themeTypes as $type => $label):
    if ($filterType !== '' && $filterType !== $type) {
        continue;
    }
    $rows = $grouped[$type] ?? [];
    if ($filterType === '' && $rows === [] && $templates !== []) {
        // 有筛选/搜索时只展示有结果的组；全量时仍展示所有组，便于发现空缺
    }
    if ($rows === [] && $templates !== []) {
        continue;
    }
    $shownAny = true;
?>
  <div class="card" style="margin-top:12px">
    <div style="padding:10px 14px;border-bottom:1px solid var(--border, #e5e7eb);display:flex;align-items:center;justify-content:space-between;gap:8px">
      <strong><?= Str::h($label) ?></strong>
      <span class="muted" style="font-size:12px"><?= count($rows) ?> 个</span>
    </div>
    <?php if ($rows === []): ?>
      <div style="padding:18px;text-align:center" class="muted">该部件暂无主题模板（使用旧渲染回退）。</div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead>
            <tr><th>名称</th><th>显示条件</th><th>优先级</th><th>状态</th><th>更新时间</th><th>操作</th></tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $tpl): ?>
              <?php
              $tid = (string) $tpl['id'];
              $conds = is_array($tpl['conditions'] ?? null) ? $tpl['conditions'] : [];
              $bits = [];
              if (!empty($conds['targets']) && is_array($conds['targets'])) {
                  $bits[] = '页面：' . implode(',', $conds['targets']);
              }
              if (!empty($conds['collections']) && is_array($conds['collections'])) {
                  $bits[] = '内容类型：' . implode(',', $conds['collections']);
              }
              if (!empty($conds['entries']) && is_array($conds['entries'])) {
                  $bits[] = '文章：' . implode(',', $conds['entries']);
              }
              if (!empty($conds['languages']) && is_array($conds['languages'])) {
                  $bits[] = '语言：' . implode(',', $conds['languages']);
              }
              if (!empty($conds['when'])) {
                  $bits[] = 'when：' . (is_string($conds['when']) ? $conds['when'] : '内联条件');
              }
              $summary = $bits === [] ? '任意（默认）' : implode(' / ', $bits);
              ?>
              <tr>
                <td>
                  <strong><?= Str::h((string) $tpl['name']) ?></strong>
                  <div class="muted" style="font-size:11px"><?= Str::h($tid) ?></div>
                </td>
                <td style="max-width:320px">
                  <span style="font-size:12px"><?= Str::h($summary) ?></span>
                </td>
                <td><?= (int) $tpl['priority'] ?></td>
                <td><?= Views::orderBadge((string) $tpl['status']) ?></td>
                <td class="muted"><?= Str::h(Views::time((string) ($tpl['updated_at'] ?? ''))) ?></td>
                <td>
                  <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                    <a class="btn btn-sm btn-outline" href="<?= Str::h($listUrl . '/' . rawurlencode($tid) . '/edit') ?>">编辑</a>
                    <a class="btn btn-sm btn-outline" href="<?= Str::h($listUrl . '/' . rawurlencode($tid) . '/preview') ?>" target="_blank" rel="noopener">预览</a>
                    <form method="post" action="<?= Str::h($listUrl . '/' . rawurlencode($tid) . '/duplicate') ?>" style="display:inline">
                      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                      <button class="btn btn-sm btn-outline" type="submit">复制</button>
                    </form>
                    <form method="post" action="<?= Str::h($listUrl . '/' . rawurlencode($tid) . '/delete') ?>" style="display:inline" data-confirm="确认删除这个主题模板？">
                      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                      <button class="btn btn-sm btn-outline" type="submit" onclick="return confirm('确认删除这个主题模板？')">删除</button>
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
<?php endforeach; ?>

<?php if (!$shownAny && $templates !== []): ?>
  <div class="card muted" style="margin-top:12px;padding:20px;text-align:center">没有匹配筛选条件的主题模板。</div>
<?php elseif ($templates === []): ?>
  <div class="card" style="margin-top:12px;padding:28px;text-align:center" class="muted">
    还没有主题模板。点击「新建主题模板」创建页头/页脚/文章页等部件模板。
  </div>
<?php endif; ?>
