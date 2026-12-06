<?php /** @var array $site */ /** @var array $templates */ /** @var string $activeKey */ /** @var string $activeName */ ?>
<div class="page-head">
  <div>
    <h1>模板外观</h1>
    <p class="muted" style="margin:6px 0 0">调颜色、字号、宽窄、页头页脚，右侧即时预览。模板只改外观，不动内容数据。</p>
  </div>
  <div class="row" style="gap:var(--s3)">
    <a class="btn" href="/admin/s/<?= Str::h($site['slug']) ?>/templates/tags">标签分身</a>
    <a class="btn" href="/admin/s/<?= Str::h($site['slug']) ?>/templates/new">＋ 新建模板</a>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="row" style="justify-content:space-between;align-items:flex-start;gap:var(--s4)">
    <div>
      <div class="muted" style="font-size:12.5px">当前生效</div>
      <div style="font-size:16px;font-weight:600;margin-top:4px"><?= Str::h($activeName !== '' ? $activeName : '内置默认') ?></div>
    </div>
    <div class="muted" style="font-size:12.5px;max-width:420px;line-height:1.7">
      内置默认随时可用。启用别的模板后，前台立刻换外观；删掉模板会自动回到内置默认。<br>
      模板里写了「页面骨架」的会接管页面主体；标签分身当前 <strong><?= (int) ($tagCount ?? 0) ?></strong> 条，按条件只改某一个标签。
    </div>
  </div>
</div>

<div class="card tpl-card" style="margin-bottom:var(--s4)">
  <div class="tpl-swatch" style="background:#ffffff;border-color:#4f46e5">
    <span class="tpl-dot" style="background:#4f46e5"></span>
    <span class="tpl-bar" style="background:#0f172a"></span>
    <span class="tpl-bar short" style="background:#64748b"></span>
  </div>
  <div class="row" style="justify-content:space-between;align-items:center;gap:8px">
    <div style="font-weight:600">渔夫建站官网 Demo（内置）</div>
    <?php if ((string) $activeKey === 'official-demo'): ?><span class="badge badge-success"><span class="dot"></span>使用中</span><?php endif; ?>
  </div>
  <div class="muted" style="font-size:12px;margin-top:4px">科技风 · 多区块官网骨架（hero / 核心能力 / 动态 / CTA）· key: official-demo</div>
  <div class="row" style="gap:8px;margin-top:14px;flex-wrap:wrap">
    <?php if ((string) $activeKey !== 'official-demo'): ?>
      <form method="post" action="/admin/s/<?= Str::h($site['slug']) ?>/templates/apply" style="margin:0">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <input type="hidden" name="id" value="official-demo">
        <button class="btn btn-sm btn-primary" type="submit">启用官网 Demo</button>
      </form>
    <?php else: ?>
      <span class="badge badge-success"><span class="dot"></span>当前生效</span>
    <?php endif; ?>
  </div>
</div>

<?php if (!$templates): ?>
  <div class="card" style="text-align:center;padding:36px 20px">
    <div style="font-size:15px;font-weight:600;margin-bottom:8px">还没有自定义模板</div>
    <p class="muted" style="margin:0 0 18px">点“新建模板”开始，落笔就是内置默认的观感，改哪项就变哪块。</p>
    <a class="btn btn-primary" href="/admin/s/<?= Str::h($site['slug']) ?>/templates/new">新建第一个模板</a>
  </div>
<?php else: ?>
  <div class="tpl-grid">
    <?php foreach ($templates as $t): ?>
      <?php $isActive = (string) $t['key'] === (string) $activeKey; $tk = $t['tokens'] ?? []; ?>
      <div class="card tpl-card">
        <div class="tpl-swatch" style="background:<?= Str::h((string) ($tk['bg'] ?? '#ffffff')) ?>;border-color:<?= Str::h((string) ($tk['accent'] ?? '#2f6fed')) ?>">
          <span class="tpl-dot" style="background:<?= Str::h((string) ($tk['accent'] ?? '#2f6fed')) ?>"></span>
          <span class="tpl-bar" style="background:<?= Str::h((string) ($tk['fg'] ?? '#1b1f24')) ?>"></span>
          <span class="tpl-bar short" style="background:<?= Str::h((string) ($tk['muted'] ?? '#6b7280')) ?>"></span>
        </div>
        <div class="row" style="justify-content:space-between;align-items:center;gap:8px">
          <div style="font-weight:600"><?= Str::h((string) $t['name']) ?></div>
          <?php if ($isActive): ?><span class="badge badge-success"><span class="dot"></span>使用中</span><?php endif; ?>
        </div>
        <div class="muted" style="font-size:12px;margin-top:4px">
          key: <?= Str::h((string) $t['key']) ?> · 圆角 <?= (int) ($tk['radius'] ?? 12) ?>px · 宽 <?= (int) ($tk['width'] ?? 880) ?>px
        </div>
        <div class="row" style="gap:6px;margin-top:8px;flex-wrap:wrap">
          <span class="badge">仅外观</span>
          <?php if ((string) ($t['body'] ?? '') !== ''): ?>
            <span class="badge badge-success"><span class="dot"></span>含页面骨架</span>
          <?php endif; ?>
        </div>
        <div class="row" style="gap:8px;margin-top:14px;flex-wrap:wrap">
          <a class="btn btn-sm" href="/admin/s/<?= Str::h($site['slug']) ?>/templates/<?= Str::h((string) $t['id']) ?>">编辑</a>
          <?php if (!$isActive): ?>
            <form method="post" action="/admin/s/<?= Str::h($site['slug']) ?>/templates/apply" style="margin:0">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <input type="hidden" name="id" value="<?= Str::h((string) $t['id']) ?>">
              <button class="btn btn-sm btn-primary" type="submit">启用</button>
            </form>
          <?php endif; ?>
          <form method="post" action="/admin/s/<?= Str::h($site['slug']) ?>/templates/delete" style="margin:0" onsubmit="return confirm('删除这个模板？前台会回到内置默认。');">
            <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
            <input type="hidden" name="id" value="<?= Str::h((string) $t['id']) ?>">
            <button class="btn btn-sm" type="submit">删除</button>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="card" style="margin-top:var(--s4)">
  <div style="font-weight:600;margin-bottom:6px">让智能体来改模板</div>
  <p class="muted" style="margin:0;font-size:13px;line-height:1.8">
    建好 API 令牌后，智能体可通过 MCP 工具 <code>template_list</code> / <code>template_create</code> /
    <code>template_update</code> / <code>template_apply</code> 直接生成整套外观；接口说明见
    <a href="/skills.md" target="_blank" rel="noopener">/skills.md</a>。
  </p>
</div>
