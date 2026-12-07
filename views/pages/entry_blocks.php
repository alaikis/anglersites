<?php
/** @var array $site @var array $entry @var array $collection @var array $blocks @var array $groups
 *  @var array $blockOptions @var array $variants @var array $opLabels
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
$__tokens = [];
try {
    if (class_exists('Templates')) {
        $__tpl = Templates::active((string) $site['id']);
        $__tokens = (array) ($__tpl['tokens'] ?? []);
    }
} catch (Throwable $__e) {
    $__tokens = [];
}
?>

<script>document.body.classList.add('blk-immersive');</script>
<div class="blk-site-head">
  <a class="brand" href="<?= Str::h($publicUrl) ?>" target="_blank" rel="noopener"><span class="brand-mark"><?= Str::h(mb_substr((string) $site['name'], 0, 1)) ?></span> <?= Str::h((string) $site['name']) ?></a>
  <a class="btn btn-sm" href="<?= Str::h($editUrl) ?>">退出沉浸</a>
</div>

<div class="card">
  <div class="row" style="justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:var(--s2)">
    <div>
      <h2 style="margin:0">页面编辑 · <?= Str::h((string) ($entry['data']['title'] ?? $entry['slug'])) ?></h2>
      <p class="muted" style="margin:var(--s1) 0 0">
        一块一块搭页面。加组件、填内容、排顺序；每个块下面那句「分身」就是它的版本钥匙，同一个位置换不同访客看不同内容。
      </p>
    </div>
    <div class="row" style="gap:var(--s2)">
      <a class="btn btn-outline btn-sm" href="<?= Str::h($editUrl) ?>">常规字段</a>
      <button class="btn btn-outline btn-sm" type="button" data-toggle-preview>预览</button>
      <span class="row" style="gap:4px" role="group" aria-label="预览宽度">
        <button class="btn btn-sm btn-outline blk-device is-active" type="button" data-device="desktop">桌面</button>
        <button class="btn btn-sm btn-outline blk-device" type="button" data-device="tablet">平板</button>
        <button class="btn btn-sm btn-outline blk-device" type="button" data-device="mobile">手机</button>
      </span>
      <button class="btn btn-sm btn-primary" type="button" data-open-canvas>整页画布</button>
      <a class="btn btn-outline btn-sm" href="<?= Str::h($publicUrl) ?>" target="_blank" rel="noopener">看前台</a>
      <a class="btn btn-outline btn-sm" href="#block-variants">组件分身</a>
    </div>
  </div>
</div>

<?php
$aiOk = (bool) ($aiReady['ok'] ?? false);
$aiPanelBase = '/admin/s/' . $site['slug'];
$aiEntryId = (string) $entry['id'];
$aiPending = $aiPending ?? [];
$aiMaterials = $aiMaterials ?? [];
?>
<section class="card ai-panel" id="ai-panel">
  <div class="card-head">
    <h3 style="margin:0">AI 助手</h3>
    <span class="badge"><?= $aiOk ? '已就绪' : ((($aiEnabled ?? false) ? '还没配好' : '未开启')) ?></span>
    <a class="btn btn-sm btn-outline" href="<?= Str::h($aiPanelBase . '/ai') ?>">设置</a>
    <a class="btn btn-sm btn-outline" href="<?= Str::h($aiPanelBase . '/ai/runs') ?>">运行记录<?= ((int) ($aiRunsCount['done'] ?? 0) > 0) ? '（' . (int) $aiRunsCount['done'] . '）' : '' ?></a>
  </div>
  <div class="card-pad">
    <?php if (!$aiOk): ?>
      <p class="muted" style="margin:0">
        <?= ($aiEnabled ?? false) ? '开关开了，但模型接口或助手还没配好，去「AI 助手」页补上就能用。' : '还没开。到「AI 助手」页打开开关、填一个模型接口，这里的按钮才动得起来。' ?>
      </p>
    <?php else: ?>
      <details class="ai-block" <?= $blocks === [] ? 'open' : '' ?>>
        <summary><strong>让 AI 写一版初稿</strong><span class="muted"> · 生成的是块，直接落在页面里，草稿状态</span></summary>
        <form method="post" action="<?= Str::h($aiPanelBase . '/entries/' . rawurlencode($aiEntryId) . '/blocks/ai') ?>" class="ai-form">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <div class="field">
            <label class="label">这页要写什么</label>
            <textarea name="subject" rows="3" placeholder="比如：秋冬钓鲈的三种打法，面向有基础的新手" required></textarea>
          </div>
          <div class="grid-2">
            <div class="field">
              <label class="label">篇幅</label>
              <select name="length">
                <option value="short">短（3-5 块）</option>
                <option value="standard" selected>标准（6-9 块）</option>
                <option value="long">长（10 块以上）</option>
              </select>
            </div>
            <div class="field">
              <label class="label">语气</label>
              <input type="text" name="tone" placeholder="比如：实在、像老钓友说话">
            </div>
          </div>
          <div class="field">
            <label class="label">大纲（可选）</label>
            <textarea name="outline" rows="3" placeholder="一行一个小标题，给了就照着写"></textarea>
          </div>
          <div class="field">
            <label class="label">参考网址（可选，一行一个）</label>
            <textarea name="ref_urls" rows="2" placeholder="https://..."></textarea>
            <p class="hint">抓到的是公开网页正文，模型只在里面找事实，不整段搬。</p>
          </div>
          <?php if ($aiMaterials !== []): ?>
            <div class="field">
              <label class="label">用哪些素材卡</label>
              <div class="ai-materials">
                <?php foreach ($aiMaterials as $m): ?>
                  <label class="ai-check">
                    <input type="checkbox" name="materials[]" value="<?= Str::h((string) $m['id']) ?>">
                    <span><?= Str::h((string) ($m['title'] !== '' ? $m['title'] : $m['kind'])) ?></span>
                    <span class="muted"><?= (int) ($m['chars'] ?? 0) ?> 字</span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
          <?php else: ?>
            <p class="hint" style="margin:0 0 var(--s2)">想让它按你的资料写？到「媒体库」把 PDF / Word / 图片传上去，点「解析成素材卡」，就会出现在这里。</p>
          <?php endif; ?>
          <div class="field">
            <label class="label">写到哪里</label>
            <label class="ai-check"><input type="radio" name="mode" value="append" checked> 接在现有块后面</label>
            <label class="ai-check"><input type="radio" name="mode" value="replace"> 替换整页（原来的块会没，谨慎）</label>
          </div>
          <div class="ai-actions">
            <button class="btn" type="submit">生成并写进页面</button>
            <span class="muted" style="font-size:12px">生成完还要点底部「保存页面」才定稿</span>
          </div>
        </form>
      </details>

      <details class="ai-block">
        <summary><strong>按这页内容生成大纲</strong><span class="muted"> · 输出 Markdown，能拿去做 PPT</span></summary>
        <form method="post" action="<?= Str::h($aiPanelBase . '/entries/' . rawurlencode($aiEntryId) . '/outline') ?>" class="ai-actions">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <button class="btn btn-outline" type="submit">生成大纲</button>
          <span class="muted" style="font-size:12px">生成后到「运行记录」里下载</span>
        </form>
      </details>
    <?php endif; ?>

    <?php if ($aiPending !== []): ?>
      <div class="ai-pending">
        <h4 style="margin:var(--s3) 0 var(--s2)">等你确认的改写建议（<?= count($aiPending) ?>）</h4>
        <?php foreach ($aiPending as $r): ?>
          <article class="ai-suggest">
            <div class="ai-suggest-head">
              <span class="badge"><?= Str::h((string) ($r['action'] ?? '建议')) ?></span>
              <span class="muted">块 <?= Str::h((string) ($r['target_ref'] ?? '')) ?> · <?= Str::h(Views::time((string) ($r['created_at'] ?? ''))) ?></span>
            </div>
            <p class="ai-suggest-text"><?= Str::h(mb_substr(trim((string) ($r['output_text'] ?? '')), 0, 400)) ?></p>
            <form method="post" action="<?= Str::h($aiPanelBase . '/blocks/ai/apply') ?>" class="ai-actions">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <input type="hidden" name="entry_id" value="<?= Str::h($aiEntryId) ?>">
              <input type="hidden" name="run_id" value="<?= Str::h((string) $r['id']) ?>">
              <button class="btn btn-sm" type="submit">采纳，写回这一块</button>
              <a class="btn btn-sm btn-outline" href="<?= Str::h($aiPanelBase . '/ai/runs') ?>">看全部</a>
            </form>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="row" style="gap:8px;align-items:center;flex-wrap:wrap">
    <strong style="font-size:13px">AI 生成块</strong>
    <select id="blk-ai-type" style="flex:0 0 170px">
      <?php foreach ($blockOptions as $opt): ?><option value="<?= Str::h((string) $opt['id']) ?>"><?= Str::h((string) $opt['label']) ?></option><?php endforeach; ?>
    </select>
    <input id="blk-ai-prompt" placeholder="描述想要的这个块，如：新品首发主视觉" style="flex:1 1 240px">
    <button type="button" class="btn btn-sm btn-primary" id="blk-ai-generate">生成并插入</button>
  </div>
</div>

<div class="blk-editor">
  <aside class="card blk-picker">
    <h3 style="margin-top:0">加个组件</h3>
    <p class="muted" style="font-size:12px">点一下加到最下面，然后拖它、改它。</p>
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
                <?php if ($vCount > 0): ?><span class="badge"><?= $vCount ?> 个版本</span><?php endif; ?>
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
              <?php foreach ((array) ($def['fields'] ?? []) as $f): ?>
                <?= Views::render('partial/block_field', [
                    'f' => $f,
                    'val' => $block['data'][(string) $f['key']] ?? '',
                    'prefix' => 'blocks[' . $uid . '][data]',
                ]) ?>
              <?php endforeach; ?>
              <p class="blk-ref-line muted">
                版本钥匙：<code><?= Str::h($ref) ?></code> · 条件分流在页面底部「组件版本」里配
              </p>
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
                  <p class="hint" style="margin:var(--s1) 0 0">点了只出建议，不直接改你的页面，回来这里确认。</p>
                </details>
              <?php endif; ?>
              </div>
            </details>
          </article>
        <?php endforeach; ?>
      </div>

      <div class="blk-savebar">
        <button class="btn" type="submit">保存页面</button>
        <span class="muted" style="font-size:12px">保存后前台立刻生效（草稿状态也只在预览里可见）</span>
      </div>
    </form>
  </section>

  <aside class="card blk-props" id="blk-props">
    <div id="blk-props-empty" class="blk-props-empty muted">点选画布中的块，在这里编辑属性与分身。</div>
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

<div class="card" id="block-variants" style="margin-top:var(--s4)">
  <h2 style="margin-top:0">组件版本（分身）</h2>

  <?php if ($variants !== []): ?>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr><th>块</th><th>版本名</th><th>命中条件</th><th>替换成</th><th>优先级</th><th>状态</th><th>操作</th></tr>
        </thead>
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
        <label class="blk-field">
          <span class="blk-field-label">作用在哪个块<em class="blk-req">必填</em></span>
          <select name="target_ref" required>
            <option value="">选一个块</option>
            <?php foreach ($blockOptions as $opt): ?>
              <option value="<?= Str::h($opt['id']) ?>"><?= Str::h($opt['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="blk-field">
          <span class="blk-field-label">版本名字<em class="blk-req">必填</em></span>
          <input type="text" name="name" placeholder="比如：手机端缩短版 / 西语版" required maxlength="60">
        </label>
      </div>

      <h4 style="margin:var(--s3) 0 var(--s1)">什么条件下命中</h4>
      <div class="row cond-row" style="gap:var(--s2);flex-wrap:wrap;margin-top:var(--s2)">
        <select name="cond[0][field]" style="flex:1 1 200px">
          <?php foreach (array_keys($sampleFields) as $fk): ?>
            <option value="<?= Str::h((string) $fk) ?>"><?= Str::h((string) $fk) ?></option>
          <?php endforeach; ?>
        </select>
        <select name="cond[0][op]" style="flex:0 0 160px">
          <?php foreach ($opLabels as $op => $ol): ?>
            <option value="<?= Str::h((string) $op) ?>"><?= Str::h((string) $ol) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="text" name="cond[0][value]" placeholder="值，多个用逗号隔开" style="flex:2 1 240px">
      </div>

      <h4 style="margin:var(--s3) 0 var(--s1)">换成什么内容</h4>
      <textarea name="payload_text" rows="4" spellcheck="false" placeholder="title=限时五折&#10;text=本周下单，周末前发走"></textarea>
      <label class="checkbox" style="margin-top:var(--s2)">
        <input type="checkbox" name="snapshot" value="1"> 以该块当前完整内容为快照（整块复制为该受众版本）
      </label>

      <div class="grid-2" style="gap:var(--s3);margin-top:var(--s3)">
        <label class="blk-field">
          <span class="blk-field-label">状态</span>
          <select name="status">
            <option value="active">启用</option>
            <option value="draft">草稿</option>
            <option value="paused">暂停</option>
          </select>
        </label>
        <label class="blk-field">
          <span class="blk-field-label">优先级（小的先看）</span>
          <input type="number" name="priority" value="100" min="1" max="999">
        </label>
      </div>

      <div class="row" style="gap:8px;margin-top:var(--s2)">
        <input id="blk-var-ai-prompt" placeholder="AI 建议：描述受众/目标（可空）" style="flex:1 1 240px">
        <button type="button" class="btn btn-sm" id="blk-var-ai">AI 建议分身</button>
      </div>

      <div class="row" style="margin-top:var(--s3)">
        <button class="btn" type="submit">创建分身</button>
      </div>
    </form>
  <?php endif; ?>
</div>

<div class="blk-site-foot"><?= Str::h((string) ($__tokens['footer_text'] ?? '')) ?></div>

<div id="blk-fp" hidden>
  <div class="blk-fp-bar">
    <strong>整页画布</strong>
    <span class="muted" style="font-size:12px">整页实时预览 · 浮层编辑</span>
    <span style="flex:1"></span>
    <a id="blk-fp-open" class="btn btn-sm" target="_blank" rel="noopener" href="<?= Str::h($previewSrc) ?>">新标签打开</a>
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

<div class="blk-preview-wrap" id="blk-preview-wrap">
  <button class="btn btn-sm blk-preview-close" type="button" data-toggle-preview>关闭预览</button>
  <iframe class="blk-preview-frame" id="blk-preview-frame" data-src="<?= Str::h($previewSrc) ?>" loading="lazy" title="整页预览"></iframe>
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
