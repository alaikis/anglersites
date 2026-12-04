<?php
/** @var array $site */ /** @var array $state */
$base = '/admin/s/' . $site['slug'];
$steps = $state['steps'];
$pct = (int) round($state['done'] / max(1, (int) $state['total']) * 100);
?>
<div class="page-head">
  <div>
    <h1>开通向导</h1>
    <div class="sub">四步走完，站就能对外用了。没走完也不影响用，可以随时回来接着做。</div>
  </div>
  <div class="row" style="gap:var(--s2)">
    <span class="badge <?= $state['done'] >= $state['total'] ? 'badge-ok' : 'badge-muted' ?>"><?= (int) $state['done'] ?> / <?= (int) $state['total'] ?> 步</span>
  </div>
</div>

<div class="setup-progress" aria-label="开通进度 <?= $pct ?>%">
  <?php foreach ($steps as $s): ?>
    <i class="<?= $s['done'] ? 'done' : '' ?>"></i>
  <?php endforeach; ?>
</div>

<div class="card">
  <?php foreach ($steps as $i => $s): ?>
    <div class="setup-step <?= $s['done'] ? 'done' : '' ?>">
      <div class="setup-num"><?= $s['done'] ? '✓' : (int) ($i + 1) ?></div>
      <div class="setup-body">
        <b><?= Str::h((string) $s['title']) ?></b>
        <?php if ($s['done']): ?><span class="setup-done"> · 已完成</span><?php endif; ?>
        <p><?= Str::h((string) $s['desc']) ?></p>
        <?php if (!$s['done']): ?>
          <a class="btn btn-sm <?= $i === 1 ? 'btn-primary' : '' ?>" href="<?= Str::h($base . (string) $s['cta']['path']) ?>"><?= Str::h((string) $s['cta']['label']) ?> →</a>
        <?php else: ?>
          <a class="btn btn-sm" href="<?= Str::h($base . (string) $s['cta']['path']) ?>"><?= Str::h((string) $s['cta']['label']) ?></a>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<?php if ($state['done'] >= $state['total']): ?>
  <div class="card" style="margin-top:var(--s3)">
    <b>四项都齐了</b>
    <p class="muted" style="font-size:12.5px;margin:var(--s1) 0 var(--s2)">接下来常做的是：写新内容、给访客发短链、看访问数据。</p>
    <div class="row" style="gap:var(--s2)">
      <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/new">写新内容</a>
      <a class="btn btn-sm" href="<?= Str::h($base) ?>/routes">发短链</a>
      <a class="btn btn-sm" href="<?= Str::h($base) ?>/analytics">看数据</a>
    </div>
  </div>
<?php endif; ?>
