<?php
/** @var array $site @var array $rows @var int $page @var int $per @var int $total @var array $exports */
$base = '/admin/s/' . $site['slug'];
$pages = max(1, (int) ceil($total / max(1, $per)));
?>
<div class="page-head">
  <div>
    <h1>AI 运行记录</h1>
    <div class="sub">谁在什么时候让 AI 干了什么、花了多少 token、有没有被采纳，都在这。</div>
  </div>
  <a class="btn btn-outline btn-sm" href="<?= Str::h($base) ?>/ai">回 AI 助手</a>
</div>

<?php if ($exports !== []): ?>
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>生成的导出文件</h2></div>
  <div class="card-pad">
    <ul style="margin:0;padding-left:18px;font-size:13px">
      <?php foreach ($exports as $f): ?>
        <li>
          <a href="<?= Str::h($base) ?>/ai/export?file=<?= Str::h(rawurlencode((string) $f['name'])) ?>"><?= Str::h((string) $f['name']) ?></a>
          <span class="muted" style="font-size:12px">· <?= Str::h(Views::bytes((int) $f['size'])) ?> · <?= Str::h(Views::time(date('c', (int) $f['mtime']))) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-head">
    <h2>运行明细</h2>
    <span class="muted" style="font-size:12.5px">共 <?= (int) $total ?> 条 · 第 <?= (int) $page ?> / <?= (int) $pages ?> 页</span>
  </div>
  <div class="card-pad">
    <?php if ($rows === []): ?>
      <p class="muted" style="margin:0">还没有记录。</p>
    <?php else: ?>
      <table class="table" style="width:100%">
        <thead>
        <tr><th>时间</th><th>助手 / 动作</th><th>状态</th><th>token</th><th>耗时</th><th>采纳</th><th></th></tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <?php
          $st = (string) $r['status'];
          $cls = $st === 'done' ? 'badge-success' : ($st === 'failed' ? 'badge-danger' : 'badge-warn');
          $outText = (string) ($r['output_text'] ?? '');
          ?>
          <tr>
            <td class="muted" style="font-size:12px;white-space:nowrap"><?= Str::h(Views::time((string) $r['created_at'])) ?></td>
            <td>
              <span class="mono" style="font-size:12px"><?= Str::h((string) $r['agent_slug']) ?></span>
              <div class="muted" style="font-size:12px">
                <?= Str::h((string) ($r['action'] !== '' ? $r['action'] : 'run')) ?>
                <?php if ((string) $r['target_ref'] !== ''): ?>
                  · <span class="mono"><?= Str::h((string) $r['target_ref']) ?></span>
                <?php endif; ?>
              </div>
            </td>
            <td><span class="badge <?= $cls ?>"><span class="dot"></span><?= Str::h($st) ?></span></td>
            <td style="font-size:12px"><?= (int) $r['tokens_in'] ?> / <?= (int) $r['tokens_out'] ?></td>
            <td style="font-size:12px"><?= (int) $r['cost_ms'] ?> ms</td>
            <td style="font-size:12px"><?= $r['applied_at'] !== null && (string) $r['applied_at'] !== '' ? '已采纳' : '未采纳' ?></td>
            <td style="white-space:nowrap">
              <?php if ($outText !== '' || (string) $r['error'] !== ''): ?>
                <details style="display:inline-block">
                  <summary style="cursor:pointer;font-size:12px">看内容</summary>
                  <div style="max-width:520px;white-space:pre-wrap;font-size:12px;margin-top:6px">
                    <?= Str::h($outText !== '' ? mb_substr($outText, 0, 2000) : (string) $r['error']) ?>
                  </div>
                </details>
              <?php endif; ?>
              <?php if ($r['applied_at'] === null || (string) $r['applied_at'] === ''): ?>
                <form method="post" action="<?= Str::h($base) ?>/ai/runs/<?= Str::h((string) $r['id']) ?>/discard" style="display:inline;margin:0" onsubmit="return confirm('丢掉这条建议？不会影响页面内容')">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="back" value="/ai/runs?page=<?= (int) $page ?>">
                  <button class="btn btn-sm btn-outline" type="submit">丢弃</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php if ($pages > 1): ?>
        <div class="row" style="gap:var(--s2);margin-top:var(--s3)">
          <?php if ($page > 1): ?>
            <a class="btn btn-sm" href="<?= Str::h($base) ?>/ai/runs?page=<?= (int) ($page - 1) ?>">上一页</a>
          <?php endif; ?>
          <?php if ($page < $pages): ?>
            <a class="btn btn-sm" href="<?= Str::h($base) ?>/ai/runs?page=<?= (int) ($page + 1) ?>">下一页</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
