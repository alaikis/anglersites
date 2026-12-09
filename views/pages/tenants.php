<?php
/**
 * 租户管理页：列表 / 新建 / 编辑 / 停用。
 * @var array $tenants @var bool $form @var ?array $editing @var array $ctx
 */
$flash = $ctx['flash'] ?? [];
?>
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>租户管理</h2>
    <a class="btn btn-sm" href="/admin/tenants/new">+ 新建租户</a>
  </div>
  <?php if (!empty($flash['ok'])): ?><div class="flash flash-ok" style="margin:var(--s3) 0"><?= Str::h($flash['ok']) ?></div><?php endif; ?>
  <?php if (!empty($flash['err'])): ?><div class="flash flash-err" style="margin:var(--s3) 0"><?= Str::h($flash['err']) ?></div><?php endif; ?>

  <?php if ($form): ?>
    <?php $t = $editing ?? []; $tId = (string) ($t['id'] ?? ''); ?>
    <form method="post" action="<?= $tId !== '' ? '/admin/tenants/' . rawurlencode($tId) : '/admin/tenants/new' ?>" class="card-pad">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <div class="grid-2">
        <div class="field">
          <label>租户 slug</label>
          <?php if ($tId !== ''): ?><input type="text" class="input" value="<?= Str::h((string) ($t['slug'] ?? '')) ?>" disabled><?php else: ?>
            <input type="text" class="input" name="slug" required placeholder="acme（URL 前缀 /tenant/acme）">
          <?php endif; ?>
        </div>
        <div class="field">
          <label>租户名称</label>
          <input type="text" class="input" name="name" value="<?= Str::h((string) ($t['name'] ?? '')) ?>" required>
        </div>
      </div>
      <?php if ($tId !== ''): ?>
        <div class="field">
          <label>状态</label>
          <select name="status">
            <option value="active" <?= (($t['status'] ?? '') === 'active') ? 'selected' : '' ?>>启用</option>
            <option value="disabled" <?= (($t['status'] ?? '') === 'disabled') ? 'selected' : '' ?>>停用</option>
          </select>
        </div>
      <?php endif; ?>
      <button class="btn btn-primary" type="submit"><?= $tId !== '' ? '保存' : '创建' ?></button>
    </form>
  <?php else: ?>
    <?php if (empty($tenants)): ?>
      <div class="card-pad muted">暂无租户。<a href="/admin/tenants/new">新建第一个</a>。</div>
    <?php else: ?>
      <table class="table" style="width:100%">
        <thead><tr><th>slug</th><th>名称</th><th>状态</th><th>站点数</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($tenants as $t): ?>
            <tr>
              <td class="mono"><?= Str::h((string) $t['slug']) ?></td>
              <td><?= Str::h((string) $t['name']) ?></td>
              <td><?= $t['status'] === 'active' ? '<span class="badge badge-ok">启用</span>' : '<span class="badge badge-muted">停用</span>' ?></td>
              <td><?= (int) ($t['site_count'] ?? 0) ?></td>
              <td style="text-align:right;white-space:nowrap">
                <a class="btn btn-sm" href="/admin/tenants/<?= Str::h((string) $t['id']) ?>">编辑</a>
                <form method="post" action="/admin/tenants/<?= Str::h((string) $t['id']) ?>/status" style="display:inline">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="status" value="<?= $t['status'] === 'active' ? 'disabled' : 'active' ?>">
                  <button class="btn btn-sm" type="submit"><?= $t['status'] === 'active' ? '停用' : '启用' ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  <?php endif; ?>
</div>
