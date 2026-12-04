<?php
/** @var array $site */ /** @var array $usage */ /** @var array $list */ /** @var string $mode */
$base = '/admin/s/' . $site['slug'];
$mode = $mode ?? 'local';
?>
<div class="page-head">
  <div>
    <h1>媒体库</h1>
    <div class="sub">
      存储模式 <span class="badge badge-muted mono"><?= Str::h($mode) ?></span> ·
      <?= Views::bytes((int) $usage['used_bytes']) ?> / <?= Views::bytes((int) $usage['quota_bytes']) ?>
      （<?= (int) $usage['percent'] ?>%，<?= (int) $usage['files'] ?> 个文件）
    </div>
  </div>
  <div class="row">
    <input type="file" id="media-file" style="display:none">
    <button class="btn btn-primary" type="button" id="media-upload-btn">上传文件</button>
  </div>
</div>

<div class="card" style="padding:var(--s3) var(--s5);margin-bottom:var(--s4)">
  <div style="height:8px;background:#eef0f1;border-radius:var(--r-pill);overflow:hidden">
    <div style="height:100%;width:<?= min(100, (float) $usage['percent']) ?>%;background:<?= (float) $usage['percent'] > 85 ? 'var(--c-danger)' : 'var(--c-primary)' ?>"></div>
  </div>
</div>

<div id="upload-status" class="alert alert-ok" style="display:none"></div>

<?php if (!$list['items']): ?>
  <div class="card empty">
    <h3>还没有上传任何文件</h3>
    <p>上传后返回一个稳定的 <span class="mono">/media/{id}</span> 地址，换存储也不会变。</p>
  </div>
<?php else: ?>
  <div class="card">
    <table>
      <thead>
      <tr><th style="width:64px"></th><th>文件</th><th style="width:110px">大小</th><th style="width:150px">上传时间</th><th style="width:210px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($list['items'] as $m): ?>
        <tr>
          <td>
            <?php if (str_starts_with((string) $m['mime'], 'image/') && $m['status'] === 'ready'): ?>
              <img src="/media/<?= Str::h((string) $m['id']) ?>" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:6px;border:1px solid var(--c-border)">
            <?php else: ?>
              <div style="width:44px;height:44px;border-radius:6px;background:#f1f2f3;display:grid;place-items:center;font-size:10px;color:var(--c-muted)">
                <?= Str::h(strtoupper(explode('/', (string) $m['mime'])[1] ?? 'FILE')) ?>
              </div>
            <?php endif; ?>
          </td>
          <td>
            <div><?= Str::h((string) $m['filename']) ?></div>
            <div class="mono muted" style="font-size:11.5px">/media/<?= Str::h((string) $m['id']) ?></div>
          </td>
          <td><?= Views::bytes((int) $m['size']) ?></td>
          <td class="muted"><?= Views::time((string) $m['created_at']) ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <button class="btn btn-sm" type="button"
                      onclick="navigator.clipboard.writeText(location.origin + '/media/<?= Str::h((string) $m['id']) ?>').then(()=>{this.textContent='已复制';setTimeout(()=>this.textContent='复制地址',1200)})">复制地址</button>
              <a class="btn btn-sm" href="/media/<?= Str::h((string) $m['id']) ?>" target="_blank" rel="noopener">预览</a>
              <?php if ($aiReady['ok'] ?? false): ?>
                <?php
                  $mime = (string) $m['mime'];
                  $parsable = str_starts_with($mime, 'image/')
                    || in_array($mime, ['application/pdf', 'text/plain', 'text/markdown', 'text/csv', 'text/html'], true)
                    || str_contains($mime, 'wordprocessingml');
                ?>
                <?php if ($parsable && $m['status'] === 'ready'): ?>
                  <form method="post" action="<?= Str::h($base) ?>/media/<?= Str::h((string) $m['id']) ?>/ai/parse" style="margin:0">
                    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                    <button class="btn btn-sm btn-outline" type="submit">解析成素材卡</button>
                  </form>
                <?php endif; ?>
              <?php endif; ?>
              <form method="post" action="<?= Str::h($base) ?>/media/<?= Str::h((string) $m['id']) ?>/trash" style="margin:0"
                    onsubmit="return confirm('移入回收站？7 天后清理，30 天后彻底删除。')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm btn-danger" type="submit">移除</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<?php if (($aiMaterials ?? []) !== []): ?>
  <div class="card" style="margin-top:var(--s3)">
    <div class="card-head">
      <h3 style="margin:0">素材卡</h3>
      <span class="muted">写稿时能让 AI 按这些资料来</span>
    </div>
    <div class="card-pad">
      <table class="table">
        <thead><tr><th>标题</th><th>类型</th><th>字数</th><th>摘要</th></tr></thead>
        <tbody>
          <?php foreach ($aiMaterials as $mt): ?>
            <tr>
              <td><?= Str::h((string) ($mt['title'] !== '' ? $mt['title'] : '（没标题）')) ?></td>
              <td class="muted"><?= Str::h((string) $mt['kind']) ?></td>
              <td><?= (int) ($mt['chars'] ?? 0) ?></td>
              <td class="muted"><?= Str::h(mb_substr((string) ($mt['summary'] ?? ''), 0, 80)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<script>
(function () {
  const btn = document.getElementById('media-upload-btn');
  const input = document.getElementById('media-file');
  const status = document.getElementById('upload-status');
  if (!btn || !input) return;
  btn.addEventListener('click', () => input.click());
  input.addEventListener('change', async () => {
    if (!input.files || !input.files.length) return;
    const f = input.files[0];
    btn.disabled = true;
    status.style.display = 'block';
    status.className = 'alert alert-ok';
    status.textContent = '上传中 0% · ' + f.name;
    try {
      await AnglerSites.uploadFile(f, '<?= Str::h((string) $site['slug']) ?>', (p) => {
        status.textContent = '上传中 ' + p + '% · ' + f.name;
      });
      status.textContent = '上传完成，正在刷新…';
      location.reload();
    } catch (e) {
      status.className = 'alert alert-error';
      status.textContent = '上传失败：' + e.message;
      btn.disabled = false;
    }
  });
})();
</script>
