<?php
/** @var array $site @var ?array $collection @var array $collections @var array $list @var string $q @var string $status @var array $counts @var array $variants @var array $souls @var ?string $home_id */
$base = '/admin/s/' . $site['slug'];
$variants = $variants ?? [];
$souls = $souls ?? [];
$home_id = $home_id ?? null;
$from = (string) ($from ?? '');
$to = (string) ($to ?? '');
$term = (string) ($term ?? '');
$q = (string) ($q ?? '');
$termsMap = $termsMap ?? [];
$termOptions = $termOptions ?? [];
$parentMap = $parentMap ?? [];
$treeMode = $treeMode ?? false;
$pageTree = $pageTree ?? [];

$colSlug = (string) ($collection['slug'] ?? '');
$listPath = $base . '/' . ($colSlug === 'pages' ? 'pages' : ($colSlug === 'posts' ? 'posts' : 'entries'));
$items = (array) ($list['items'] ?? []);
$total = (int) ($list['total'] ?? 0);
// WordPress 式命名：posts=文章、pages=页面，其余用集合名
$pageLabel = $colSlug === 'pages' ? '页面' : ($colSlug === 'posts' ? '文章' : (string) ($collection['name'] ?? '内容'));
$newLabel = '新建' . ($colSlug === 'pages' ? '页面' : '文章');

$counts = (array) ($counts ?? []);
$status = (string) ($status ?? '');
$isTrash = $status === 'trashed';
$curStatus = ($status === 'all') ? '' : $status;

$tabs = [
    ''          => ['label' => '全部',   'n' => (int) ($counts['all'] ?? 0)],
    'published' => ['label' => '已发布', 'n' => (int) ($counts['published'] ?? 0)],
    'draft'     => ['label' => '草稿',   'n' => (int) ($counts['draft'] ?? 0)],
    'trashed'   => ['label' => '回收站', 'n' => (int) ($counts['trashed'] ?? 0)],
];
$tabHref = static function (string $s) use ($listPath, $colSlug, $treeMode, $q, $from, $to, $term): string {
    $params = ['collection' => $colSlug];
    if ($s !== '') { $params['status'] = $s; }
    if ($treeMode) { $params['tree'] = '1'; }
    foreach (['q' => $q, 'term' => $term, 'from' => $from, 'to' => $to] as $k => $v) {
        if ((string) $v !== '') { $params[$k] = (string) $v; }
    }
    return $listPath . '?' . http_build_query($params);
};

// 每条内容挂了几个版本 —— 列表里直接看出来
$variantCount = [];
foreach ($variants as $v) {
    if (!empty($v['deleted_at'])) {
        continue;
    }
    $eid = (string) ($v['entry_id'] ?? '');
    if ($eid !== '') {
        $variantCount[$eid] = ($variantCount[$eid] ?? 0) + 1;
    }
}
// 内联展开用：按条目归组，再按受众条件组分组
$soulIndex = [];
foreach ($souls as $s) {
    $soulIndex[(string) $s['id']] = $s;
}
$variantsByEntry = [];
foreach ($variants as $v) {
    if (!empty($v['deleted_at'])) {
        continue;
    }
    $eid = (string) ($v['entry_id'] ?? '');
    if ($eid !== '') {
        $variantsByEntry[$eid][] = $v;
    }
}
$targetLabels = ['entry' => '整篇', 'block' => '区块', 'tag' => '标签', 'field' => '字段', 'menu' => '菜单'];
$colCount = 6 + ($colSlug === 'pages' ? 1 : 0);
?>
<div class="page-head">
  <div>
    <h1 style="margin:0 0 var(--s2)"><?= Str::h($pageLabel) ?></h1>
    <div class="sub">
      <?= Str::h((string) ($collection['name'] ?? '内容类型')) ?> · 共 <?= $total ?> 条 ·
      草稿和线上版本分开存，发布后才对外可见
    </div>
  </div>
  <div class="row" style="gap:var(--s2);flex-wrap:wrap">
    <?php if ($colSlug === 'pages'): ?>
      <a class="btn btn-sm" href="<?= Str::h($listPath) ?><?= $treeMode ? '' : '?tree=1' ?>"><?= $treeMode ? '列表视图' : '层级视图' ?></a>
    <?php endif; ?>
    <?php
      $filterActive = $q !== '' || $from !== '' || $to !== '' || $term !== '' || ($status !== '' && $status !== 'all');
      $btnCount = $filterActive ? (int) ($filteredPendingCount ?? 0) : (int) ($pendingCount ?? 0);
    ?>
    <?php if ($btnCount > 0): ?>
      <form method="post" action="<?= Str::h($base) ?>/entries/publish-dirty" style="margin:0"
            onsubmit="return confirm('发布当前筛选里所有「有未发布改动」的已发布条目？')">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <input type="hidden" name="collection" value="<?= Str::h($colSlug) ?>">
        <?php if ($filterActive): ?>
          <input type="hidden" name="q" value="<?= Str::h($q) ?>">
          <input type="hidden" name="status" value="<?= Str::h($status) ?>">
          <input type="hidden" name="from" value="<?= Str::h($from) ?>">
          <input type="hidden" name="to" value="<?= Str::h($to) ?>">
          <input type="hidden" name="term" value="<?= Str::h($term) ?>">
        <?php endif; ?>
        <button class="btn btn-sm btn-primary" type="submit">
          <?= $filterActive ? '发布当前筛选的改动' : '发布全部改动' ?>（<?= $btnCount ?>）
        </button>
      </form>
    <?php endif; ?>
    <a class="btn" href="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($colSlug) ?>&amp;partial=1"
       data-drawer="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($colSlug) ?>&amp;partial=1"
       data-title="快速新建">快速新建</a>
    <a class="btn btn-primary" href="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($colSlug) ?>"><?= Str::h($newLabel) ?></a>
  </div>
</div>

<div class="card" style="margin-top:var(--s4)">
  <div class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:center;padding:10px 14px">
    <div class="row" style="gap:2px;flex-wrap:wrap;align-items:center;font-size:13px">
      <?php $__first = true; foreach ($tabs as $s => $t): ?>
        <?php if (!$__first): ?><span class="muted" style="opacity:.4;margin:0 2px">|</span><?php endif; $__first = false; ?>
        <a href="<?= Str::h($tabHref($s)) ?>" style="padding:4px 8px;text-decoration:none;<?= $curStatus === $s ? 'color:var(--c-primary);font-weight:700' : 'color:var(--c-muted)' ?>">
          <?= Str::h($t['label']) ?> <span class="muted">(<?= (int) $t['n'] ?>)</span>
        </a>
      <?php endforeach; ?>
    </div>
    <form method="get" action="<?= Str::h($listPath) ?>" class="row" style="gap:6px;margin-left:auto;align-items:center;flex-wrap:wrap">
      <input type="hidden" name="collection" value="<?= Str::h($colSlug) ?>">
      <?php if ($treeMode): ?><input type="hidden" name="tree" value="1"><?php endif; ?>
      <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= Str::h($status) ?>"><?php endif; ?>
      <?php if ($term !== ''): ?><input type="hidden" name="term" value="<?= Str::h($term) ?>"><?php endif; ?>
      <?php if ($from !== ''): ?><input type="hidden" name="from" value="<?= Str::h($from) ?>"><?php endif; ?>
      <?php if ($to !== ''): ?><input type="hidden" name="to" value="<?= Str::h($to) ?>"><?php endif; ?>
      <input class="input" type="search" name="q" value="<?= Str::h($q) ?>" placeholder="搜索<?= Str::h($pageLabel) ?>…" style="min-width:170px">
      <button class="btn btn-sm" type="submit">搜索</button>
      <button type="button" class="btn btn-sm" onclick="(function(d){d.open=!d.open;})(document.getElementById('adv-filter'))">筛选 ▾</button>
    </form>
  </div>
  <details id="adv-filter" style="border-top:1px solid var(--c-border)" <?= ($from !== '' || $to !== '' || $term !== '' || $q !== '') ? 'open' : '' ?>>
    <summary style="cursor:pointer;font-weight:600;font-size:13px;padding:8px 14px;list-style:none">高级筛选（分类 / 更新日期）</summary>
    <form method="get" action="<?= Str::h($listPath) ?>" class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:center;padding:0 14px 12px">
      <input type="hidden" name="collection" value="<?= Str::h($colSlug) ?>">
      <?php if ($treeMode): ?><input type="hidden" name="tree" value="1"><?php endif; ?>
      <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= Str::h($status) ?>"><?php endif; ?>
      <input type="hidden" name="q" value="<?= Str::h($q) ?>">
      <select name="term" style="width:auto">
        <option value="">全部分类/标签</option>
        <?php foreach ($termOptions as $tm): ?>
          <option value="<?= Str::h((string) $tm['id']) ?>" <?= $term === (string) $tm['id'] ? 'selected' : '' ?>><?= Str::h((string) $tm['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="date" name="from" value="<?= Str::h($from) ?>" style="width:auto" title="更新日 起">
      <input type="date" name="to" value="<?= Str::h($to) ?>" style="width:auto" title="更新日 止">
      <button class="btn btn-sm btn-primary" type="submit">应用</button>
      <?php if ($from !== '' || $to !== '' || $term !== '' || $q !== ''): ?>
        <a class="btn btn-sm" href="<?= Str::h($listPath) ?>?collection=<?= Str::h($colSlug) ?><?= $status !== '' ? '&status=' . rawurlencode($status) : '' ?>">清除</a>
      <?php endif; ?>
    </form>
  </details>
</div>

<?php if ($treeMode): ?>
<div class="card" style="margin-top:var(--s3)">
  <div class="card-head">
    <h2>页面层级</h2>
    <span class="muted" style="font-size:12.5px">拖动某行到另一页＝设为其子页；拖到顶部「顶级」区＝设为顶级；点 ▾/▸ 折叠子页</span>
  </div>
  <div class="card-pad" style="overflow-x:auto">
    <?php if (!$pageTree): ?>
      <div class="empty">没有符合筛选条件的页面。</div>
    <?php else: ?>
    <div id="ptree-top" class="muted" style="border:1px dashed var(--c-border);border-radius:8px;padding:8px 12px;margin-bottom:10px;text-align:center;font-size:12.5px">↑ 拖到这里设为「顶级页面」</div>
    <table style="width:100%">
      <tbody>
      <?php
        $childMap = [];
        foreach ($pageTree as $row) {
            $pp0 = trim((string) ($row['_parent'] ?? ''));
            if ($pp0 !== '') { $childMap[$pp0] = ($childMap[$pp0] ?? 0) + 1; }
        }
        foreach ($pageTree as $row):
            $slug = (string) $row['slug'];
            $rid = (string) $row['id'];
            $ptitle = (string) ($row['_title'] ?? $slug);
            $parent = trim((string) ($row['_parent'] ?? ''));
            $depth = (int) ($row['_depth'] ?? 0);
            $hasKids = isset($childMap[$slug]);
            $pub = (string) ($row['status'] ?? '') === 'published';
      ?>
        <tr class="ptree-row" data-id="<?= Str::h($rid) ?>" data-slug="<?= Str::h($slug) ?>" data-parent="<?= Str::h($parent) ?>">
          <td style="text-align:left;padding:6px 8px">
            <span class="ptree-grip" data-slug="<?= Str::h($slug) ?>" title="按住拖动改父级" style="cursor:grab;touch-action:none;user-select:none;margin-right:4px;color:var(--c-muted)">⠿</span>
            <span style="display:inline-block;width:<?= $depth * 22 ?>px"></span>
            <?php if ($hasKids): ?>
              <button type="button" class="btn btn-sm ptree-toggle" data-slug="<?= Str::h($slug) ?>" data-open="1">▾</button>
            <?php else: ?>
              <span style="display:inline-block;width:30px"></span>
            <?php endif; ?>
            <strong><?= Str::h($ptitle) ?></strong>
            <span class="mono muted" style="font-size:12px">/<?= Str::h($slug) ?></span>
            <?php if ($pub): ?><span class="badge badge-success">已发布</span><?php else: ?><span class="badge badge-warn">草稿</span><?php endif; ?>
          </td>
          <td style="text-align:right;white-space:nowrap">
            <button type="button" class="btn btn-sm ptree-move" data-id="<?= Str::h($rid) ?>" data-dir="up" title="上移">↑</button>
            <button type="button" class="btn btn-sm ptree-move" data-id="<?= Str::h($rid) ?>" data-dir="down" title="下移">↓</button>
            <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($rid) ?>" title="块编辑器">编辑</a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>
<script>
(function(){
  var csrf = <?= json_encode(Auth::csrf()) ?>;
  var base = <?= json_encode($base) ?>;
  var rows = Array.prototype.slice.call(document.querySelectorAll('.ptree-row'));
  function bySlug(s){ for (var i=0;i<rows.length;i++){ if (rows[i].getAttribute('data-slug')===s) return rows[i]; } return null; }
  function descendants(slug){ var out=[]; rows.forEach(function(r){ if (r.getAttribute('data-parent')===slug){ out.push(r); out = out.concat(descendants(r.getAttribute('data-slug'))); } }); return out; }
  document.querySelectorAll('.ptree-toggle').forEach(function(b){
    b.addEventListener('click', function(e){ e.stopPropagation(); var slug=b.getAttribute('data-slug'); var open=b.getAttribute('data-open')!=='0'; var kids=descendants(slug); kids.forEach(function(r){ r.style.display = open?'none':'table-row'; }); b.setAttribute('data-open', open?'0':'1'); b.textContent = open?'▸':'▾'; });
  });
  function post(url, data){
    var fd = new URLSearchParams(); fd.set('_csrf', csrf); for (var k in data) { fd.set(k, data[k]); }
    return fetch(base + url, {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd.toString(), credentials:'same-origin'}).then(function(r){ return r.json(); });
  }
  function setParent(slug, parent){
    var r = bySlug(slug); if (!r) return; var id = r.getAttribute('data-id');
    post('/entries/' + encodeURIComponent(id) + '/parent', {parent: parent}).then(function(d){ if (d && d.ok) { location.reload(); } else { alert((d && d.error) || '保存失败'); } }).catch(function(){ alert('网络错误'); });
  }
  // 上移/下移（同级 sort）
  document.querySelectorAll('.ptree-move').forEach(function(b){
    b.addEventListener('click', function(e){ e.stopPropagation(); var id=b.getAttribute('data-id'); var dir=b.getAttribute('data-dir');
      post('/entries/' + encodeURIComponent(id) + '/move', {dir: dir}).then(function(d){ if (d && d.ok) { location.reload(); } else { alert((d && d.error) || '移动失败'); } }).catch(function(){ alert('网络错误'); }); });
  });
  // 抓握柄指针拖动改父级（鼠标 + 触屏，不劫持页面滚动）
  var dragSlug=null, dragging=false, startY=0, hoverEl=null;
  function clearHover(){ if (hoverEl) { hoverEl.style.outline=''; hoverEl=null; } }
  function targetAt(x,y){ var el=document.elementFromPoint(x,y); return el ? el.closest('.ptree-row, #ptree-top') : null; }
  document.querySelectorAll('.ptree-grip').forEach(function(g){
    g.addEventListener('pointerdown', function(e){ e.preventDefault(); dragSlug=g.getAttribute('data-slug'); dragging=false; startY=e.clientY; try { g.setPointerCapture(e.pointerId); } catch(_){} });
  });
  document.addEventListener('pointermove', function(e){
    if (dragSlug===null) return;
    if (!dragging && Math.abs(e.clientY-startY) > 6) { dragging=true; }
    if (!dragging) return;
    var t=targetAt(e.clientX,e.clientY);
    if (t!==hoverEl) { clearHover(); hoverEl=t; if (hoverEl) { hoverEl.style.outline='2px dashed var(--c-primary)'; } }
  });
  document.addEventListener('pointerup', function(e){
    if (dragSlug===null) return;
    var slug=dragSlug; dragSlug=null; var was=dragging; dragging=false; clearHover();
    if (!was) return;
    var t=targetAt(e.clientX,e.clientY);
    if (!t) return;
    if (t.id==='ptree-top') { setParent(slug,''); return; }
    var target=t.getAttribute('data-slug');
    if (!target || target===slug) return;
    var rect=t.getBoundingClientRect();
    var before = (e.clientY - rect.top) < rect.height * 0.3;
    if (before) { reorder(slug, target, 'before'); } else { setParent(slug, target); }
  });
  function reorder(slug, ref, pos){
    var r = bySlug(slug); if (!r) return; var id = r.getAttribute('data-id');
    post('/entries/' + encodeURIComponent(id) + '/reorder', {ref: ref, pos: pos}).then(function(d){ if (d && d.ok) { location.reload(); } else { alert((d && d.error) || '排序失败'); } }).catch(function(){ alert('网络错误'); });
  }
})();
</script>
<?php else: ?>
<?php if ($items): ?>
<form id="bulk-form" method="post" action="<?= Str::h($base) ?>/entries/bulk">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <input type="hidden" name="collection" value="<?= Str::h($colSlug) ?>">
</form>
<div class="card" style="margin-top:var(--s3)">
  <div class="row" style="gap:var(--s2);align-items:center;flex-wrap:wrap">
    <select class="input" name="bulk_action" form="bulk-form" style="min-width:150px">
      <?php if ($isTrash): ?>
        <option value="restore">恢复</option>
        <option value="delete">永久删除</option>
      <?php else: ?>
        <option value="trash">移到回收站</option>
        <option value="publish">发布（含未发布改动）</option>
        <option value="unpublish">转为草稿</option>
      <?php endif; ?>
    </select>
    <button class="btn btn-sm" type="submit" form="bulk-form"
            onclick="return confirm('对选中的条目执行批量操作？')">应用</button>
    <span class="muted" style="font-size:12.5px">勾选左侧复选框后批量处理</span>
  </div>
</div>
<?php endif; ?>

<div class="card" style="margin-top:var(--s3)">
  <?php if (!$items): ?>
    <div class="empty"><?= $isTrash ? '回收站是空的。' : ('还没有' . Str::h($pageLabel) . '。点右上角「' . Str::h($newLabel) . '」开第一条。') ?></div>
  <?php else: ?>
    <table style="width:100%">
      <thead>
        <tr>
          <th style="width:32px"><input type="checkbox" form="bulk-form" onclick="toggleAllEntries(this)" title="全选"></th>
          <th style="text-align:left"><?= Str::h($pageLabel) ?></th>
          <th style="text-align:left">分类/标签</th>
          <?php if ($colSlug === 'pages'): ?><th style="text-align:left">父页面</th><?php endif; ?>
          <th style="text-align:left">状态</th>
          <th style="text-align:left">更新</th>
          <th style="text-align:right">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($items as $e):
          $data = json_decode((string) ($e['data_json'] ?? '{}'), true) ?: [];
          $title = (string) ($data['title'] ?? $e['slug']);
          $eid = (string) $e['id'];
          $isHome = $home_id !== null && (string) $home_id === $eid;
          $published = (string) ($e['status'] ?? '') === 'published';
          $pending = (string) ($e['draft_json'] ?? '') !== '' && (string) ($e['draft_json'] ?? '') !== (string) ($e['data_json'] ?? '');
          $vc = (int) ($variantCount[$eid] ?? 0);
          $bySoul = [];
          foreach ($variantsByEntry[$eid] ?? [] as $ev) {
              $bySoul[(string) ($ev['soul_id'] ?? '')][] = $ev;
          }
          $ordered = [];
          foreach ($souls as $s) {
              $sk = (string) $s['id'];
              if (isset($bySoul[$sk])) { $ordered[$sk] = $bySoul[$sk]; unset($bySoul[$sk]); }
          }
          foreach ($bySoul as $sk => $rows) { $ordered[(string) $sk] = $rows; }
      ?>
        <tr>
          <td><input type="checkbox" name="ids[]" value="<?= Str::h($eid) ?>" form="bulk-form"></td>
          <td>
            <?php
              $indent = '';
              if ($colSlug === 'pages') {
                  $depth = 0;
                  $pp = trim((string) ($data['parent'] ?? ''));
                  $guard = 0;
                  while ($pp !== '' && isset($parentMap[$pp]) && $guard < 20) {
                      $depth++;
                      $pp = trim((string) ($parentMap[$pp] ?? ''));
                      $guard++;
                      if ($pp === (string) $e['slug']) { break; }
                  }
                  if ($depth > 0) { $indent = str_repeat('— ', min($depth, 8)); }
              }
            ?>
            <strong><?= $indent !== '' ? '<span class="muted">' . $indent . '</span>' : '' ?><?= Str::h($title) ?></strong>
            <?php if ($isHome): ?><span class="badge badge-success">首页</span><?php endif; ?>
            <div class="mono muted" style="font-size:12px">/<?= Str::h((string) $e['slug']) ?></div>
          </td>
          <td>
            <?php $ts = $termsMap[$eid] ?? []; ?>
            <?php if ($ts): foreach ($ts as $tm): ?><span class="badge badge-muted" style="margin:0 4px 4px 0"><?= Str::h((string) $tm['name']) ?></span><?php endforeach; else: ?><span class="muted">—</span><?php endif; ?>
          </td>
          <?php if ($colSlug === 'pages'): ?>
            <?php $parent = trim((string) ($data['parent'] ?? '')); ?>
            <td class="muted mono" style="font-size:12px"><?= $parent !== '' ? Str::h($parent) : '<span class="muted">—</span>' ?></td>
          <?php endif; ?>
          <td>
            <?php if ($published): ?>
              <span class="badge badge-success">已发布</span>
            <?php else: ?>
              <span class="badge badge-warn">草稿</span>
            <?php endif; ?>
            <?php if ($pending): ?><span class="badge badge-warn">有未发布改动</span><?php endif; ?>
          </td>
          <td class="muted mono" style="font-size:12px"><?= Str::h((string) ($e['updated_at'] ?? '')) ?></td>
          <td style="text-align:right">
            <?php if ($isTrash): ?>
              <div class="row" style="gap:var(--s2);justify-content:flex-end;flex-wrap:wrap">
                <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/restore">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm btn-primary" type="submit">恢复</button>
                </form>
                <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/hard-delete">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm" type="submit" onclick="return confirm('永久删除后不可恢复，确定？')">永久删除</button>
                </form>
              </div>
            <?php else: ?>
              <div class="row" style="gap:var(--s2);justify-content:flex-end;flex-wrap:wrap;align-items:center">
                <details class="row-more" style="position:relative">
                  <summary class="btn btn-sm" style="list-style:none;cursor:pointer" title="更多操作">更多 ▾</summary>
                  <div class="row-more-menu">
                    <?php if ($pending): ?>
                      <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/publish">
                        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                        <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                        <button type="submit">发布改动</button>
                      </form>
                    <?php endif; ?>
                    <?php if ($published): ?>
                      <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/unpublish">
                        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                        <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                        <button type="submit">转为草稿</button>
                      </form>
                    <?php else: ?>
                      <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/publish">
                        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                        <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                        <button type="submit">发布</button>
                      </form>
                    <?php endif; ?>
                    <?php if ($isHome): ?>
                      <form method="post" action="<?= Str::h($base) ?>/home/clear">
                        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                        <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                        <button type="submit">取消首页</button>
                      </form>
                    <?php elseif ($colSlug === 'pages'): ?>
                      <form method="post" action="<?= Str::h($base) ?>/home">
                        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                        <input type="hidden" name="entry_id" value="<?= Str::h($eid) ?>">
                        <input type="hidden" name="back" value="/entries?collection=<?= Str::h($colSlug) ?>">
                        <button type="submit">设为首页</button>
                      </form>
                    <?php endif; ?>
                    <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/delete">
                      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                      <button type="submit" onclick="return confirm('移到回收站？')">移到回收站</button>
                    </form>
                    <form method="get" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>?basic=1" style="margin:0">
                      <button type="submit">基础</button>
                    </form>
                    <form method="get" action="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/variants" style="margin:0">
                      <button type="submit"><?= $vc > 0 ? '管理变体' : '配变体' ?></button>
                    </form>
                  </div>
                </details>
                <?php if ($vc > 0): ?>
                  <button class="btn btn-sm" type="button" data-ev-toggle="ev-<?= Str::h($eid) ?>"
                          data-count="<?= $vc ?>" aria-expanded="false"
                          aria-controls="ev-<?= Str::h($eid) ?>">变体 <?= $vc ?> ▾</button>
                <?php endif; ?>
                <a class="btn btn-sm btn-primary" href="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>" title="Elementor 式块编辑器">编辑</a>
              </div>
            <?php endif; ?>
          </td>
        </tr>
        <?php if ($ordered): ?>
          <tr id="ev-<?= Str::h($eid) ?>" hidden>
            <td colspan="<?= $colCount ?>" style="padding:0 var(--s4) var(--s3)">
              <?php foreach ($ordered as $sk => $group): ?>
                <details class="ev-group" open style="margin-top:var(--s2)">
                  <summary class="muted" style="cursor:pointer;font-size:12px">
                    受众条件组 <span class="mono"><?= Str::h($sk === '' ? '（无）' : (string) ($soulIndex[$sk]['name'] ?? $sk)) ?></span>
                    · <?= count($group) ?> 个变体
                  </summary>
                  <table style="margin-top:var(--s2)">
                    <thead>
                    <tr>
                      <th>变体名</th><th style="width:110px">作用</th><th style="width:70px">优先级</th>
                      <th style="width:90px">状态</th><th style="width:70px">命中</th><th style="width:250px">操作</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($group as $ev): $vid = (string) $ev['id']; $vt = (string) ($ev['target'] ?? 'entry'); $vref = (string) ($ev['target_ref'] ?? ''); ?>
                      <tr>
                        <td><?= Str::h((string) $ev['name']) ?></td>
                        <td><?= Str::h($targetLabels[$vt] ?? $vt) ?><?= $vt !== 'entry' && $vref !== '' ? ' <span class="mono muted" style="font-size:11px">' . Str::h($vref) . '</span>' : '' ?></td>
                        <td><?= (int) $ev['priority'] ?></td>
                        <td><span class="badge <?= (string) $ev['status'] === 'active' ? 'badge-success' : 'badge-muted' ?>"><?= Str::h((string) $ev['status']) ?></span></td>
                        <td><?= (int) ($ev['hit_count'] ?? 0) ?></td>
                        <td>
                          <div class="row" style="gap:var(--s2)">
                            <?php if ($vt === 'block' && $vref !== ''): ?>
                              <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/blocks/variants/<?= Str::h($vid) ?>/edit">编辑</a>
                            <?php endif; ?>
                            <form method="post" action="<?= Str::h($base) ?>/variants/<?= Str::h($vid) ?>/toggle" style="margin:0">
                              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                              <button class="btn btn-sm" type="submit"><?= (string) $ev['status'] === 'active' ? '停用' : '启用' ?></button>
                            </form>
                            <form method="post" action="<?= Str::h($base) ?>/variants/<?= Str::h($vid) ?>/delete" style="margin:0"
                                  onsubmit="return confirm('删除这个变体？')">
                              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                              <button class="btn btn-sm" type="submit">删除</button>
                            </form>
                            <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>/variants">变体页</a>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </details>
              <?php endforeach; ?>
            </td>
          </tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php endif; ?>
<script>
function toggleAllEntries(src) {
  var on = src.checked;
  document.querySelectorAll('input[name="ids[]"]').forEach(function (c) { c.checked = on; });
}
(function () {
  var btns = document.querySelectorAll('[data-ev-toggle]');
  for (var i = 0; i < btns.length; i++) {
    btns[i].addEventListener('click', function () {
      var box = document.getElementById(this.getAttribute('data-ev-toggle'));
      if (!box) { return; }
      var open = box.hasAttribute('hidden');
      if (open) { box.removeAttribute('hidden'); } else { box.setAttribute('hidden', ''); }
      this.setAttribute('aria-expanded', open ? 'true' : 'false');
      this.textContent = (open ? '收起变体 ' : '变体 ') + this.getAttribute('data-count') + (open ? ' ▴' : ' ▾');
    });
  }
})();
</script>
