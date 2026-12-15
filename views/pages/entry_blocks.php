<?php
/** @var array $site @var array $entry @var array $collection @var array $blocks @var array $groups
 *  @var array $blockOptions @var array $variants @var array $opLabels @var array $sampleFields
 */
$base = '/admin/s/' . $site['slug'];
$entryId = (string) $entry['id'];
$saveUrl = $base . '/entries/' . rawurlencode($entryId) . '/blocks';
$editUrl = $base . '/entries/' . rawurlencode($entryId);
$publicUrl = '/s/' . $site['slug'] . '/' . rawurlencode((string) $collection['slug']) . '/' . rawurlencode((string) $entry['slug']);
$entryPath = '/post/' . rawurlencode((string) $entry['slug']);
$__pat = (string) ($collection['url_pattern'] ?? '');
if ($__pat !== '' && str_contains($__pat, '{slug}')) {
    $entryPath = str_replace('{slug}', rawurlencode((string) $entry['slug']), $__pat);
} elseif ((string) ($collection['slug'] ?? '') === 'pages') {
    $entryPath = '/p/' . rawurlencode((string) $entry['slug']);
}
$previewSrc = '/preview/' . rawurlencode((string) $site['slug']) . $entryPath;
$varByRef = [];
$varMeta = [];
foreach ($variants as $v) {
    $varByRef[(string) ($v['target_ref'] ?? '')][] = $v;
    $varMeta[(string) ($v['target_ref'] ?? '')][] = [
        'id' => (string) $v['id'],
        'name' => (string) ($v['name'] ?? ''),
        'status' => (string) ($v['status'] ?? ''),
    ];
}
$aiOk = (bool) ($aiReady['ok'] ?? false);
$aiPanelBase = '/admin/s/' . $site['slug'];
$aiEntryId = (string) $entry['id'];
$aiPending = $aiPending ?? [];
$aiMaterials = $aiMaterials ?? [];
$entryTitle = (string) ($entry['data']['title'] ?? $entry['slug']);
?>
<div class="page-head" style="margin-bottom:var(--s3);align-items:center">
  <div class="row" style="gap:var(--s2);align-items:center">
    <a class="btn btn-sm" href="<?= Str::h($editUrl) ?>">← 返回编辑</a>
    <strong>页面编辑 · <?= Str::h($entryTitle) ?></strong>
  </div>
  <div class="row" style="gap:6px;flex-wrap:wrap;align-items:center">
    <span class="row" style="gap:4px" role="group" aria-label="预览宽度">
      <button class="btn btn-sm btn-outline blk-device is-active" type="button" data-device="desktop">桌面</button>
      <button class="btn btn-sm btn-outline blk-device" type="button" data-device="tablet">平板</button>
      <button class="btn btn-sm btn-outline blk-device" type="button" data-device="mobile">手机</button>
    </span>
    <button class="btn btn-sm btn-outline" type="button" data-open-canvas>整页预览</button>
    <a class="btn btn-sm btn-outline" href="<?= Str::h($publicUrl) ?>" target="_blank" rel="noopener">看前台</a>
    <button class="btn btn-sm btn-outline" type="button" data-fullscreen-toggle title="全屏沉浸编辑（隐藏后台壳）">全屏</button>
    <button class="btn btn-sm" type="button" id="blk-full-gen-open">一键成文</button>
    <button class="btn btn-sm btn-primary" type="submit" form="blocks-form">保存页面</button>
  </div>
</div>

<!-- 一键成文弹窗：主题 → AI 完整初稿覆盖草稿 -->
<div class="modal" id="blk-full-gen" hidden>
  <div class="modal-box" style="max-width:520px">
    <div class="modal-head"><h3>一键成文（AI 完整初稿）</h3><button class="modal-x" type="button" data-close>✕</button></div>
    <div class="modal-body">
      <div class="hint" style="margin-bottom:var(--s3)">填一句话主题，AI 直接生成完整页面初稿（大纲 + 正文块），覆盖当前草稿。成稿后逐块修改。</div>
      <form id="blk-full-gen-form" method="post">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <div class="field">
          <label>一句话主题 *</label>
          <input type="text" name="title" id="blk-full-gen-title" placeholder="例：秋季新品毛衣怎么拍更好卖" required maxlength="200">
        </div>
        <div class="grid-2">
          <div class="field">
            <label>语言（留空走站点默认）</label>
            <input type="text" name="language" id="blk-full-gen-lang" placeholder="例：ja / en" maxlength="20">
          </div>
          <div class="field">
            <label>语气 / 风格</label>
            <input type="text" name="tone" id="blk-full-gen-tone" placeholder="例：轻松活泼" maxlength="40">
          </div>
        </div>
        <div class="field">
          <label>补充要求（可选）</label>
          <textarea name="notes" id="blk-full-gen-notes" rows="3" placeholder="目标读者、重点覆盖、忌讳表达……" maxlength="2000"></textarea>
        </div>
        <button class="btn btn-primary" type="submit">生成初稿</button>
      </form>
    </div>
  </div>
</div>
<script>
(function(){
  var openBtn = document.getElementById('blk-full-gen-open');
  var modal = document.getElementById('blk-full-gen');
  if (!openBtn || !modal) return;
  openBtn.addEventListener('click', function(){ modal.hidden = false; });
  modal.addEventListener('click', function(e){ if (e.target === modal) modal.hidden = true; });
  var form = document.getElementById('blk-full-gen-form');
  form.addEventListener('submit', function(e){
    e.preventDefault();
    var title = document.getElementById('blk-full-gen-title').value.trim();
    if (title === '') { document.getElementById('blk-full-gen-title').focus(); return; }
    form.action = <?= json_encode($base . '/entries/' . rawurlencode($entryId) . '/full-generate', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    form.submit();
  });
})();
</script>

<!-- 全屏沉浸工具条（仅 body.blk-fullscreen 时显示）：返回 / 保存 / 退出全屏 / 缩放 -->
<div class="blk-fs-toolbar" id="blk-fs-toolbar" hidden>
  <a class="btn btn-sm" href="<?= Str::h($editUrl) ?>" data-fs-back>← 返回编辑</a>
  <button class="btn btn-sm btn-primary" type="submit" form="blocks-form" data-fs-save>保存</button>
  <button class="btn btn-sm btn-outline" type="button" data-fs-exit>退出全屏</button>
  <span class="row" style="gap:4px;align-items:center" role="group" aria-label="画布缩放（全屏） [data-zoom-in] [data-zoom-out]">
    <button class="btn btn-sm btn-outline" type="button" data-zoom-out title="缩小（Ctrl+滚轮）">−</button>
    <span class="muted blk-zoom-val fs-zoom-val" style="font-size:12px;min-width:40px;text-align:center">100%</span>
    <button class="btn btn-sm btn-outline" type="button" data-zoom-in title="放大（Ctrl+滚轮）">＋</button>
  </span>
  <span class="muted" style="font-size:11px">整页预览可用 · <button class="btn btn-sm btn-outline" type="button" data-open-canvas>整页预览</button></span>
</div>

<details class="card" id="ai-panel" style="margin-bottom:var(--s3)">
  <summary class="card-head" style="cursor:pointer;list-style:none">
    <h3 style="margin:0;font-size:14px">AI 助手</h3>
    <span class="badge"><?= $aiOk ? '已就绪' : ((($aiEnabled ?? false) ? '还没配好' : '未开启')) ?></span>
  </summary>
  <div class="card-pad">
    <?php if (!$aiOk): ?>
      <p class="muted" style="margin:0">未开启或未配置。到 <a href="<?= Str::h($aiPanelBase . '/ai') ?>">AI 助手</a> 页打开开关、填模型接口后可用。</p>
    <?php else: ?>
      <div class="row" style="gap:8px;align-items:center;flex-wrap:wrap">
        <strong style="font-size:13px">生成块</strong>
        <select id="blk-ai-type" style="flex:0 0 160px">
          <?php foreach ($blockOptions as $opt): ?><option value="<?= Str::h((string) $opt['id']) ?>"><?= Str::h((string) $opt['label']) ?></option><?php endforeach; ?>
        </select>
        <input id="blk-ai-prompt" placeholder="描述想要的这个块，如：新品首发主视觉" style="flex:1 1 220px">
        <button type="button" class="btn btn-sm btn-primary" id="blk-ai-generate">生成并插入</button>
      </div>

      <details class="ai-block" style="margin-top:var(--s3)">
        <summary><strong>让 AI 写整页初稿</strong><span class="muted"> · 生成块写入页面（草稿）</span></summary>
        <form method="post" action="<?= Str::h($aiPanelBase . '/entries/' . rawurlencode($aiEntryId) . '/blocks/ai') ?>" class="ai-form" style="margin-top:var(--s2)">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <div class="field"><label class="label">这页要写什么</label><textarea name="subject" rows="2" placeholder="比如：秋冬钓鲈的三种打法" required></textarea></div>
          <div class="grid-2">
            <div class="field"><label class="label">篇幅</label><select name="length"><option value="short">短</option><option value="standard" selected>标准</option><option value="long">长</option></select></div>
            <div class="field"><label class="label">语气</label><input type="text" name="tone" placeholder="实在、像老钓友说话"></div>
          </div>
          <div class="field"><label class="label">写到哪</label>
            <label class="ai-check"><input type="radio" name="mode" value="append" checked> 接在后面</label>
            <label class="ai-check"><input type="radio" name="mode" value="replace"> 替换整页</label>
          </div>
          <div class="ai-actions"><button class="btn" type="submit">生成并写进页面</button></div>
        </form>
      </details>

      <details class="ai-block">
        <summary><strong>按这页生成大纲</strong><span class="muted"> · 输出 Markdown</span></summary>
        <form method="post" action="<?= Str::h($aiPanelBase . '/entries/' . rawurlencode($aiEntryId) . '/outline') ?>" class="ai-actions" style="margin-top:var(--s2)">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <button class="btn btn-outline" type="submit">生成大纲</button>
        </form>
      </details>
    <?php endif; ?>

    <?php if ($aiPending !== []): ?>
      <div class="ai-pending">
        <h4 style="margin:var(--s3) 0 var(--s2)">待确认改写建议（<?= count($aiPending) ?>）</h4>
        <?php foreach ($aiPending as $r): ?>
          <article class="ai-suggest">
            <div class="ai-suggest-head"><span class="badge"><?= Str::h((string) ($r['action'] ?? '建议')) ?></span><span class="muted">块 <?= Str::h((string) ($r['target_ref'] ?? '')) ?></span></div>
            <p class="ai-suggest-text"><?= Str::h(mb_substr(trim((string) ($r['output_text'] ?? '')), 0, 400)) ?></p>
            <form method="post" action="<?= Str::h($aiPanelBase . '/blocks/ai/apply') ?>" class="ai-actions">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <input type="hidden" name="entry_id" value="<?= Str::h($aiEntryId) ?>">
              <input type="hidden" name="run_id" value="<?= Str::h((string) $r['id']) ?>">
              <button class="btn btn-sm" type="submit">采纳</button>
            </form>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</details>

<div class="blk-editor">
  <aside class="card blk-picker">
    <h3 style="margin-top:0">组件库</h3>
    <p class="muted" style="font-size:12px">点一下追加到末尾；也可拖到画布任意位置。</p>
    <?php foreach ($groups as $group => $items): ?>
      <div class="blk-picker-group">
        <div class="blk-picker-title"><?= Str::h((string) $group) ?></div>
        <div class="blk-picker-items">
          <?php foreach ($items as $item): ?>
            <button type="button" class="blk-picker-btn" data-add="<?= Str::h($item['type']) ?>" title="<?= Str::h($item['desc']) ?>">
              <span class="blk-picker-name"><?= Str::h($item['label']) ?></span>
            </button>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </aside>

  <section class="blk-canvas">
    <div class="row blk-canvas-toolbar" style="gap:6px;align-items:center;margin-bottom:var(--s2)">
      <span class="row" style="gap:4px" role="group" aria-label="画布缩放 [data-zoom-in] [data-zoom-out]">
        <button class="btn btn-sm btn-outline blk-canvas-toolbar" type="button" data-zoom-out title="缩小（Ctrl+滚轮）">−</button>
        <span class="muted blk-zoom-val" style="font-size:12px;min-width:40px;text-align:center">100%</span>
        <button class="btn btn-sm btn-outline blk-canvas-toolbar" type="button" data-zoom-in title="放大（Ctrl+滚轮）">＋</button>
      </span>
      <span class="row" style="gap:4px" role="group" aria-label="布局模式 [data-mode-toggle] 堆叠/自由">
        <button class="btn btn-sm btn-outline blk-canvas-toolbar" type="button" data-mode-toggle="flow" title="堆叠：块按文档流从上到下">堆叠</button>
        <button class="btn btn-sm btn-outline blk-canvas-toolbar" type="button" data-mode-toggle="free" title="自由：块可自由拖到画布任意位置">自由</button>
      </span>
      <span class="muted" style="font-size:11px">空格/中键拖 = 平移 · Ctrl+滚轮 = 缩放 · 自由模式拖 ⠿ 手柄移动块</span>
    </div>
    <div class="blk-canvas-viewport" id="blk-canvas-viewport">
      <!-- 沉浸画布：.blk-canvas-viewport 滚动视口 / .blk-canvas-surface 缩放承载层 -->
      <div class="blk-canvas-surface" id="blk-canvas-surface">
    <form method="post" action="<?= Str::h($saveUrl) ?>" id="blocks-form">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <div id="block-list" class="blk-list">
        <?php if ($blocks === []): ?>
          <div class="card blk-empty" id="block-empty">
            <strong>还没有块。</strong>
            <p class="muted" style="margin:var(--s1) 0 0">左边点一个组件开始，比如先来个「首屏横幅」。</p>
          </div>
        <?php endif; ?>
        <?php foreach ($blocks as $i => $block): ?>
          <?php
          $uid = 'k' . $i . '_' . substr(md5((string) ($block['id'] ?? (string) $i)), 0, 6);
          $def = Blocks::def((string) $block['type']);
          $ref = (string) ($block['id'] ?? '');
          $vCount = count($varByRef[$ref] ?? []);
          ?>
          <article class="card blk-item" data-type="<?= Str::h((string) $block['type']) ?>" data-uid="<?= Str::h($uid) ?>" data-ref="<?= Str::h($ref) ?>">
            <header class="blk-item-head">
              <span class="blk-item-type"><?= Str::h((string) ($def['label'] ?? $block['type'])) ?></span>
              <span class="blk-item-summary muted"><?= Str::h(Blocks::summary($block)) ?></span>
              <span class="blk-item-actions">
                <button type="button" class="btn btn-sm btn-outline blk-drag-handle" data-drag="1" title="拖动排序" aria-label="拖动排序">⠿</button>
                <?php if ($vCount > 0): ?><span class="badge"><?= $vCount ?> 版本</span><?php endif; ?>
                <button type="button" class="btn btn-sm btn-outline" data-act="up" title="上移">↑</button>
                <button type="button" class="btn btn-sm btn-outline" data-act="down" title="下移">↓</button>
                <button type="button" class="btn btn-sm btn-outline" data-act="fold" title="收起 / 展开">收起</button>
                <button type="button" class="btn btn-sm btn-outline" data-act="clone" title="复制一块">复制</button>
                <button type="button" class="btn btn-sm btn-outline blk-danger" data-act="remove" title="删掉这一块">删除</button>
              </span>
            </header>
            <div class="blk-node-visual" style="<?= Str::h(Blocks::styleToCss(is_array($block['style'] ?? null) ? $block['style'] : [])) ?>"><?= Blocks::renderBlock($block, []) ?></div>
            <details class="blk-edit">
              <summary class="blk-edit-sum">编辑内容 / 属性</summary>
              <div class="blk-item-body">
                <input type="hidden" name="blocks[<?= Str::h($uid) ?>][id]" value="<?= Str::h($ref) ?>">
                <input type="hidden" name="blocks[<?= Str::h($uid) ?>][type]" value="<?= Str::h((string) $block['type']) ?>">
                <?php $__sty = is_array($block['style'] ?? null) ? $block['style'] : []; ?>
                <?php foreach (['bg', 'color', 'font_size', 'font_family', 'line_height', 'padding', 'margin', 'radius', 'max_width', 'align'] as $sk): ?>
                  <input type="hidden" name="blocks[<?= Str::h($uid) ?>][style][<?= $sk ?>]" value="<?= Str::h((string) ($__sty[$sk] ?? '')) ?>">
                <?php endforeach; ?>
                <?php $__lay = is_array($block['layout'] ?? null) ? $block['layout'] : []; ?>
                <?php
                $__lm = (string) ($__lay['mode'] ?? '');
                $__lx = (string) ($__lay['x'] ?? '');
                $__ly = (string) ($__lay['y'] ?? '');
                $__lw = (string) ($__lay['w'] ?? '');
                $__lh = (string) ($__lay['h'] ?? '');
                $__lz = (string) ($__lay['z'] ?? '');
                ?>
                <input type="hidden" name="blocks[<?= Str::h($uid) ?>][layout][mode]" value="<?= Str::h($__lm) ?>">
                <input type="hidden" name="blocks[<?= Str::h($uid) ?>][layout][x]" value="<?= Str::h($__lx) ?>">
                <input type="hidden" name="blocks[<?= Str::h($uid) ?>][layout][y]" value="<?= Str::h($__ly) ?>">
                <input type="hidden" name="blocks[<?= Str::h($uid) ?>][layout][w]" value="<?= Str::h($__lw) ?>">
                <input type="hidden" name="blocks[<?= Str::h($uid) ?>][layout][h]" value="<?= Str::h($__lh) ?>">
                <input type="hidden" name="blocks[<?= Str::h($uid) ?>][layout][z]" value="<?= Str::h($__lz) ?>">
                <?php foreach ((array) ($def['fields'] ?? []) as $f): ?>
                  <?= Views::render('partial/block_field', [
                      'f' => $f,
                      'val' => $block['data'][(string) $f['key']] ?? '',
                      'prefix' => 'blocks[' . $uid . '][data]',
                  ]) ?>
                <?php endforeach; ?>
                <p class="blk-ref-line muted">版本钥匙：<code><?= Str::h($ref) ?></code></p>
                <?php if ($aiOk): ?>
                  <details class="blk-ai">
                    <summary>AI 改这段</summary>
                    <div class="blk-ai-actions">
                      <button type="button" class="btn btn-sm btn-outline" data-ai-act="polish" data-ai-ref="<?= Str::h($ref) ?>">润色</button>
                      <button type="button" class="btn btn-sm btn-outline" data-ai-act="expand" data-ai-ref="<?= Str::h($ref) ?>">扩写</button>
                      <button type="button" class="btn btn-sm btn-outline" data-ai-act="shorten" data-ai-ref="<?= Str::h($ref) ?>">精简</button>
                      <button type="button" class="btn btn-sm btn-outline" data-ai-act="fix" data-ai-ref="<?= Str::h($ref) ?>">校对</button>
                      <button type="button" class="btn btn-sm btn-outline" data-ai-act="tone_friendly" data-ai-ref="<?= Str::h($ref) ?>">口语点</button>
                      <button type="button" class="btn btn-sm btn-outline" data-ai-act="tone_formal" data-ai-ref="<?= Str::h($ref) ?>">正式点</button>
                      <button type="button" class="btn btn-sm btn-outline" data-ai-act="translate_en" data-ai-ref="<?= Str::h($ref) ?>">译成英文</button>
                    </div>
                  </details>
                <?php endif; ?>
              </div>
            </details>
          </article>
        <?php endforeach; ?>
      </div>

      <div class="blk-savebar">
        <button class="btn btn-primary" type="submit">保存页面</button>
        <span class="muted" style="font-size:12px">保存后前台生效</span>
      </div>
    </form>
      </div>
    </div>
  </section>

  <aside class="card blk-props" id="blk-props">
    <div id="blk-props-empty" class="blk-props-empty muted">点选画布中的块，在这里编辑属性、设计样式与分身。</div>
    <div id="blk-props-body" hidden></div>
  </aside>
</div>

<?php if ($aiOk): ?>
<form method="post" action="<?= Str::h($aiPanelBase . '/blocks/ai/rewrite') ?>" id="ai-block-form" class="ai-hidden-form">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <input type="hidden" name="entry_id" value="<?= Str::h($aiEntryId) ?>">
  <input type="hidden" name="block_id" value="">
  <input type="hidden" name="action" value="">
</form>
<?php endif; ?>

<?php foreach ($groups as $group => $items): ?>
  <?php foreach ($items as $item): ?>
    <template id="proto-<?= Str::h($item['type']) ?>">
      <article class="card blk-item" data-type="<?= Str::h($item['type']) ?>" data-uid="__UID__" data-ref="__REF__">
        <header class="blk-item-head">
          <span class="blk-item-type"><?= Str::h($item['label']) ?></span>
          <span class="blk-item-summary muted"></span>
          <span class="blk-item-actions">
            <button type="button" class="btn btn-sm btn-outline" data-act="up" title="上移">↑</button>
            <button type="button" class="btn btn-sm btn-outline" data-act="down" title="下移">↓</button>
            <button type="button" class="btn btn-sm btn-outline" data-act="fold" title="收起 / 展开">收起</button>
            <button type="button" class="btn btn-sm btn-outline" data-act="clone" title="复制一块">复制</button>
            <button type="button" class="btn btn-sm btn-outline blk-danger" data-act="remove" title="删掉这一块">删除</button>
          </span>
        </header>
        <div class="blk-item-body">
          <input type="hidden" name="blocks[__UID__][id]" value="__REF__">
          <input type="hidden" name="blocks[__UID__][type]" value="<?= Str::h($item['type']) ?>">
          <input type="hidden" name="blocks[__UID__][layout][mode]" value="flow">
          <input type="hidden" name="blocks[__UID__][layout][x]" value="">
          <input type="hidden" name="blocks[__UID__][layout][y]" value="">
          <input type="hidden" name="blocks[__UID__][layout][w]" value="">
          <input type="hidden" name="blocks[__UID__][layout][h]" value="">
          <input type="hidden" name="blocks[__UID__][layout][z]" value="">
          <?php foreach ((array) $item['fields'] as $f): ?>
            <?= Views::render('partial/block_field', [
                'f' => $f,
                'val' => '',
                'prefix' => 'blocks[__UID__][data]',
            ]) ?>
          <?php endforeach; ?>
          <p class="blk-ref-line muted">版本钥匙：<code>__REF__</code></p>
        </div>
      </article>
    </template>
  <?php endforeach; ?>
<?php endforeach; ?>

<details class="card" id="block-variants" style="margin-top:var(--s4)">
  <summary class="card-head" style="cursor:pointer;list-style:none"><h2 style="margin:0;font-size:15px">组件版本（分身）</h2></summary>
  <div class="card-pad">
    <?php if ($variants !== []): ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>块</th><th>版本名</th><th>命中条件</th><th>替换成</th><th>优先级</th><th>状态</th><th>操作</th></tr></thead>
          <tbody>
            <?php foreach ($variants as $v): ?>
              <?php
              $conds = json_decode((string) ($v['conditions_json'] ?? ''), true) ?: ['all' => []];
              $bits = [];
              foreach ((array) ($conds['all'] ?? []) as $one) {
                  $bits[] = (string) ($one['field'] ?? '') . ' ' . ($opLabels[(string) ($one['op'] ?? '')] ?? (string) ($one['op'] ?? ''));
              }
              $payload = json_decode((string) ($v['payload_json'] ?? ''), true) ?: [];
              $pbits = [];
              foreach ($payload as $pk => $pv) {
                  if (is_scalar($pv)) {
                      $s = (string) $pv;
                      $pbits[] = $pk . '=' . (mb_strlen($s) > 20 ? mb_substr($s, 0, 20) . '…' : $s);
                  }
              }
              ?>
              <tr>
                <td><code><?= Str::h((string) ($v['target_ref'] ?? '')) ?></code></td>
                <td><?= Str::h((string) $v['name']) ?><?php if ((int) ($v['is_fallback'] ?? 0) === 1): ?> <span class="badge">兜底</span><?php endif; ?></td>
                <td class="muted" style="font-size:12px"><?= Str::h($bits === [] ? '所有访问' : implode('，且 ', $bits)) ?></td>
                <td class="muted" style="font-size:12px"><?= Str::h($pbits === [] ? '不变' : implode(' · ', $pbits)) ?></td>
                <td><?= (int) ($v['priority'] ?? 100) ?></td>
                <td><?= Views::orderBadge((string) $v['status']) ?></td>
                <td>
                  <a class="btn btn-sm btn-outline" href="<?= Str::h($base) ?>/entries/<?= Str::h($entryId) ?>/blocks/variants/<?= Str::h((string) $v['id']) ?>/edit">编辑版本</a>
                  <form method="post" action="<?= Str::h($base) ?>/blocks/variants/<?= Str::h((string) $v['id']) ?>/toggle" style="display:inline">
                    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                    <input type="hidden" name="back" value="/entries/<?= Str::h($entryId) ?>/blocks">
                    <button class="btn btn-sm btn-outline" type="submit"><?= (string) $v['status'] === 'active' ? '暂停' : '启用' ?></button>
                  </form>
                  <form method="post" action="<?= Str::h($base) ?>/blocks/variants/<?= Str::h((string) $v['id']) ?>/delete" style="display:inline" onsubmit="return confirm('删掉这个版本？')">
                    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                    <input type="hidden" name="back" value="/entries/<?= Str::h($entryId) ?>/blocks">
                    <button class="btn btn-sm btn-outline blk-danger" type="submit">删除</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <?php if ($blockOptions !== []): ?>
      <h3 style="margin:var(--s4) 0 var(--s2)">新建一个组件版本</h3>
      <form method="post" action="<?= Str::h($base) ?>/blocks/variants/save">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <input type="hidden" name="entry_id" value="<?= Str::h($entryId) ?>">
        <input type="hidden" name="back" value="/entries/<?= Str::h($entryId) ?>/blocks">
        <div class="grid-2" style="gap:var(--s3)">
          <label class="blk-field"><span class="blk-field-label">作用在哪个块<em class="blk-req">必填</em></span>
            <select name="target_ref" required><option value="">选一个块</option>
              <?php foreach ($blockOptions as $opt): ?><option value="<?= Str::h($opt['id']) ?>"><?= Str::h($opt['label']) ?></option><?php endforeach; ?>
            </select>
          </label>
          <label class="blk-field"><span class="blk-field-label">版本名字<em class="blk-req">必填</em></span>
            <input type="text" name="name" placeholder="手机端缩短版 / 西语版" required maxlength="60">
          </label>
        </div>
        <h4 style="margin:var(--s3) 0 var(--s1)">什么条件下命中</h4>
        <div class="row cond-row" style="gap:var(--s2);flex-wrap:wrap;margin-top:var(--s2)">
          <select name="cond[0][field]" style="flex:1 1 200px">
            <?php foreach (array_keys($sampleFields) as $fk): ?><option value="<?= Str::h((string) $fk) ?>"><?= Str::h((string) $fk) ?></option><?php endforeach; ?>
          </select>
          <select name="cond[0][op]" style="flex:0 0 160px">
            <?php foreach ($opLabels as $op => $ol): ?><option value="<?= Str::h((string) $op) ?>"><?= Str::h((string) $ol) ?></option><?php endforeach; ?>
          </select>
          <input type="text" name="cond[0][value]" placeholder="值，多个用逗号隔开" style="flex:2 1 240px">
        </div>
        <h4 style="margin:var(--s3) 0 var(--s1)">换成什么内容</h4>
        <textarea name="payload_text" rows="3" spellcheck="false" placeholder="title=限时五折&#10;text=本周下单，周末前发走"></textarea>
        <label class="checkbox" style="margin-top:var(--s2)"><input type="checkbox" name="snapshot" value="1"> 以该块当前完整内容为快照（整块复制为该受众版本）</label>
        <div class="grid-2" style="gap:var(--s3);margin-top:var(--s3)">
          <label class="blk-field"><span class="blk-field-label">状态</span>
            <select name="status"><option value="active">启用</option><option value="draft">草稿</option><option value="paused">暂停</option></select>
          </label>
          <label class="blk-field"><span class="blk-field-label">优先级（小的先看）</span>
            <input type="number" name="priority" value="100" min="1" max="999">
          </label>
        </div>
        <div class="row" style="gap:8px;margin-top:var(--s2)">
          <input id="blk-var-ai-prompt" placeholder="AI 建议：描述受众/目标（可空）" style="flex:1 1 240px">
          <button type="button" class="btn btn-sm" id="blk-var-ai">AI 建议分身</button>
        </div>
        <div class="row" style="margin-top:var(--s3)"><button class="btn" type="submit">创建分身</button></div>
      </form>
    <?php endif; ?>
  </div>
</details>

<div id="blk-fp" hidden>
  <div class="blk-fp-bar">
    <strong>整页预览</strong>
    <span class="muted" style="font-size:12px">整页实时预览 · 浮层编辑</span>
    <span style="flex:1"></span>
    <a class="btn btn-sm" target="_blank" rel="noopener" href="<?= Str::h($previewSrc) ?>">新标签打开</a>
    <button class="btn btn-sm" type="button" data-fp-close>关闭</button>
  </div>
  <aside class="blk-fp-lib">
    <div class="blk-fp-title">组件库（点击添加）</div>
    <?php foreach ($blockOptions as $opt): ?>
      <button class="btn btn-sm btn-outline" type="button" data-fp-add="<?= Str::h((string) $opt['id']) ?>" style="width:100%;margin-bottom:6px;text-align:left"><?= Str::h((string) $opt['label']) ?></button>
    <?php endforeach; ?>
  </aside>
  <iframe id="blk-fp-frame" class="blk-fp-frame" src="<?= Str::h($previewSrc) ?>" title="整页预览"></iframe>
  <aside class="blk-fp-props">
    <div class="blk-fp-title">块（点击选中编辑）</div>
    <div id="blk-fp-list" style="font-size:12px"></div>
    <div id="blk-fp-props-mount" style="margin-top:8px"></div>
  </aside>
</div>

<script>
window.__BLK = {
  previewUrl: <?= json_encode($base . '/blocks/variants/preview', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  variants: <?= json_encode($varMeta, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  site: <?= json_encode((string) $site['slug'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  entryId: <?= json_encode($entryId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  csrf: <?= json_encode(Auth::csrf(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  generateUrl: <?= json_encode($base . '/entries/' . rawurlencode($entryId) . '/blocks/ai/generate', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  suggestUrl: <?= json_encode($base . '/blocks/variants/ai-suggest', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
  saveUrl: <?= json_encode($base . '/blocks/variants/save', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
};
</script>
<script src="<?= Str::h(Str::asset('/assets/blocks.js')) ?>"></script>
