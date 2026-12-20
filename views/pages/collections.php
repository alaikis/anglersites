<?php
/** @var array $site */ /** @var array $collections */
$base = '/admin/s/' . Str::h((string) $site['slug']);
?>
<div class="page-head">
  <div>
    <h1>内容类型</h1>
    <div class="sub">内容类型决定字段结构；改动字段会影响前台模板取值。</div>
  </div>
  <div class="row">
    <a class="btn btn-primary" href="<?= $base ?>/collections/new">新建内容类型</a>
  </div>
</div>

<?php if (!$collections): ?>
  <?= Views::render('partial/empty', [
      'title' => '还没有内容类型',
      'desc' => '先建一个 posts 试试，或点右上角「新建内容类型」。',
      'cta' => ['href' => $base . '/collections/new', 'label' => '新建内容类型'],
  ]) ?>
<?php endif; ?>

<?php foreach ($collections as $c): ?>
  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <div class="row" style="gap:var(--s3)">
        <h2><?= Str::h($c['name']) ?></h2>
        <span class="badge badge-muted mono"><?= Str::h($c['slug']) ?></span>
        <span class="badge badge-muted"><?= $c['kind'] === 'singleton' ? '单例' : '列表' ?></span>
        <span class="muted" style="font-size:12.5px"><?= (int) $c['entry_count'] ?> 条内容</span>
      </div>
      <div class="row">
        <?php if ($c['url_pattern']): ?><span class="muted mono" style="font-size:12px"><?= Str::h($c['url_pattern']) ?></span><?php endif; ?>
        <a class="btn btn-sm" href="/admin/s/<?= Str::h($site['slug']) ?>/collections/<?= Str::h($c['id']) ?>">编辑字段</a>
        <a class="btn btn-sm" href="/admin/s/<?= Str::h($site['slug']) ?>/entries?collection=<?= Str::h($c['slug']) ?>">查看内容</a>
      </div>
    </div>
    <table>
      <thead><tr><th style="width:180px">字段</th><th style="width:140px">类型</th><th style="width:90px">必填</th><th>选项</th></tr></thead>
      <tbody>
      <?php foreach ($c['fields'] as $f): ?>
        <tr>
          <td><span class="mono"><?= Str::h($f['slug']) ?></span> <span class="muted">/ <?= Str::h($f['label']) ?></span></td>
          <td><span class="badge badge-muted"><?= Str::h($f['type']) ?></span></td>
          <td><?= (int) $f['required'] === 1 ? '是' : '<span class="muted">否</span>' ?></td>
          <td class="mono muted" style="font-size:12px"><?= Str::h($f['options_json'] === '{}' ? '—' : $f['options_json']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endforeach; ?>
