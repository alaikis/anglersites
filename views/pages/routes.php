<?php
/** @var array $site */ /** @var array $routes */ /** @var array $slots */ /** @var array $assets */
$base = '/admin/s/' . $site['slug'];
$targets = ['slot' => '响应槽', 'asset' => '媒体资产', 'entry' => '文章', 'redirect' => '外部跳转', 'html' => 'HTML'];
?>
<div class="page-head">
  <div>
    <h1>短链路由</h1>
    <div class="sub">
      一条路由 = 一个 slug。访客访问 <span class="mono">/go/{slug}</span>，按条件匹配后渲染到对应目标。
      系统已占用的前缀（admin/api/r/dl/rp/media/t/go）不能用作 slug。
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <?php if (!$routes): ?>
    <div class="empty">
      <h3>还没有路由</h3>
      <p>下面是新建表单，先建一条试试，比如 <span class="mono">spring-promo</span> 指向某个响应槽。</p>
    </div>
  <?php else: ?>
    <table>
      <thead>
      <tr><th>slug</th><th style="width:100px">目标类型</th><th>目标</th><th style="width:70px">优先级</th><th style="width:90px">状态</th><th style="width:70px">命中</th><th style="width:170px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($routes as $r): ?>
        <tr>
          <td class="mono">/go/<?= Str::h((string) $r['slug']) ?></td>
          <td><?= Str::h($targets[(string) $r['target_type']] ?? (string) $r['target_type']) ?></td>
          <td class="mono muted" style="font-size:11.5px"><?= Str::h(mb_substr((string) $r['target_ref'], 0, 72)) ?></td>
          <td><?= (int) $r['priority'] ?></td>
          <td><span class="badge badge-muted"><?= Str::h((string) $r['status']) ?></span></td>
          <td><?= (int) $r['hit_count'] ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <a class="btn btn-sm" target="_blank" rel="noopener" href="/go/<?= Str::h((string) $r['slug']) ?>">打开</a>
              <form method="post" action="<?= Str::h($base) ?>/routes/<?= Str::h((string) $r['id']) ?>/toggle" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= (string) $r['status'] === 'active' ? '暂停' : '启用' ?></button>
              </form>
              <form method="post" action="<?= Str::h($base) ?>/routes/<?= Str::h((string) $r['id']) ?>/delete" style="margin:0"
                    onsubmit="return confirm('删除这条路由？')">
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
</div>

<div class="card" style="padding:var(--s4)">
  <b>新建路由</b>
  <form method="post" action="<?= Str::h($base) ?>/routes" style="display:grid;gap:var(--s2);margin-top:var(--s3)">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <div class="row" style="gap:var(--s2)">
      <input class="input mono" name="slug" placeholder="slug，如 spring-promo" required style="flex:1" maxlength="64">
      <select class="input" name="target_type" style="width:130px">
        <?php foreach ($targets as $k => $v): ?><option value="<?= Str::h($k) ?>"><?= Str::h($v) ?></option><?php endforeach; ?>
      </select>
      <input class="input" name="priority" type="number" value="100" style="width:90px">
    </div>
    <input class="input mono" name="target_ref" required
            placeholder="目标：槽标识 / 资产标识 / 内容类型:文章 或文章 ID / https 地址 / HTML 片段">
    <div class="muted" style="font-size:12px">什么访客走这条路由（一行一条，留空 = 任何人访问该短链都走）</div>
    <textarea class="input mono" name="conditions_text" rows="2"
      placeholder="country 在 US, CA&#10;device = mobile"></textarea>
    <div><button class="btn btn-primary btn-sm" type="submit">保存路由</button></div>
  </form>
  <p class="muted" style="font-size:12.5px;margin:var(--s3) 0 0">
    目标写法：<span class="mono">slot</span> 填槽标识（如 main）；<span class="mono">asset</span> 填资产标识（如 apk-main）；
    <span class="mono">entry</span> 填 <span class="mono">posts:hello-world</span>；<span class="mono">redirect</span> 填完整 https 地址；
    <span class="mono">html</span> 直接填一段 HTML。
  </p>
</div>
