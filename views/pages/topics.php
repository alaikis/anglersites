<?php
/** @var array $site @var array $topics @var string $csrf */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>选题库</h1>
    <div class="sub">存一句话选题，一键让 AI 生成完整初稿（大纲 + 正文块），直接落草稿箱逐块修改后发布。</div>
  </div>
  <div><a class="btn btn-sm" href="<?= Str::h($base) ?>/ai">← 返回 AI 助手</a></div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>新建选题</h2></div>
  <div class="card-pad">
    <form method="post" action="<?= Str::h($base) ?>/ai/topics/save">
      <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
      <div class="grid-2">
        <div class="field">
          <label>一句话主题 *</label>
          <input type="text" name="title" placeholder="例：秋季新品毛衣怎么拍更好卖" required maxlength="200">
        </div>
        <div class="field">
          <label>语言（留空走站点默认）</label>
          <input type="text" name="language" placeholder="例：ja / en / zh-CN" maxlength="20">
        </div>
      </div>
      <div class="field">
        <label>语气 / 风格要求</label>
        <input type="text" name="tone" placeholder="例：轻松活泼 / 专业克制" maxlength="40">
      </div>
      <div class="field">
        <label>补充要求（可选，AI 会参考）</label>
        <textarea name="notes" rows="3" placeholder="目标读者、重点想覆盖的点、忌讳的表达……" maxlength="2000"></textarea>
      </div>
      <button class="btn btn-primary" type="submit">保存选题</button>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2>我的选题（<?= count($topics) ?>）</h2></div>
  <?php if ($topics === []): ?>
    <div class="card-pad muted">还没有选题。上方填一句话主题即可开始。</div>
  <?php else: ?>
    <table class="table">
      <thead><tr><th>主题</th><th>语言</th><th>语气</th><th>成文次数</th><th>最近生成</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($topics as $t): ?>
        <tr>
          <td><?= Str::h($t['title']) ?></td>
          <td class="mono"><?= Str::h($t['language'] !== '' ? $t['language'] : '—') ?></td>
          <td><?= Str::h($t['tone'] !== '' ? $t['tone'] : '—') ?></td>
          <td><?= (int) $t['run_count'] ?></td>
          <td class="muted" style="font-size:12.5px"><?= Str::h($t['last_run_at'] !== '' ? $t['last_run_at'] : '—') ?></td>
          <td class="nowrap">
            <form method="post" action="<?= Str::h($base) ?>/ai/topics/<?= Str::h((string) $t['id']) ?>/generate" style="display:inline">
              <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
              <button class="btn btn-primary btn-sm" type="submit">一键成文</button>
            </form>
            <form method="post" action="<?= Str::h($base) ?>/ai/topics/<?= Str::h((string) $t['id']) ?>/delete" style="display:inline">
              <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
              <button class="btn btn-sm" type="submit">归档</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>