<?php
/** @var array $site */ /** @var array $tree */ /** @var array $tags */ /** @var array $categories */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>分类与标签</h1>
    <div class="sub">
      分类最多两级，地址形如 <span class="mono">/t/category/{slug}</span>；标签是扁平的，不做层级。
      归类页只列已发布条目。
    </div>
  </div>
</div>

<div class="grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:var(--s4);align-items:start">
  <div class="card">
    <div style="padding:var(--s3) var(--s4);border-bottom:1px solid var(--c-border)"><b>分类</b>（<?= count($categories) ?>）</div>
    <?php if (!$tree): ?>
      <div class="empty"><p>还没有分类。</p></div>
    <?php else: ?>
      <table>
        <thead><tr><th>名称</th><th style="width:150px">路径</th><th style="width:70px">条目</th><th style="width:130px">操作</th></tr></thead>
        <tbody>
        <?php foreach ($tree as $t): ?>
          <tr>
            <td style="padding-left:<?= (int) $t['depth'] * 18 + 12 ?>px">
              <?= Str::h((string) $t['name']) ?>
              <?php if ((string) $t['status'] !== 'active'): ?><span class="badge badge-muted"><?= Str::h((string) $t['status']) ?></span><?php endif; ?>
            </td>
            <td class="mono muted" style="font-size:11.5px">/t/category/<?= Str::h((string) $t['slug']) ?></td>
            <td><?= (int) $t['entry_count'] ?></td>
            <td>
              <div class="row" style="gap:var(--s2)">
                <a class="btn btn-sm" target="_blank" rel="noopener" href="/t/category/<?= Str::h((string) $t['slug']) ?>">查看</a>
                <form method="post" action="<?= Str::h($base) ?>/taxonomy/<?= Str::h((string) $t['id']) ?>/delete" style="margin:0"
                      onsubmit="return confirm('删除这个分类？条目本身不会被删。')">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm" type="submit">删除</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    <div style="padding:var(--s4);display:grid;gap:var(--s2)">
      <form method="post" action="<?= Str::h($base) ?>/taxonomy" style="display:grid;gap:var(--s2)">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <input type="hidden" name="taxonomy" value="category">
        <div class="row" style="gap:var(--s2)">
          <input class="input" name="name" placeholder="分类名" required style="flex:1">
          <input class="input mono" name="slug" placeholder="slug(可空)" style="width:130px" maxlength="64">
        </div>
        <select class="input" name="parent_id">
          <option value="">作为一级分类</option>
          <?php foreach ($categories as $c): if (!empty($c['parent_id'])) { continue; } ?>
            <option value="<?= Str::h((string) $c['id']) ?>">挂在「<?= Str::h((string) $c['name']) ?>」下</option>
          <?php endforeach; ?>
        </select>
        <input class="input" name="description" placeholder="描述（用于归档页 SEO，可空）">
        <div><button class="btn btn-primary btn-sm" type="submit">新建分类</button></div>
      </form>
    </div>
  </div>

  <div class="card">
    <div style="padding:var(--s3) var(--s4);border-bottom:1px solid var(--c-border)"><b>标签</b>（<?= count($tags) ?>）</div>
    <?php if (!$tags): ?>
      <div class="empty"><p>还没有标签。</p></div>
    <?php else: ?>
      <table>
        <thead><tr><th>名称</th><th style="width:150px">路径</th><th style="width:70px">条目</th><th style="width:90px">操作</th></tr></thead>
        <tbody>
        <?php foreach ($tags as $t): ?>
          <tr>
            <td><?= Str::h((string) $t['name']) ?></td>
            <td class="mono muted" style="font-size:11.5px">/t/tag/<?= Str::h((string) $t['slug']) ?></td>
            <td><?= (int) $t['entry_count'] ?></td>
            <td>
              <form method="post" action="<?= Str::h($base) ?>/taxonomy/<?= Str::h((string) $t['id']) ?>/delete" style="margin:0"
                    onsubmit="return confirm('删除这个标签？')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit">删除</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    <div style="padding:var(--s4);display:grid;gap:var(--s2)">
      <form method="post" action="<?= Str::h($base) ?>/taxonomy" style="display:grid;gap:var(--s2)">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <input type="hidden" name="taxonomy" value="tag">
        <div class="row" style="gap:var(--s2)">
          <input class="input" name="name" placeholder="标签名" required style="flex:1">
          <input class="input mono" name="slug" placeholder="slug(可空)" style="width:130px" maxlength="64">
        </div>
        <div><button class="btn btn-sm" type="submit">新建标签</button></div>
      </form>
      <p class="muted" style="font-size:12.5px;margin:0">
        在条目编辑页可以给条目挂分类和标签，归档页会自动按发布时间倒序列出。
      </p>
    </div>
  </div>
</div>
