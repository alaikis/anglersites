<?php
/** @var array $site @var array $entry @var array $variant @var array $block @var array $defs @var array $inherit @var string $previewPath */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$eid = (string) $entry['id'];
$vid = (string) $variant['id'];
$act = $base . '/entries/' . rawurlencode($eid) . '/blocks/variants/' . rawurlencode($vid) . '/edit';
$type = (string) ($block['type'] ?? 'paragraph');
$data = (array) ($block['data'] ?? []);
$style = (array) ($block['style'] ?? []);
$def = $defs[$type] ?? null;
$previewSrc = '/preview/' . rawurlencode((string) $site['slug']) . $previewPath;
?>
<div class="page-head">
  <div>
    <div class="muted" style="font-size:12px;margin-bottom:4px"><a href="<?= $base ?>/entries/<?= Str::h($eid) ?>/blocks">← 返回块编辑</a></div>
    <h1>编辑内容变体（快照）</h1>
    <div class="sub">这是「<?= Str::h((string) $variant['name']) ?>」这个受众看到的这一块。改完保存为整块快照。</div>
  </div>
</div>

<form method="post" action="<?= Str::h($act) ?>" class="card">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <input type="hidden" name="type" value="<?= Str::h($type) ?>">
  <div class="card-pad">
    <div class="muted" style="font-size:12px;margin-bottom:var(--s2)">组件类型：<?= Str::h((string) ($def['label'] ?? $type)) ?></div>
    <div class="field">
      <label>受众条件组（可选）</label>
      <select name="soul_id" style="width:100%">
        <option value="">不引用（用自身条件）</option>
        <?php foreach (($souls ?? []) as $s): ?>
          <option value="<?= Str::h((string) $s['id']) ?>" <?= (string) ($soul_id ?? '') === (string) $s['id'] ? 'selected' : '' ?>><?= Str::h((string) $s['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <div class="hint">引用受众条件组后，该组条件与变体自身条件复合(AND)生效。</div>
    </div>
    <?php if ($def !== null): ?>
      <?php foreach ((array) ($def['fields'] ?? []) as $f): ?>
        <?= Views::render('partial/block_field', ['f' => $f, 'val' => $data[(string) ($f['key'] ?? '')] ?? '', 'prefix' => 'data']) ?>
      <?php endforeach; ?>
    <?php endif; ?>

    <h3 style="margin:var(--s4) 0 var(--s2)">样式（可选）</h3>
    <div class="grid-2">
      <?php
      $st = ['bg' => '背景色(#hex)', 'color' => '文字色(#hex)', 'font_size' => '字号(px)', 'padding' => '内边距(px)', 'margin' => '外边距(px)', 'radius' => '圆角(px)', 'max_width' => '最大宽度(px)', 'align' => '对齐(left/center/right)'];
      foreach ($st as $k => $lab): ?>
        <div class="field">
          <label><?= Str::h($lab) ?></label>
          <input type="text" name="style[<?= Str::h($k) ?>]" value="<?= Str::h((string) ($style[$k] ?? '')) ?>">
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="card-pad row" style="gap:8px;border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit">保存内容变体</button>
    <a class="btn" href="<?= $base ?>/entries/<?= Str::h($eid) ?>/blocks">取消</a>
  </div>
</form>

<div class="card" style="margin-top:var(--s4)">
  <div class="card-head"><h2>预览（真实前台）</h2></div>
  <iframe src="<?= Str::h($previewSrc) ?>" style="width:100%;height:70vh;border:0;border-radius:0 0 8px 8px" title="预览"></iframe>
</div>
