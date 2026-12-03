<?php
/** @var array $site */ /** @var array $collection */ /** @var array $collections */ /** @var array $list */ /** @var string $q */
/** @var array $variants */ /** @var array $souls */ /** @var array $entry_titles */ /** @var array $doppel_pools */
$base = '/admin/s/' . $site['slug'];
$variants = $variants ?? [];
$souls = $souls ?? [];
$entry_titles = $entry_titles ?? [];
$soulIndex = [];
foreach ($souls as $s) {
    $soulIndex[(string) $s['id']] = $s;
}
// 每条内容挂了几个分身 —— 列表里直接看出来，不用点进去数
$variantCount = [];
foreach ($variants as $v) {
    if (!empty($v['deleted_at'])) {
        continue;
    }
    $eid = (string) ($v['entry_id'] ?? '');
    $variantCount[$eid] = ($variantCount[$eid] ?? 0) + 1;
}
$colSlug = (string) $collection['slug'];
$preselect = (string) (Req::query('entry') ?? '');
?>
<div class="page-head">
  <div>
    <h1>内容条目 · <?= Str::h($collection['name']) ?></h1>
    <div class="sub">共 <?= (int) $list['total'] ?> 条；草稿与线上版本分开存储。</div>
  </div>
  <div class="row">
    <a class="btn" href="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($collection['slug']) ?>&amp;partial=1"
       data-drawer="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($collection['slug']) ?>&amp;partial=1"
       data-title="快速新建">快速新建</a>
    <a class="btn btn-primary" href="<?= Str::h($base) ?>/entries/new?collection=<?= Str::h($collection['slug']) ?>">新建内容</a>
  </div>
</div>

<div class="row" style="margin-bottom:var(--s4);gap:var(--s2);flex-wrap:wrap">
  <?php foreach ($collections as $c): ?>
    <a class="btn btn-sm <?= $c['slug'] === $collection['slug'] ? 'btn-primary' : '' ?>"
       href="<?= Str::h($base) ?>/entries?collection=<?= Str::h($c['slug']) ?>"><?= Str::h($c['name']) ?></a>
  <?php endforeach; ?>
  <form method="get" action="<?= Str::h($base) ?>/entries" class="row" style="margin-left:auto;gap:var(--s2)">
    <input type="hidden" name="collection" value="<?= Str::h($collection['slug']) ?>">
    <input type="text" name="q" value="<?= Str::h($q) ?>" placeholder="搜索标题 / 路径" style="width:220px">
    <button class="btn btn-sm" type="submit">搜索</button>
  </form>
</div>

<div class="card">
  <?php if (!$list['items']): ?>
    <div class="empty">
      <h3>还没有内容</h3>
      <p>点右上角「新建内容」写下第一条。</p>
    </div>
  <?php else: ?>
    <table>
      <thead>
      <tr><th>标题</th><th style="width:110px">状态</th><th style="width:150px">更新时间</th><th style="width:180px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($list['items'] as $e): ?>
        <?php $t = $e['data']['title'] ?? ($e['draft']['title'] ?? $e['slug'] ?? $e['id']); ?>
        <tr>
          <td>
            <a href="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>">
              <?= Str::h((string) $t) ?>
            </a>
            <div class="muted mono" style="font-size:11.5px"><?= Str::h((string) ($e['slug'] ?? '')) ?></div>
          </td>
          <td><?= Views::orderBadge((string) $e['status']) ?><?= (int) $e['has_draft'] === 1 && $e['status'] === 'published' ? ' <span class="badge badge-warn">有草稿</span>' : '' ?><?= ($home_id ?? null) === (string) $e['id'] ? ' <span class="badge badge-success">首页</span>' : '' ?></td>
          <td class="muted"><?= Views::time((string) $e['updated_at']) ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>"
                 data-drawer="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>?partial=1"
                 data-title="<?= Str::h((string) $t) ?>">预览</a>
              <?php if ((string) $e['status'] === 'published'): ?>
                <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>/unpublish" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm" type="submit">下线</button>
                </form>
              <?php else: ?>
                <form method="post" action="<?= Str::h($base) ?>/entries/<?= Str::h($e['id']) ?>/publish" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm btn-primary" type="submit">发布</button>
                </form>
              <?php endif; ?>
              <?php if (($home_id ?? null) === (string) $e['id']): ?>
                <form method="post" action="<?= Str::h($base) ?>/home/clear" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="back" value="<?= Str::h($base . '/entries?collection=' . $collection['slug']) ?>">
                  <button class="btn btn-sm" type="submit">取消首页</button>
                </form>
              <?php elseif ((string) $e['status'] === 'published'): ?>
                <form method="post" action="<?= Str::h($base) ?>/home" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <input type="hidden" name="entry_id" value="<?= Str::h($e['id']) ?>">
                  <input type="hidden" name="back" value="<?= Str::h($base . '/entries?collection=' . $collection['slug']) ?>">
                  <button class="btn btn-sm" type="submit">设为首页</button>
                </form>
              <?php endif; ?>
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries?collection=<?= Str::h($collection['slug']) ?>&amp;entry=<?= Str::h($e['id']) ?>#variants">分身<?= isset($variantCount[$e['id']]) ? ' (' . (int) $variantCount[$e['id']] . ')' : '' ?></a>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php
/** 条件 JSON → 一句人话（只做展示，判定仍走 Conditions） */
$condText = static function (array $conds): string {
    if (empty($conds['all'])) {
        return '所有人';
    }
    $parts = [];
    foreach ($conds['all'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $v = $row['value'] ?? '';
        if (is_array($v)) {
            $flat = [];
            foreach ($v as $one) {
                $flat[] = is_scalar($one) ? (string) $one : '';
            }
            $v = implode('/', $flat);
        }
        $parts[] = (string) ($row['field'] ?? '?') . ' ' . (string) ($row['op'] ?? '') . ' ' . (string) $v;
    }
    return $parts === [] ? '所有人' : implode('，', $parts);
};
?>

<!-- ===== 灵魂：可复用的分身条件组 ===== -->
<div class="card" id="souls" style="margin-top:var(--s4)">
  <div class="row" style="justify-content:space-between;align-items:flex-start;gap:var(--s3)">
    <div>
      <h2 style="margin:0 0 var(--s2)">灵魂 · 分身条件组</h2>
      <div class="sub">
        灵魂只描述「对谁生效」的条件，本身不带内容。多个分身引用同一个灵魂，改一处全站生效。<br>
        条件只认访客环境（语言 / 国家 / 设备 / 来源 / Cookie 等），机器判定类字段（is_bot、risk_score、is_reviewer…）一律不许进条件。
      </div>
    </div>
  </div>

  <form method="post" action="<?= Str::h($base) ?>/souls" class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:flex-start;margin-top:var(--s3)">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <label style="flex:0 0 200px">
      <div class="muted" style="font-size:12px">灵魂名称</div>
      <input type="text" name="name" required placeholder="例：西语区移动端" style="width:100%">
    </label>
    <label style="flex:1 1 380px">
      <div class="muted" style="font-size:12px">条件 JSON（all = 同时满足，value 传数组 = 满足其一）</div>
      <textarea class="input mono" name="conditions_json" rows="2" placeholder='{"all":[{"field":"country","op":"in","value":["ES","MX","AR"]},{"field":"device","op":"eq","value":"mobile"}]}' style="width:100%"></textarea>
    </label>
    <label style="flex:0 0 180px">
      <div class="muted" style="font-size:12px">备注（可空）</div>
      <input type="text" name="note" placeholder="给自己看的说明" style="width:100%">
    </label>
    <div style="padding-top:18px">
      <button class="btn btn-primary" type="submit">保存灵魂</button>
    </div>
  </form>

  <?php if ($souls): ?>
    <table style="margin-top:var(--s3)">
      <thead>
      <tr><th>灵魂</th><th>条件</th><th style="width:90px">状态</th><th style="width:100px">被引用</th><th style="width:160px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($souls as $s): ?>
        <?php
        $sid = (string) $s['id'];
        $sConds = json_decode((string) ($s['conditions_json'] ?? '{"all":[]}'), true) ?: ['all' => []];
        $refs = 0;
        foreach ($variants as $v) {
            if ((string) ($v['soul_id'] ?? '') === $sid) {
                $refs++;
            }
        }
        ?>
        <tr>
          <td>
            <strong><?= Str::h((string) $s['name']) ?></strong>
            <?php if (!empty($s['note'])): ?>
              <div class="muted" style="font-size:11.5px"><?= Str::h((string) $s['note']) ?></div>
            <?php endif; ?>
          </td>
          <td class="muted mono" style="font-size:11.5px"><?= Str::h($condText($sConds)) ?></td>
          <td><?= (string) $s['status'] === 'active' ? '<span class="badge badge-success">生效</span>' : '<span class="badge badge-warn">暂停</span>' ?></td>
          <td class="muted"><?= (int) $refs ?> 个分身</td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <form method="post" action="<?= Str::h($base) ?>/souls/<?= Str::h($sid) ?>/toggle" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= (string) $s['status'] === 'active' ? '暂停' : '启用' ?></button>
              </form>
              <form method="post" action="<?= Str::h($base) ?>/souls/<?= Str::h($sid) ?>/delete" style="margin:0"
                    onsubmit="return confirm('删除灵魂后，引用它的分身会回落到自身条件，确定？');">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit">删除</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php else: ?>
    <div class="empty" style="margin-top:var(--s3)">
      <h3>还没有灵魂</h3>
      <p>先把常用条件（比如「日本 + 手机」「阿语区 + 桌面」）存成灵魂，分身直接引用。</p>
    </div>
  <?php endif; ?>
</div>

<!-- ===== 分身：条目级变体 ===== -->
<div class="card" id="variants" style="margin-top:var(--s4)">
  <h2 style="margin:0 0 var(--s2)">分身 · 条目级变体</h2>
  <div class="sub">
    同一条内容换一种呈现：命中条件时用分身的内容，不命中走原文；没有 fallback 又都不命中，就保持原样。<br>
    优先级数字大的先判，命中第一个就返回。分身可以挂灵魂（条件组），也可以自己写条件。
  </div>

  <form method="post" action="<?= Str::h($base) ?>/variants?collection=<?= Str::h($colSlug) ?>" class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:flex-start;margin-top:var(--s3)">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <label style="flex:0 0 260px">
      <div class="muted" style="font-size:12px">给哪条内容做分身</div>
      <select name="entry_id" required style="width:100%">
        <option value="">— 选择内容 —</option>
        <?php foreach ($entry_titles as $eid => $etitle): ?>
          <option value="<?= Str::h((string) $eid) ?>"<?= $preselect === (string) $eid ? ' selected' : '' ?>><?= Str::h((string) $etitle) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label style="flex:0 0 180px">
      <div class="muted" style="font-size:12px">分身名称</div>
      <input type="text" name="name" required placeholder="例：西语版标题" style="width:100%">
    </label>
    <label style="flex:0 0 200px">
      <div class="muted" style="font-size:12px">挂哪个灵魂（可空）</div>
      <select name="soul_id" style="width:100%">
        <option value="">不挂，用下面的条件</option>
        <?php foreach ($souls as $s): ?>
          <option value="<?= Str::h((string) $s['id']) ?>"><?= Str::h((string) $s['name']) ?><?= (string) $s['status'] === 'active' ? '' : '（已暂停）' ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label style="flex:0 0 110px">
      <div class="muted" style="font-size:12px">优先级</div>
      <input type="number" name="priority" value="100" style="width:100%">
    </label>
    <label style="flex:0 0 130px">
      <div class="muted" style="font-size:12px">状态</div>
      <select name="status" style="width:100%">
        <option value="active">生效</option>
        <option value="draft">草稿</option>
        <option value="paused">暂停</option>
      </select>
    </label>
    <label style="flex:0 0 120px;padding-top:18px">
      <span class="muted" style="font-size:12px"><input type="checkbox" name="is_fallback" value="1"> 兜底分身</span>
    </label>
    <label style="flex:1 1 320px">
      <div class="muted" style="font-size:12px">条件 JSON（不挂灵魂时用它）</div>
      <textarea class="input mono" name="conditions_json" rows="2" placeholder='{"all":[{"field":"lang","op":"starts_with","value":"es"}]}' style="width:100%"></textarea>
    </label>
    <label style="flex:1 1 320px">
      <div class="muted" style="font-size:12px">分身内容 JSON（payload，覆盖 title / body 等）</div>
      <textarea class="input mono" name="payload_json" rows="2" placeholder='{"title":"Título en español","body":"<h2>...</h2>"}' style="width:100%"></textarea>
    </label>
    <div style="padding-top:18px">
      <button class="btn btn-primary" type="submit">创建分身</button>
    </div>
  </form>

  <?php if ($variants): ?>
    <table style="margin-top:var(--s3)">
      <thead>
      <tr><th>内容 / 分身</th><th>灵魂</th><th>生效条件</th><th style="width:80px">优先级</th><th style="width:85px">状态</th><th style="width:70px">命中</th><th style="width:130px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($variants as $v): ?>
        <?php
        $vid = (string) $v['id'];
        $vSoul = $soulIndex[(string) ($v['soul_id'] ?? '')] ?? null;
        $vConds = Variants::effectiveConditions($v);
        $vStatus = (string) $v['status'];
        $statusBadge = $vStatus === 'active'
            ? '<span class="badge badge-success">生效</span>'
            : ($vStatus === 'draft' ? '<span class="badge">草稿</span>' : '<span class="badge badge-warn">暂停</span>');
        ?>
        <tr>
          <td>
            <strong><?= Str::h((string) ($v['name'] ?? '')) ?></strong>
            <?php if ((int) ($v['is_fallback'] ?? 0) === 1): ?><span class="badge">兜底</span><?php endif; ?>
            <div class="muted" style="font-size:11.5px">
              → <?= Str::h((string) ($entry_titles[(string) $v['entry_id']] ?? $v['entry_id'])) ?>
            </div>
          </td>
          <td class="muted">
            <?php if ($vSoul !== null): ?>
              <?= Str::h((string) $vSoul['name']) ?><?= (string) $vSoul['status'] === 'active' ? '' : '（已暂停，已回落自身条件）' ?>
            <?php else: ?>
              <?= (string) ($v['soul_id'] ?? '') !== '' ? '灵魂已删除（回落自身条件）' : '—' ?>
            <?php endif; ?>
          </td>
          <td class="muted mono" style="font-size:11.5px"><?= Str::h($condText($vConds)) ?></td>
          <td class="muted"><?= (int) ($v['priority'] ?? 0) ?></td>
          <td><?= $statusBadge ?></td>
          <td class="muted"><?= (int) ($v['hit_count'] ?? 0) ?></td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <form method="post" action="<?= Str::h($base) ?>/variants/<?= Str::h($vid) ?>/toggle" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit"><?= $vStatus === 'active' ? '暂停' : '启用' ?></button>
              </form>
              <form method="post" action="<?= Str::h($base) ?>/variants/<?= Str::h($vid) ?>/delete" style="margin:0"
                    onsubmit="return confirm('删除这个分身？删除后该条件不再换内容。');">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit">删除</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php else: ?>
    <div class="empty" style="margin-top:var(--s3)">
      <h3>还没有分身</h3>
      <p>上面选一条内容、起个名字、给个条件，就有了第一个分身。</p>
    </div>
  <?php endif; ?>
</div>

<!-- ===== 影分身池：跨条目粘性分身（只读摘要，建改在动态响应页） ===== -->
<?php $pools = is_array($doppel_pools ?? null) ? $doppel_pools : []; ?>
<div class="card" id="pools" style="margin-top:var(--s4)">
  <div class="row" style="justify-content:space-between;align-items:flex-start;gap:var(--s3)">
    <div>
      <h2 style="margin:0 0 var(--s2)">影分身池 · 跨条目粘性分身</h2>
      <div class="sub">
        池子条件不满足整池跳过；池内按挑法挑一个分身，同一个访客靠 dfid Cookie 粘住同一个分身。<br>
        这里是只读摘要，新建池、改池条件、加分身都在「动态响应 → 影分身池」里做。
      </div>
    </div>
    <a class="btn btn-primary" href="<?= Str::h($base) ?>/responses">去动态响应管理</a>
  </div>

  <?php if (!$pools): ?>
    <div class="empty" style="margin-top:var(--s3)">
      <h3>还没有影分身池</h3>
      <p>去「动态响应」建一个响应槽，再在槽下加一个影分身池，就能按来源 / 设备 / 地区给不同访客分不同分身。</p>
    </div>
  <?php else: ?>
    <table style="margin-top:var(--s3)">
      <thead>
      <tr><th>响应槽</th><th>分身池</th><th style="width:120px">挑法</th><th style="width:90px">分身躯</th><th style="width:90px">状态</th><th style="width:120px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($pools as $pool): ?>
        <tr>
          <td class="mono"><?= Str::h((string) ($pool['slot_ref'] ?? '')) ?><br><span class="muted" style="font-size:12px"><?= Str::h((string) ($pool['slot_name'] ?? '')) ?></span></td>
          <td><?= Str::h((string) ($pool['name'] ?? '')) ?><br><span class="mono muted" style="font-size:11.5px"><?= Str::h((string) ($pool['key'] ?? '')) ?></span></td>
          <td class="mono" style="font-size:11.5px"><?= Str::h((string) ($pool['policy'] ?? '')) ?></td>
          <td><?= (int) ($pool['members'] ?? 0) ?></td>
          <td><?= ($pool['status'] ?? '') === 'active' ? '启用' : '暂停' ?></td>
          <td><a class="btn btn-sm" href="<?= Str::h($base) ?>/responses?slot=<?= Str::h((string) ($pool['slot_ref'] ?? '')) ?>#pool-<?= Str::h((string) ($pool['key'] ?? '')) ?>">打开池子</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
