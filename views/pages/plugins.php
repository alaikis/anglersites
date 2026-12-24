<?php
/** @var array $site @var array $plugins @var string $appVersion */
?>
<div class="page-head">
  <div>
    <h1>扩展</h1>
    <div class="sub">第三方扩展放在 <span class="mono">extensions/&lt;vendor&gt;/&lt;name&gt;/</span>，启用后每次请求加载入口文件并注册扩展点（Hooks）。默认停用，停用的扩展代码不会执行。</div>
  </div>
</div>

<div class="card">
  <div class="card-head">
    <h2>已安装（<?= count($plugins) ?>）</h2>
    <span class="muted" style="font-size:12.5px">App <?= Str::h($appVersion) ?> · 启用后下一次请求生效</span>
  </div>
  <div class="card-pad" style="overflow-x:auto">
    <?php if ($plugins === []): ?>
      <div class="empty">
        <p>还没有扩展。把扩展目录放到 <span class="mono">extensions/&lt;vendor&gt;/&lt;name&gt;/</span>（含 plugin.json），或运行 <span class="mono">php bin/plugin.php install --from=路径</span>。</p>
        <p class="muted">仓库里自带一个示例：<span class="mono">extensions/example/hello</span>，启用后前台 HTML 会多一个隐藏标记，后台导航多一项，MCP 多一个 <span class="mono">plugin_hello</span> 工具。</p>
      </div>
    <?php else: ?>
      <table style="min-width:860px">
        <thead>
        <tr>
          <th>扩展</th><th style="width:90px">版本</th><th style="width:110px">作者</th>
          <th style="width:150px">扩展点</th><th style="width:80px">状态</th><th style="width:110px">操作</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($plugins as $p): $id = (string) $p['id']; $on = !empty($p['enabled']); $bad = !empty($p['error']); ?>
          <tr>
            <td>
              <div><b><?= Str::h((string) $p['title']) ?></b> <span class="mono muted" style="font-size:11px"><?= Str::h($id) ?></span></div>
              <?php if ((string) $p['description'] !== ''): ?><div class="muted" style="font-size:12px;margin-top:2px"><?= Str::h((string) $p['description']) ?></div><?php endif; ?>
              <?php if ($bad): ?><div style="font-size:12px;margin-top:2px;color:var(--c-danger,#b42318)"><?= Str::h((string) $p['error']) ?></div><?php endif; ?>
            </td>
            <td class="mono"><?= Str::h((string) $p['version']) ?></td>
            <td class="muted" style="font-size:12px"><?= Str::h((string) $p['author']) ?></td>
            <td>
              <?php if (($p['hooks'] ?? []) === []): ?><span class="muted">—</span><?php endif; ?>
              <?php foreach (($p['hooks'] ?? []) as $h): ?><span class="badge badge-muted" style="margin:0 2px 2px 0"><?= Str::h((string) $h) ?></span><?php endforeach; ?>
            </td>
            <td>
              <?php if ($on): ?><span class="badge badge-success">已启用</span>
              <?php else: ?><span class="badge badge-muted">停用</span><?php endif; ?>
            </td>
            <td>
              <form method="post" action="/admin/s/<?= Str::h($site['slug']) ?>/plugins/toggle" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="id" value="<?= Str::h($id) ?>">
                <input type="hidden" name="enabled" value="<?= $on ? '0' : '1' ?>">
                <button class="btn btn-sm<?= $on ? '' : ' btn-primary' ?>" type="submit" <?= $bad && !$on ? 'disabled' : '' ?>><?= $on ? '停用' : '启用' ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <div class="card-pad" style="border-top:1px solid var(--c-border)">
    <div class="muted" style="font-size:12.5px">
      扩展是受信任的 PHP 代码（没有沙箱）：只装自己能审阅的扩展。接入方式见
      <span class="mono">docs/conventions/project-layout.md</span>；
      命令行：<span class="mono">php bin/plugin.php list|enable|disable|install --from=路径</span>。
    </div>
  </div>
</div>
