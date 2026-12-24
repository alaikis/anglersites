<?php
/** @var array $site @var array $collection @var array $entry @var array $variants @var array $souls @var string $back */
$base = '/admin/s/' . $site['slug'];
$eid = (string) $entry['id'];
$data = (array) ($entry['data'] ?? []);
$title = (string) ($data['title'] ?? $entry['slug']);
$fields = (array) ($collection['fields'] ?? []);
$back = $back ?? ('/entries/' . $eid . '/variants');

$soulIndex = [];
foreach ($souls as $s) {
    $soulIndex[(string) $s['id']] = $s;
}

$opLabels = [
    'eq' => '等于', 'neq' => '不等于', 'in' => '属于其中之一', 'not_in' => '不属于',
    'contains' => '包含', 'starts_with' => '开头是', 'ends_with' => '结尾是',
    'between' => '在两个值之间', 'gt' => '大于', 'gte' => '不小于',
    'lt' => '小于', 'lte' => '不大于', 'exists' => '存在',
    'is_true' => '为真', 'is_false' => '为假',
];

// 条件 JSON 翻成一句人话，看着不费劲
$condText = function (array $v) use ($opLabels): string {
    $conds = json_decode((string) ($v['conditions_json'] ?? ''), true);
    if (!is_array($conds) || empty($conds['all'])) {
        return '所有访问都命中';
    }
    $bits = [];
    foreach ($conds['all'] as $one) {
        $fld = (string) ($one['field'] ?? '');
        $op = (string) ($one['op'] ?? '');
        $val = $one['value'] ?? '';
        $val = is_array($val) ? implode(' / ', array_map('strval', $val)) : (string) $val;
        $bits[] = $fld . ' ' . ($opLabels[$op] ?? $op) . ($val === '' ? '' : ' ' . $val);
    }
    return implode('，且 ', $bits);
};

// 内容变体改了什么内容：只列字段名，值截短
$payloadText = function (array $v): string {
    $payload = json_decode((string) ($v['payload_json'] ?? ''), true);
    if (!is_array($payload) || $payload === []) {
        return '不改内容';
    }
    $bits = [];
    foreach ($payload as $k => $val) {
        if (is_scalar($val)) {
            $bits[] = (string) $k . '：' . mb_substr((string) $val, 0, 22);
        } else {
            $bits[] = (string) $k . '：…';
        }
    }
    return implode('，', $bits);
};
?>
<div class="page-head">
  <div>
    <h1 style="margin:0 0 var(--s2)">内容变体 · <?= Str::h($title) ?></h1>
    <div class="sub">
      /<?= Str::h((string) $entry['slug']) ?> · <?= Str::h((string) $collection['name']) ?> ·
      这里只管这一篇内容的内容变体，条件命中时用变体里的内容替换原文
    </div>
  </div>
  <div class="row" style="gap:var(--s2);flex-wrap:wrap">
    <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries?collection=<?= Str::h((string) $collection['slug']) ?>">返回列表</a>
    <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries/<?= Str::h($eid) ?>">编辑文章</a>
    <a class="btn btn-sm" href="<?= Str::h($base) ?>/souls">受众条件组</a>
  </div>
</div>

<div class="card" id="variants" style="margin-top:var(--s4)">
  <h2 style="margin:0 0 var(--s2)">已有内容变体（<?= count($variants) ?>）</h2>
  <?php if (!$variants): ?>
    <div class="empty">还没有内容变体。下面填一张表就能加一个。</div>
  <?php else: ?>
    <table style="width:100%">
      <thead>
        <tr>
          <th style="text-align:left">名称</th>
          <th style="text-align:left">对谁生效</th>
          <th style="text-align:left">替换内容</th>
          <th style="text-align:left">优先级 / 状态</th>
          <th style="text-align:right">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($variants as $v):
          $vid = (string) $v['id'];
          $active = (string) ($v['status'] ?? '') === 'active';
          $soul = $soulIndex[(string) ($v['soul_id'] ?? '')] ?? null;
      ?>
        <tr>
          <td>
            <strong><?= Str::h((string) ($v['name'] ?? '未命名')) ?></strong>
            <?php if (!empty($v['is_fallback'])): ?><span class="badge">兜底</span><?php endif; ?>
            <div class="muted mono" style="font-size:12px">命中 <?= (int) ($v['hit_count'] ?? 0) ?> 次</div>
          </td>
          <td>
            <?php if ($soul !== null): ?>
              <div class="sub">受众条件组：<?= Str::h((string) ($soul['name'] ?? '')) ?></div>
            <?php endif; ?>
            <div class="muted" style="font-size:12px"><?= Str::h($condText($v)) ?></div>
          </td>
          <td class="muted" style="font-size:12px"><?= Str::h($payloadText($v)) ?></td>
          <td>
            <?= (int) ($v['priority'] ?? 0) ?> ·
            <?= $active ? '<span class="badge badge-success">生效中</span>' : '<span class="badge badge-warn">已暂停</span>' ?>
          </td>
          <td style="text-align:right">
            <div class="row" style="gap:var(--s2);justify-content:flex-end">
              <form method="post" action="<?= Str::h($base) ?>/variants/<?= Str::h($vid) ?>/toggle">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="back" value="<?= Str::h($back) ?>">
                <button class="btn btn-sm" type="submit"><?= $active ? '暂停' : '启用' ?></button>
              </form>
              <form method="post" action="<?= Str::h($base) ?>/variants/<?= Str::h($vid) ?>/delete"
                    onsubmit="return confirm('删除这个内容变体？删掉就不再生效了。')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="back" value="<?= Str::h($back) ?>">
                <button class="btn btn-sm" type="submit">删除</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card" style="margin-top:var(--s3)">
  <h2 style="margin:0 0 var(--s2)">新建内容变体</h2>
  <div class="sub">
    先填「对谁生效」——访客的语言 / 国家 / 设备 / 来源这些环境条件，命中才换成下面的内容；
    再填要换的内容，留空的项表示继续用原文。不用写 JSON，JSON 只在高级折叠里给熟手用。
  </div>

  <form method="post" action="<?= Str::h($base) ?>/variants?collection=<?= Str::h((string) $collection['slug']) ?>"
        style="margin-top:var(--s3)">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <input type="hidden" name="back" value="<?= Str::h($back) ?>">
    <input type="hidden" name="entry_id" value="<?= Str::h($eid) ?>">

    <div class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:flex-start">
      <label style="flex:1 1 260px">
        <div class="muted" style="font-size:12px">名称（自己认得出就行）</div>
        <input type="text" name="name" required placeholder="例：西语区移动端话术" style="width:100%">
      </label>
      <label style="flex:0 0 220px">
        <div class="muted" style="font-size:12px">引用受众条件组（可不选，直接填下面的条件）</div>
        <select name="soul_id" id="soul-pick" style="width:100%">
          <option value="">不引用</option>
          <?php foreach ($souls as $s): ?>
            <option value="<?= Str::h((string) $s['id']) ?>"><?= Str::h((string) $s['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label style="flex:0 0 120px">
        <div class="muted" style="font-size:12px">优先级</div>
        <input type="number" name="priority" value="100" step="1" style="width:100%">
      </label>
      <label style="flex:0 0 140px">
        <div class="muted" style="font-size:12px">状态</div>
        <select name="status" style="width:100%">
          <option value="active">生效中</option>
          <option value="draft">草稿</option>
          <option value="paused">暂停</option>
        </select>
      </label>
      <label style="flex:0 0 140px">
        <div class="muted" style="font-size:12px">兜底</div>
        <select name="is_fallback" style="width:100%">
          <option value="">不是兜底</option>
          <option value="1">是兜底</option>
        </select>
      </label>
    </div>

    <h3 style="margin:var(--s4) 0 var(--s2)">对谁生效</h3>
    <div class="sub">多行之间是「同时满足」；同一行多个值用逗号隔开。字段留空就当作不限。</div>
    <div id="cond-block">
    <div id="cond-note" class="sub" hidden style="color:#b45309;margin:var(--s2) 0"></div>
    <div id="cond-rows">
      <?php for ($i = 0; $i < 2; $i++): ?>
        <div class="row cond-row" style="gap:var(--s2);flex-wrap:wrap;margin-top:var(--s2)">
          <select name="cond[<?= $i ?>][field]" style="flex:1 1 200px">
            <option value="">（不限字段）</option>
            <?php foreach (Context::FIELDS as $fld): ?>
              <option value="<?= Str::h($fld) ?>"><?= Str::h($fld) ?></option>
            <?php endforeach; ?>
          </select>
          <select name="cond[<?= $i ?>][op]" style="flex:0 0 160px">
            <?php foreach ($opLabels as $op => $lb): ?>
              <option value="<?= Str::h($op) ?>"><?= Str::h($lb) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="text" name="cond[<?= $i ?>][value]" placeholder="值，多个用逗号隔开"
                 style="flex:2 1 240px">
        </div>
      <?php endfor; ?>
    </div>
    <button class="btn btn-sm" type="button" id="cond-add" style="margin-top:var(--s2)">再添一行条件</button>
    </div>

    <p style="margin:var(--s2) 0">
      <a class="btn btn-sm" href="/s/<?= Str::h((string) $site['slug']) ?>/<?= Str::h((string) $collection['slug']) ?>/<?= Str::h((string) $entry['slug']) ?>" target="_blank" rel="noopener">预览前台</a>
    </p>
    <details class="card" style="margin-bottom:var(--s3)">
      <summary class="card-head" style="cursor:pointer;list-style:none"><h2 style="margin:0;font-size:13px">展开内嵌预览</h2></summary>
      <iframe src="/s/<?= Str::h((string) $site['slug']) ?>/<?= Str::h((string) $collection['slug']) ?>/<?= Str::h((string) $entry['slug']) ?>" style="width:100%;height:60vh;border:0" title="预览"></iframe>
    </details>
    <h3 style="margin:var(--s4) 0 var(--s2)">这份内容变体的内容（快照）</h3>
    <div class="sub">基于原文预填；改了就保存为该受众条件组看到的内容；勾「继承原文」的字段仍跟随主内容。</div>
    <div class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:flex-start;margin-top:var(--s2)">
      <?php foreach ($fields as $f):
          $fslug = (string) ($f['slug'] ?? '');
          $flabel = (string) (($f['label'] ?? '') !== '' ? $f['label'] : $fslug);
          $ftype = (string) ($f['type'] ?? 'string');
          $cur = $data[$fslug] ?? '';
          $curS = is_scalar($cur) ? (string) $cur : '';
      ?>
        <label style="flex:1 1 320px">
          <div class="muted" style="font-size:12px"><?= Str::h($flabel) ?>（<?= Str::h($ftype) ?>）</div>
          <?php if (in_array($ftype, ['text', 'portableText', 'json'], true)): ?>
            <textarea name="payload[<?= Str::h($fslug) ?>]" rows="<?= $ftype === 'json' ? 3 : 4 ?>" style="width:100%"><?= Str::h($curS) ?></textarea>
          <?php elseif ($ftype === 'boolean'): ?>
            <select name="payload[<?= Str::h($fslug) ?>]" style="width:100%">
              <option value="1" <?= $curS === '1' ? 'selected' : '' ?>>是</option>
              <option value="0" <?= $curS === '0' ? 'selected' : '' ?>>否</option>
            </select>
          <?php else: ?>
            <input type="text" name="payload[<?= Str::h($fslug) ?>]" value="<?= Str::h($curS) ?>" style="width:100%">
          <?php endif; ?>
          <label class="checkbox" style="margin-top:4px;font-size:12px">
            <input type="checkbox" name="inherit[<?= Str::h($fslug) ?>]" value="1"> 继承原文（跟随主内容）
          </label>
        </label>
      <?php endforeach; ?>
      <?php if (!$fields): ?>
        <div class="empty">这个内容类型没声明字段，内容变体改不了内容。先去内容类型里加字段。</div>
      <?php endif; ?>
    </div>

    <details style="margin-top:var(--s4)">
      <summary class="muted" style="cursor:pointer;font-size:13px">高级：用文字批量写（填了会整套覆盖上面的表单）</summary>
      <div class="row" style="gap:var(--s2);flex-wrap:wrap;margin-top:var(--s2)">
        <label style="flex:1 1 380px">
          <div class="muted" style="font-size:12px">条件：一行一条</div>
          <textarea class="input mono" name="conditions_text" rows="3"
                    placeholder="country 在 ES, MX&#10;device = mobile" style="width:100%"></textarea>
        </label>
        <label style="flex:1 1 380px">
          <div class="muted" style="font-size:12px">内容：一行一条，写成「字段=值」</div>
          <textarea class="input mono" name="payload_text" rows="3"
                    placeholder="title=限时五折&#10;body=本周下单，周末前发走" style="width:100%"></textarea>
        </label>
      </div>
    </details>

    <div class="row" style="margin-top:var(--s4)">
      <button class="btn btn-primary" type="submit">保存内容变体</button>
    </div>
  </form>
</div>

<script>
(function () {
  var box = document.getElementById('cond-rows');
  var addBtn = document.getElementById('cond-add');
  if (!box || !addBtn) { return; }
  var next = box.querySelectorAll('.cond-row').length;
  addBtn.addEventListener('click', function () {
    var first = box.querySelector('.cond-row');
    if (!first || next >= 10) { return; }
    var row = first.cloneNode(true);
    var inputs = row.querySelectorAll('select, input');
    for (var i = 0; i < inputs.length; i++) {
      var el = inputs[i];
      el.name = el.name.replace(/\[\d+\]/, '[' + next + ']');
      if (el.tagName === 'INPUT') { el.value = ''; } else { el.selectedIndex = 0; }
    }
    box.appendChild(row);
    next++;
  });
})();

// 条件源唯一：选了受众，条件就由受众统一提供，这块表单整体锁掉。
// 锁掉同时意味着不提交（disabled 的控件不进表单），落库只会是空条件，不会出现两套条件并存。
(function () {
  var pick = document.getElementById('soul-pick');
  var block = document.getElementById('cond-block');
  var note = document.getElementById('cond-note');
  var advanced = document.querySelector('textarea[name="conditions_text"]');
  if (!pick || !block) { return; }
  function sync() {
    var on = pick.value !== '';
    var els = block.querySelectorAll('select, input, button');
    for (var i = 0; i < els.length; i++) { els[i].disabled = on; }
    block.style.opacity = on ? '0.5' : '1';
    if (advanced) { advanced.disabled = on; advanced.style.opacity = on ? '0.5' : '1'; }
    if (note) {
      note.hidden = !on;
      if (on) {
        var opt = pick.options[pick.selectedIndex];
        note.textContent = '条件由受众「' + (opt ? opt.textContent.trim() : '') + '」统一提供，这里不用填；要改条件请到受众条件组页改。';
      }
    }
  }
  pick.addEventListener('change', sync);
  sync();
})();
</script>
