<?php
/** @var array $design */
/** @var array $doc */
/** @var array $settings */
/** @var array $tokens */
/** @var array $site */
$base = '/admin/s/' . $site['slug'];
$di = $design['id'];
$isHome = (string) ($design['slug'] ?? '') === PageDesign::HOME_SLUG;
$docJson = json_encode($doc, JSON_UNESCAPED_UNICODE);
$setJson = json_encode($settings, JSON_UNESCAPED_UNICODE);
?>
<div class="page-head">
  <div>
    <h1><?= $isHome ? '首页设计' : '整页设计 · ' . Str::h($design['slug']) ?>
      <span class="badge <?= $design['status'] === 'published' ? 'badge-success' : 'badge-muted' ?>" style="vertical-align:middle;font-size:12px"><?= $design['status'] === 'published' ? '已发布' : '草稿' ?></span>
    </h1>
    <div class="sub"><?= $isHome ? '首页 `/` 的整页布局（section / columns / blocks，支持条件区块）；发布后生效。' : 'section → columns → blocks 三层嵌套，拖拽组件到画布，所见即所得。' ?></div>
  </div>
  <div>
    <a class="btn" href="<?= $base ?>/page-designs">← 列表</a>
    <a class="btn" target="_blank" href="<?= $isHome ? '/' : '/design/' . Str::h($design['slug']) ?>">看前台</a>
    <?php if ($design['status'] !== 'trashed'): ?>
      <form method="post" action="<?= Str::h($base) ?>/page-designs/<?= Str::h($di) ?>/status" style="display:inline">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <input type="hidden" name="status" value="<?= $design['status'] === 'published' ? 'draft' : 'published' ?>">
        <button class="btn btn-sm" type="submit"><?= $design['status'] === 'published' ? '下线' : '发布' ?></button>
      </form>
    <?php endif; ?>
    <button type="submit" form="pd-save-form" class="btn btn-primary">保存</button>
  </div>
</div>

<div class="pd-editor">
  <!-- 左：组件库 -->
  <div class="pd-picker">
    <div class="pd-picker-title">组件库</div>
    <?php $groups = [];
    foreach (Blocks::defs() as $type => $def) {
        $groups[$def['group']][] = $type;
    }
    foreach ($groups as $gLabel => $types): ?>
      <div class="pd-picker-group"><?= Str::h($gLabel) ?></div>
      <?php foreach ($types as $type): $def = Blocks::def($type); ?>
        <button type="button" class="pd-add" data-add="<?= $type ?>" title="<?= Str::h($def['label']) ?>">
          <?= Str::h($def['label']) ?>
        </button>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </div>

  <!-- 中：画布 -->
  <div class="pd-canvas">
    <div class="pd-toolbar">
      <span class="pd-toolbar-hint">拖组件到 section · 拖 section 排序 · 点选改属性</span>
      <button type="button" class="btn btn-sm" data-pd-add-section>＋ section</button>
    </div>
    <div class="pd-canvas-viewport" id="pd-viewport">
      <div class="pd-canvas-surface" id="pd-surface">
        <form id="pd-save-form" method="post" action="<?= $base ?>/page-designs/<?= Str::h($di) ?>">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <input type="hidden" name="_rev" value="<?= (int) $design['_rev'] ?>">
          <input type="hidden" name="blocks_json" id="pd-blocks-json" value="">
          <input type="hidden" name="settings_json" id="pd-settings-json" value="">
          <input type="hidden" name="status" value="<?= Str::h($design['status']) ?>">

          <div class="pd-doc" id="pd-doc">
            <?php foreach (($doc['sections'] ?? []) as $sec): ?>
              <?php $secSettings = $sec['settings'] ?? [];
                $secStyle = '';
                if (isset($secSettings['bg'])) $secStyle .= 'background:' . $secSettings['bg'] . ';';
                if (isset($secSettings['padding'])) $secStyle .= 'padding:' . $secSettings['padding'] . ';';
                $secInnerStyle = 'max-width:' . (isset($secSettings['max_width']) ? (int)$secSettings['max_width'] : 1200) . 'px;margin:0 auto;';
                if (count($sec['columns'] ?? []) > 1) $secInnerStyle = 'display:flex;flex-wrap:wrap;' . $secInnerStyle;
              ?>
              <section class="pd-section pd-section--edit" data-pd-sec="<?= Str::h($sec['id'] ?? '') ?>" <?= $secStyle !== '' ? 'style="' . Str::h($secStyle) . '"' : '' ?>>
                <div class="pd-section-bar">
                  <span class="pd-section-label">section</span>
                  <button type="button" data-pd-del-sec>✕</button>
                </div>
                <div class="pd-section-inner" style="<?= Str::h($secInnerStyle) ?>">
                  <?php $totalW = 0;
                  foreach (($sec['columns'] ?? []) as $col) { $totalW += (int)($col['width'] ?? 1); }
                  if ($totalW === 0) $totalW = 1; ?>
                  <?php foreach (($sec['columns'] ?? []) as $col):
                    $w = max(1, min(4, (int)($col['width'] ?? 1)));
                    $pct = (int) round(($w / $totalW) * 100);
                    $colStyle = 'width:' . $pct . '%;';
                    if (isset($secSettings['gap'])) $colStyle .= 'padding:0 ' . ((int)$secSettings['gap']) . 'px;';
                  ?>
                    <div class="pd-col pd-col--<?= $w ?> pd-col--edit" data-pd-col="<?= Str::h($col['id'] ?? '') ?>" style="<?= Str::h($colStyle) ?>">
                      <div class="pd-col-bar">
                        <span>col·<?= $w ?></span>
                        <button type="button" data-pd-del-col>✕</button>
                      </div>
                      <div class="pd-col-blocks">
                        <?php foreach (($col['blocks'] ?? []) as $blk):
                          $bType = (string)($blk['type'] ?? '');
                          $bLabel = Blocks::def($bType)['label'] ?? $bType;
                          $bStyle = Blocks::styleToCss(is_array($blk['style'] ?? null) ? $blk['style'] : []);
                        ?>
                          <div class="blk-wrap pd-blk" data-pd-blk="<?= Str::h($blk['id'] ?? '') ?>" data-type="<?= Str::h($bType) ?>" <?= $bStyle !== '' ? 'style="' . Str::h($bStyle) . '"' : '' ?>>
                            <div class="pd-blk-head"><span><?= Str::h($bLabel) ?></span><button type="button" data-pd-del-blk>✕</button></div>
                            <?php echo Blocks::renderBlock($blk, []); ?>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              </section>
            <?php endforeach; ?>
          </div>

          <!-- 属性面板占位 -->
          <div class="pd-props" id="pd-props">
            <div class="pd-props-empty">点选画布中的 section / column / block 编辑属性</div>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<template id="pd-proto-section">
  <section class="pd-section pd-section--edit" data-pd-sec="">
    <div class="pd-section-bar"><span class="pd-section-label">section</span><button type="button" data-pd-del-sec>✕</button></div>
    <div class="pd-section-inner" style="max-width:1200px;margin:0 auto;"></div>
  </section>
</template>

<template id="pd-proto-col">
  <div class="pd-col pd-col--1 pd-col--edit" data-pd-col="">
    <div class="pd-col-bar"><span>col·1</span><button type="button" data-pd-del-col>✕</button></div>
    <div class="pd-col-blocks"></div>
  </div>
</template>

<script>
window.__PD = {
  designId: <?= json_encode($di) ?>,
  slug: <?= json_encode($design['slug']) ?>,
  csrf: <?= json_encode(Auth::csrf()) ?>,
  doc: <?= $docJson ?>,
  settings: <?= $setJson ?>,
  tokens: <?= json_encode($tokens) ?>,
  saveUrl: <?= json_encode($base . '/page-designs/' . $di) ?>,
};
</script>
<script src="/assets/page_design.js"></script>

<style>
.pd-editor { display: grid; grid-template-columns: 180px 1fr; gap: 12px; min-height: 600px; }
.pd-picker { background: #fff; border-radius: 8px; padding: 8px; overflow-y: auto; max-height: 700px; }
.pd-picker-title { font-weight: 600; font-size: 13px; margin-bottom: 8px; }
.pd-picker-group { font-size: 11px; color: #888; margin: 8px 0 4px; text-transform: uppercase; }
.pd-add { display: block; width: 100%; text-align: left; padding: 6px 8px; margin: 2px 0; border: 1px solid #e0e0e0; border-radius: 6px; background: #fafafa; cursor: grab; font-size: 13px; }
.pd-add:hover { background: #f0f0f0; border-color: #bbb; }
.pd-canvas { background: #f5f5f5; border-radius: 8px; overflow: auto; }
.pd-toolbar { padding: 6px 10px; background: #fff; border-bottom: 1px solid #e0e0e0; display: flex; justify-content: space-between; align-items: center; }
.pd-toolbar-hint { font-size: 12px; color: #888; }
.pd-canvas-viewport { padding: 16px; }
.pd-doc { background: #fff; border-radius: 8px; min-height: 200px; }
.pd-section { margin-bottom: 0; position: relative; }
.pd-section--edit .pd-section-bar { position: absolute; top: 0; left: 0; right: 0; height: 28px; background: rgba(0,0,0,0.06); display: flex; align-items: center; justify-content: space-between; padding: 0 8px; font-size: 11px; z-index: 10; cursor: grab; }
.pd-section--edit .pd-section-inner { padding-top: 28px; }
.pd-section-label { font-weight: 600; color: #555; }
.pd-col { position: relative; }
.pd-col--edit .pd-col-bar { position: absolute; top: 0; left: 0; right: 0; height: 22px; background: rgba(100,150,255,0.1); display: flex; align-items: center; justify-content: space-between; padding: 0 6px; font-size: 10px; z-index: 5; }
.pd-col--edit .pd-col-blocks { padding-top: 22px; }
.pd-blk { position: relative; margin: 4px 0; }
.pd-blk-head { display: flex; justify-content: space-between; align-items: center; font-size: 11px; color: #888; margin-bottom: 2px; }
.pd-blk-head button { opacity: 0; font-size: 11px; cursor: pointer; }
.pd-blk:hover .pd-blk-head button { opacity: 1; }
.pd-section--edit .pd-section-bar button, .pd-col--edit .pd-col-bar button { font-size: 11px; cursor: pointer; opacity: 0.4; }
.pd-section--edit .pd-section-bar button:hover, .pd-col--edit .pd-col-bar button:hover { opacity: 1; color: #d00; }
.pd-props { width: 200px; background: #fff; border-radius: 8px; padding: 10px; font-size: 13px; }
.pd-props-empty { color: #999; font-size: 12px; }
@media (max-width: 900px) { .pd-editor { grid-template-columns: 1fr; } .pd-picker { max-height: 200px; } }
</style>
