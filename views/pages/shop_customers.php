<?php
/** @var array $site */ /** @var array $customers */ /** @var string $q */
$base = '/admin/s/' . Str::h((string) $site['slug']);
?>
<div class="page-head">
  <div>
    <h1>客户</h1>
    <div class="sub">前台注册/登录的商城客户（按邮箱/姓名/手机搜索，只读）。</div>
  </div>
  <div class="row">
    <a class="btn btn-sm" href="<?= $base ?>/shop/customers">全部</a>
  </div>
</div>

<form method="get" class="card" style="margin-bottom:var(--s3)">
  <div class="card-pad row" style="gap:var(--s2);align-items:center;flex-wrap:wrap">
    <input type="text" name="q" value="<?= Str::h($q) ?>" placeholder="邮箱 / 姓名 / 手机" style="min-width:240px">
    <button class="btn btn-sm" type="submit">搜索</button>
    <span class="muted" style="font-size:12px">共 <?= count($customers) ?> 位客户</span>
  </div>
</form>

<?php if (!$customers): ?>
  <?= Views::render('partial/empty', ['title' => $q !== '' ? '没有匹配的客户' : '还没有客户', 'desc' => '客户在前台「/account/register」注册后出现在这里。']) ?>
<?php else: ?>
  <div class="card">
    <table>
      <thead><tr><th style="width:24%">邮箱</th><th>姓名</th><th style="width:15%">手机</th><th style="width:16%">状态</th><th style="width:18%">注册</th></tr></thead>
      <tbody>
        <?php foreach ($customers as $cu): ?>
          <tr>
            <td class="mono" style="font-size:12.5px"><a href="<?= $base ?>/shop/customers/<?= rawurlencode((string) $cu['id']) ?>" style="color:var(--c-primary)"><?= Str::h((string) $cu['email']) ?></a></td>
            <td><?= Str::h((string) ($cu['name'] !== '' ? $cu['name'] : '—')) ?></td>
            <td><?= Str::h((string) ($cu['phone'] !== '' ? $cu['phone'] : '—')) ?></td>
            <td><?php if ((string) $cu['status'] === 'active'): ?><span class="badge badge-success">正常</span><?php else: ?><span class="badge badge-muted"><?= Str::h((string) $cu['status']) ?></span><?php endif; ?></td>
            <td class="muted" style="font-size:12px"><?= Str::h((string) $cu['created_at']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
