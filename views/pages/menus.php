<?php
/**
 * 导航菜单管理页：列表 + 新建 + 编辑 + 删除。
 * @var array $site @var array $menus @var array $ctx
 */
$base = '/admin/s/' . rawurlencode((string) $site['slug']);
$flash = $ctx['flash'] ?? [];
?>
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>导航菜单</h2>
    <span class="muted" style="font-size:12.5px">前台主导航；空则回落自动取「首页 + 前 5 个页面」</span>
  </div>
  <?php if (!empty($flash['ok'])): ?><div class="flash flash-ok" style="margin:var(--s3) 0"><?= Str::h($flash['ok']) ?></div><?php endif; ?>
  <?php if (!empty($flash['err'])): ?><div class="flash flash-err" style="margin:var(--s3) 0"><?= Str::h($flash['err']) ?></div><?php endif; ?>

  <form method="post" action="<?= Str::h($base) ?>/menus" class="card-pad" style="border-top:1px solid var(--c-border)">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <div class="grid-2">
      <div class="field">
        <label>菜单文字</label>
        <input type="text" class="input" name="label" required placeholder="关于我们">
      </div>
      <div class="field">
        <label>链接</label>
        <input type="text" class="input" name="href" placeholder="/about 或 https://...">
      </div>
    </div>
    <div class="grid-2">
      <div class="field">
        <label>排序</label>
        <input type="number" class="input" name="sort" value="0" min="0">
      </div>
      <div class="field">
        <label class="checkbox" style="margin-top:20px"><input type="checkbox" name="external" value="1" style="width:auto"> 外链（新窗口）</label>
      </div>
    </div>
    <button class="btn btn-primary" type="submit">添加菜单项</button>
  </form>

  <?php if (empty($menus)): ?>
    <div class="card-pad muted">暂无菜单项，前台用自动导航（首页 + 前 5 个页面）。</div>
  <?php else: ?>
    <table class="table" style="width:100%;margin-top:var(--s4)">
      <thead><tr><th>排序</th><th>文字</th><th>链接</th><th>外链</th><th>可见</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($menus as $m): ?>
          <tr>
            <td><?= (int) $m['sort'] ?></td>
            <td><?= Str::h((string) $m['label']) ?></td>
            <td class="mono" style="font-size:12px"><?= Str::h((string) $m['href']) ?></td>
            <td><?= $m['external'] ? '是' : '' ?></td>
            <td><?= $m['visible'] ? '显示' : '<span class="muted">隐藏</span>' ?></td>
            <td style="text-align:right;white-space:nowrap">
              <form method="post" action="<?= Str::h($base) ?>/menus/<?= Str::h((string) $m['id']) ?>/delete" style="display:inline">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm btn-danger" type="submit">删除</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted" style="font-size:12px;margin-top:var(--s3)">
      条件显示与快照/内容变体：菜单项可挂 <span class="mono">conditions_json</span>（geo/登录态/设备）按访客过滤；
      或经 <span class="mono">variants.target=menu</span> 按条件出不同导航（见 AI 内容变体）。
    </p>
  <?php endif; ?>
</div>
