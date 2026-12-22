<?php
/** @var array $site */ /** @var array $collection */ /** @var ?array $entry */
/** @var array $values */ /** @var ?string $error */ /** @var bool $partial */
$base = '/admin/s/' . $site['slug'];
$__slug = Settings::all((string) $site['id']);
$isNew = $entry === null;
$action = $isNew
    ? $base . '/entries/new?collection=' . rawurlencode((string) $collection['slug'])
    : $base . '/entries/' . rawurlencode((string) $entry['id']);
$rev = $isNew ? 0 : (int) $entry['rev'];
$formId = $form_id ?? ($partial ? 'drawer-form' : 'entry-form');
$inlineMeta = $inline_meta ?? $partial;
?>
<?php if (!empty($error)): ?><div class="alert alert-error"><?= Str::h($error) ?></div><?php endif; ?>
<?php if (!empty($hide_body_html)): ?><div class="hint" style="margin-bottom:var(--s2)">正文字段是原始 HTML，已由上方「元素化编辑」接管；这里不再显示，避免基础表单保存时覆盖。</div><?php endif; ?>

<form id="<?= Str::h($formId) ?>" method="post" action="<?= Str::h($action) ?>" data-slug-sep="<?= Str::h((string) ($__slug['slug_separator'] ?? '-')) ?>" data-slug-lower="<?= (($__slug['slug_lowercase'] ?? '1') !== '0') ? '1' : '0' ?>" data-slug-max="<?= (int) ($__slug['slug_max_length'] ?? 80) ?>">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <input type="hidden" name="_rev" value="<?= $rev ?>" data-rev="<?= $rev ?>">
  <input type="hidden" name="collection" value="<?= Str::h((string) $collection['slug']) ?>">

  <div class="row" style="justify-content:space-between;margin-bottom:var(--s4)">
    <div>
      <div class="muted" style="font-size:12px">内容类型</div>
      <div style="font-weight:600"><?= Str::h($collection['name']) ?></div>
    </div>
    <?php if (!$isNew): ?>
      <div style="text-align:right">
        <div class="muted" style="font-size:12px">状态</div>
        <div><?= Views::orderBadge((string) $entry['status']) ?><?= ($is_home ?? false) ? ' <span class="badge badge-success">首页</span>' : '' ?></div>
      </div>
    <?php endif; ?>
  </div>

  <div class="hint" style="margin-bottom:var(--s2)">带 <span style="color:var(--c-danger)">*</span> 的为必填；其余可按需补充。</div>
  <?php
  // 页面层级：列出本站所有页面（排除自身），供 parent 字段下拉选择
  $parentPages = [];
  if (($collection['slug'] ?? '') === 'pages') {
      $pcId = null;
      foreach (Collections::listOf((string) $site['id']) as $cc) {
          if ((string) $cc['slug'] === 'pages') { $pcId = (string) $cc['id']; break; }
      }
      if ($pcId !== null) {
          $curId = (string) ($entry['id'] ?? '');
          foreach (Db::all("SELECT id, slug, data_json FROM entries WHERE site_id = ? AND collection_id = ? AND deleted_at IS NULL ORDER BY slug ASC", [(string) $site['id'], $pcId]) as $r) {
              if ((string) $r['id'] === $curId) { continue; }
              $rd = json_decode((string) $r['data_json'], true) ?: [];
              $parentPages[] = ['slug' => (string) $r['slug'], 'title' => (string) ($rd['title'] ?? $r['slug'])];
          }
      }
  }
  $__optOpen = false; ?>
  <?php foreach ($collection['fields'] as $f): ?>
    <?php
      $name = 'f_' . $f['slug'];
      $val = $values[$f['slug']] ?? null;
      $opts = json_decode((string) $f['options_json'], true) ?: [];
      $req = (int) $f['required'] === 1;
      if (!empty($hide_body_html) && $f['slug'] === 'body' && $f['type'] === 'portableText') {
          continue;
      }
    ?>
    <?php
      $__primary = $req || ($f['slug'] === 'body');
      if ($__primary && $__optOpen) {
          $__optOpen = false;
          echo '</div></details>';
      }
      if (!$__primary && !$__optOpen) {
          $__optOpen = true;
          echo '<details class="card" style="margin:var(--s3) 0"><summary class="card-head" style="cursor:pointer;list-style:none"><h2 style="margin:0;font-size:14px">更多字段（可选，可后补）</h2></summary><div class="card-pad">';
      }
    ?>
    <div class="field<?= ($f['slug'] === 'title') ? ' field-title' : '' ?>">
      <label for="<?= Str::h($name) ?>">
        <?= Str::h($f['label']) ?>
        <span class="muted mono" style="font-weight:400;font-size:11.5px"><?= Str::h($f['slug']) ?></span>
        <?= $req ? '<span style="color:var(--c-danger)">*</span>' : '' ?>
      </label>
      <?php if ($f['type'] === 'portableText'): ?>
        <?= Views::render('partial/block_editor', ['name' => $name, 'value' => $val]) ?>
        <div class="hint">区块式编辑，可拖顺序、切类型；前台按块渲染成标题/列表/引用/图片等。</div>
      <?php elseif ($f['type'] === 'text'): ?>
        <?= Views::render('partial/rich_text', ['name' => $name, 'value' => $val]) ?>
      <?php elseif ($f['type'] === 'boolean'): ?>
        <label class="checkbox"><input type="checkbox" id="<?= Str::h($name) ?>" name="<?= Str::h($name) ?>" value="1" <?= $val ? 'checked' : '' ?>> 开启</label>
      <?php elseif ($f['type'] === 'number'): ?>
        <input type="number" id="<?= Str::h($name) ?>" name="<?= Str::h($name) ?>" value="<?= Str::h((string) ($val ?? '')) ?>" step="any" <?= $req ? 'required' : '' ?>>
      <?php elseif ($f['type'] === 'datetime'): ?>
        <input type="datetime-local" id="<?= Str::h($name) ?>" name="<?= Str::h($name) ?>" value="<?= Str::h((string) ($val ?? '')) ?>" <?= $req ? 'required' : '' ?>>
      <?php elseif ($f['type'] === 'select' || $f['type'] === 'radio' || $f['type'] === 'multi_select'): ?>
        <?php
          $choices = [];
          foreach ((array) ($opts['choices'] ?? []) as $ch) {
              if (is_array($ch)) {
                  $cv = (string) ($ch['value'] ?? '');
                  $cl = (string) ($ch['label'] ?? $cv);
              } else {
                  $cv = (string) $ch;
                  $cl = $cv;
              }
              if ($cv !== '') {
                  $choices[] = [$cv, $cl];
              }
          }
          $multiVal = is_array($val) ? $val : (is_string($val) && $val !== '' ? (json_decode($val, true) ?: array_map('trim', explode(',', $val))) : []);
          if (!is_array($multiVal)) { $multiVal = []; }
        ?>
        <?php if ($f['type'] === 'select'): ?>
          <select id="<?= Str::h($name) ?>" name="<?= Str::h($name) ?>" <?= $req ? 'required' : '' ?>>
            <option value="">— 请选择 —</option>
            <?php foreach ($choices as [$cv, $cl]): ?>
              <option value="<?= Str::h($cv) ?>" <?= (string) $val === $cv ? 'selected' : '' ?>><?= Str::h($cl) ?></option>
            <?php endforeach; ?>
          </select>
        <?php elseif ($f['type'] === 'radio'): ?>
          <div class="radio-group" role="radiogroup">
            <?php foreach ($choices as [$cv, $cl]): ?>
              <label class="checkbox"><input type="radio" name="<?= Str::h($name) ?>" value="<?= Str::h($cv) ?>" <?= (string) $val === $cv ? 'checked' : '' ?>> <?= Str::h($cl) ?></label>
            <?php endforeach; ?>
            <?php if ($choices === []): ?><span class="muted" style="font-size:12px">该字段尚未配置选项</span><?php endif; ?>
          </div>
        <?php else: ?>
          <input type="hidden" name="<?= Str::h($name) ?>[]" value="">
          <div class="check-group" role="group">
            <?php foreach ($choices as [$cv, $cl]): ?>
              <label class="checkbox"><input type="checkbox" name="<?= Str::h($name) ?>[]" value="<?= Str::h($cv) ?>" <?= in_array((string) $cv, array_map('strval', $multiVal), true) ? 'checked' : '' ?>> <?= Str::h($cl) ?></label>
            <?php endforeach; ?>
            <?php if ($choices === []): ?><span class="muted" style="font-size:12px">该字段尚未配置选项</span><?php endif; ?>
          </div>
        <?php endif; ?>
      <?php elseif ($f['slug'] === 'parent' && ($collection['slug'] ?? '') === 'pages'): ?>
        <select id="<?= Str::h($name) ?>" name="<?= Str::h($name) ?>">
          <option value="">无（顶级页面）</option>
          <?php foreach ($parentPages as $pp): ?>
            <option value="<?= Str::h($pp['slug']) ?>" <?= (string) $val === $pp['slug'] ? 'selected' : '' ?>><?= Str::h($pp['title']) ?> (<?= Str::h($pp['slug']) ?>)</option>
          <?php endforeach; ?>
        </select>
        <div class="hint">选择父页面形成层级；不能选自己。</div>
      <?php elseif ($f['type'] === 'json'): ?>
        <textarea id="<?= Str::h($name) ?>" name="<?= Str::h($name) ?>" rows="6" spellcheck="false"><?= Str::h(is_string($val) ? $val : json_encode($val, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></textarea>
      <?php else: ?>
        <input type="text" id="<?= Str::h($name) ?>" name="<?= Str::h($name) ?>" value="<?= Str::h((string) ($val ?? '')) ?>" <?= $req ? 'required' : '' ?>>
        <?php if ($f['type'] === 'media'): ?><div class="hint">填媒体库里的媒体 ID，或用媒体库页面复制。</div><?php endif; ?>
        <?php if ($f['type'] === 'reference'): ?><div class="hint">填目标文章的 ID 或 slug。</div><?php endif; ?>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if ($__optOpen): ?></div></details><?php endif; ?>

  <div class="hint" style="margin:var(--s2) 0">确定好内容后：保存草稿不发布；保存并发布即刻上线。</div>

  <?php if (empty($external_actions)): ?>
  <?php if ($partial): ?>
    <div class="save-bar" style="margin:0 calc(var(--s5) * -1) calc(var(--s5) * -1);padding:var(--s3) var(--s5)">
      <span class="meta"><?= $isNew ? '新建后进入草稿' : 'rev=' . $rev ?></span>
      <div class="row" style="gap:var(--s2);align-items:center">
        <a class="btn btn-sm" href="<?= Str::h($action) ?>">打开完整编辑页</a>
        <button class="btn" type="submit" name="publish_now" value="0">保存草稿</button>
        <button class="btn btn-primary" type="submit" name="publish_now" value="1">保存并发布</button>
      </div>
    </div>
  <?php else: ?>
    <div class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:center">
      <button class="btn" type="submit" name="publish_now" value="0">保存草稿</button>
      <button class="btn btn-primary" type="submit" name="publish_now" value="1">保存并发布</button>
      <a class="btn" href="<?= Str::h($base) ?>/entries?collection=<?= Str::h((string) $collection['slug']) ?>">返回列表</a>
    </div>
  <?php endif; ?>
  <?php endif; ?>

  <?php $seoSrc = (isset($entry) && is_array($entry)) ? ($entry['seo'] ?? []) : []; ?>
  <details class="card" style="margin-top:var(--s4)">
    <summary class="card-head" style="cursor:pointer;list-style:none"><h2 style="margin:0;font-size:14px">SEO / 分享（可选）</h2><span class="muted" style="font-size:12.5px">留空则用站点默认，点此展开</span></summary>
    <div class="card-pad">
      <div class="field">
        <label for="seo-title">SEO 标题</label>
        <input type="text" id="seo-title" name="seo_title" value="<?= Str::h((string) ($seoSrc['seo_title'] ?? '')) ?>" placeholder="留空用内容标题">
      </div>
      <div class="field">
        <label for="seo-desc">SEO 描述</label>
        <textarea id="seo-desc" name="seo_description" rows="2" placeholder="留空用摘要/站点描述"><?= Str::h((string) ($seoSrc['seo_description'] ?? '')) ?></textarea>
      </div>
      <div class="grid-2">
        <div class="field">
          <label for="seo-og">社交图</label>
          <input type="text" id="seo-og" name="og_image_ref" value="<?= Str::h((string) ($seoSrc['og_image_ref'] ?? '')) ?>" placeholder="图片绝对 URL 或路径">
        </div>
        <div class="field">
          <label for="seo-canonical">Canonical</label>
          <input type="text" id="seo-canonical" name="canonical" value="<?= Str::h((string) ($seoSrc['canonical'] ?? '')) ?>" placeholder="留空自动生成">
        </div>
      </div>
      <label class="checkbox"><input type="checkbox" name="noindex" value="1" <?= !empty($seoSrc['noindex']) ? 'checked' : '' ?>> 禁止搜索引擎收录此页</label>
    </div>
  </details>
</form>

<?php if (!$isNew && $inlineMeta): ?>
<div class="card" style="margin-top:var(--s5)">
  <div class="card-head">
    <h2>字段结构</h2>
    <span class="muted" style="font-size:12.5px">改了立刻生效，不用回到内容类型菜单</span>
  </div>
  <div class="card-pad">
    <form id="entry-fields-form" method="post" action="<?= Str::h($base) ?>/collections/<?= Str::h((string) $collection['id']) ?>">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <?= Views::render('partial/field_editor', ['rows' => $collection['fields'], 'types' => $types ?? []]) ?>
      <button class="btn btn-sm btn-primary" type="submit" style="margin-top:var(--s3)">保存字段结构</button>
    </form>
  </div>
</div>

<div class="card" style="margin-top:var(--s5)">
  <div class="card-head"><h2>版本信息</h2></div>
  <div class="card-pad" style="font-size:13px">
    <div class="row" style="justify-content:space-between"><span class="muted">文章 ID</span><span class="mono"><?= Str::h((string) $entry['id']) ?></span></div>
    <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">创建时间</span><span><?= Views::time((string) $entry['created_at']) ?></span></div>
    <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">最近更新</span><span><?= Views::time((string) $entry['updated_at']) ?></span></div>
    <div class="row" style="justify-content:space-between;margin-top:6px"><span class="muted">修订号</span><span class="mono"><?= $rev ?></span></div>
  </div>
</div>
<?php endif; ?>
