<?php
/** @var array $site */ /** @var array $languages */ /** @var string $defaultTag */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>多语言</h1>
    <div class="sub">注册站点语言、设默认语言。前台按访客语言（cookie → 浏览器 → 默认）渲染对应条目版本，并输出 hreflang。</div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>已注册语言</h2><span class="muted" style="font-size:12.5px"><?= count($languages) ?> 个 · 默认 <?= Str::h($defaultTag) ?></span></div>
  <?php if (!$languages): ?>
    <div class="empty"><h3>还没有注册语言</h3><p>先在下面新增一个语言，比如 ja 或 en。默认语言未设时回落到站点 locale（<?= Str::h($defaultTag) ?>）。</p></div>
  <?php else: ?>
    <table>
      <thead>
      <tr><th>标签</th><th>名称</th><th style="width:110px">默认</th><th style="width:150px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($languages as $l): $tag = (string) $l['tag']; ?>
        <tr>
          <td><span class="mono"><?= Str::h($tag) ?></span></td>
          <td class="muted"><?= Str::h((string) ($l['label'] ?? '')) ?></td>
          <td><?= (int) $l['is_default'] === 1 ? '<span class="badge badge-success">默认</span>' : '' ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <?php if ((int) $l['is_default'] !== 1): ?>
                <form method="post" action="<?= Str::h($base) ?>/languages/default" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="tag" value="<?= Str::h($tag) ?>">
                  <button class="btn btn-sm" type="submit">设为默认</button>
                </form>
              <?php endif; ?>
              <form method="post" action="<?= Str::h($base) ?>/languages/delete" style="margin:0" onsubmit="return confirm('移除语言 <?= Str::h($tag) ?>？该语言的条目版本不会被删除。')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="tag" value="<?= Str::h($tag) ?>">
                <button class="btn btn-sm btn-danger" type="submit">移除</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <div class="card-head"><h2>新增语言</h2></div>
  <form method="post" action="<?= Str::h($base) ?>/languages" class="card-pad">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <div class="grid-2">
      <div class="field">
        <label for="l-tag">语言标签</label>
        <input type="text" id="l-tag" name="tag" placeholder="ja / en / zh-CN" required>
        <div class="hint">BCP-47 风格，如 ja、en、zh-CN。</div>
      </div>
      <div class="field">
        <label for="l-label">显示名称（可选）</label>
        <input type="text" id="l-label" name="label" placeholder="Japanese / English">
      </div>
    </div>
    <label class="field" style="display:flex;align-items:center;gap:8px">
      <input type="checkbox" name="is_default" value="1" style="width:auto"> 设为默认语言
    </label>
    <button class="btn btn-primary" type="submit">添加</button>
  </form>
</div>
