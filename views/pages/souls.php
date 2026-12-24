<?php
/** @var array $site @var array $souls @var array $variants @var string $back */
$base = '/admin/s/' . $site['slug'];
$souls = $souls ?? [];
$variants = $variants ?? [];
$back = $back ?? '/souls';

$opLabels = [
    'eq' => '等于', 'neq' => '不等于', 'in' => '属于其中之一', 'not_in' => '不属于',
    'contains' => '包含', 'starts_with' => '开头是', 'ends_with' => '结尾是',
    'between' => '在两个值之间', 'gt' => '大于', 'gte' => '不小于',
    'lt' => '小于', 'lte' => '不大于', 'exists' => '存在',
    'is_true' => '为真', 'is_false' => '为假',
];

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

// 每个受众被几个版本引用
$used = [];
foreach ($variants as $v) {
    if (!empty($v['deleted_at'])) {
        continue;
    }
    $sid = (string) ($v['soul_id'] ?? '');
    if ($sid !== '') {
        $used[$sid] = ($used[$sid] ?? 0) + 1;
    }
}
?>
<div class="page-head">
  <div>
    <h1 style="margin:0 0 var(--s2)">受众条件组</h1>
    <div class="sub">
      受众只描述「对谁生效」，本身不带内容。一个受众可以被多条内容的版本反复引用，
      改一次条件，所有引用它的版本跟着变
    </div>
  </div>
  <div class="row" style="gap:var(--s2);flex-wrap:wrap">
    <a class="btn btn-sm" href="<?= Str::h($base) ?>/entries">返回内容列表</a>
    <a class="btn btn-sm" href="<?= Str::h($base) ?>/responses">动态响应</a>
  </div>
</div>

<div class="card" id="souls" style="margin-top:var(--s4)">
  <h2 style="margin:0 0 var(--s2)">已有受众条件组（<?= count($souls) ?>）</h2>
  <?php if (!$souls): ?>
    <div class="empty">还没有受众条件组。下面填一张表就能加一个。</div>
  <?php else: ?>
    <table style="width:100%">
      <thead>
        <tr>
          <th style="text-align:left">名称</th>
          <th style="text-align:left">对谁生效</th>
          <th style="text-align:left">被引用</th>
          <th style="text-align:left">状态</th>
          <th style="text-align:right">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($souls as $s):
          $sid = (string) $s['id'];
          $active = (string) ($s['status'] ?? '') === 'active';
          $cnt = (int) ($used[$sid] ?? 0);
      ?>
        <tr>
          <td>
            <strong><?= Str::h((string) $s['name']) ?></strong>
            <?php if ((string) ($s['note'] ?? '') !== ''): ?>
              <div class="muted" style="font-size:12px"><?= Str::h((string) $s['note']) ?></div>
            <?php endif; ?>
          </td>
          <td class="muted" style="font-size:12px"><?= Str::h($condText($s)) ?></td>
          <td class="muted" style="font-size:12px"><?= $cnt > 0 ? $cnt . ' 个版本' : '还没人用' ?></td>
          <td><?= $active ? '<span class="badge badge-success">生效中</span>' : '<span class="badge badge-warn">已暂停</span>' ?></td>
          <td style="text-align:right">
            <div class="row" style="gap:var(--s2);justify-content:flex-end">
              <a class="btn btn-sm" href="<?= Str::h($base) ?>/souls/<?= Str::h($sid) ?>">编辑</a>
              <form method="post" action="<?= Str::h($base) ?>/souls/<?= Str::h($sid) ?>/toggle">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="back" value="<?= Str::h($back) ?>">
                <button class="btn btn-sm" type="submit"<?= ($active && $cnt > 0) ? ' title="暂停后引用它的 ' . $cnt . ' 个版本会立刻下线，不再换内容"' : '' ?>><?= $active ? '暂停' : '启用' ?></button>
              </form>
              <form method="post" action="<?= Str::h($base) ?>/souls/<?= Str::h($sid) ?>/delete"
                    onsubmit="return confirm('删除这个受众条件组？引用它的版本会立刻下线（不再换内容），也不会退回用它们自己填的条件。')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="back" value="<?= Str::h($back) ?>">
                <button class="btn btn-sm" type="submit"<?= $cnt > 0 ? ' disabled title="还有 ' . $cnt . ' 个版本引用着，先解绑再删"' : '' ?>>删除</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card" id="soul-new" style="margin-top:var(--s3)">
  <h2 style="margin:0 0 var(--s2)">新建受众条件组</h2>
  <div class="sub">多行之间是「同时满足」；同一行多个值用逗号隔开。机器判定字段（是否爬虫、风险分）不能当条件用。</div>

  <form method="post" action="<?= Str::h($base) ?>/souls" style="margin-top:var(--s3)">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <input type="hidden" name="back" value="<?= Str::h($back) ?>">

    <div class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:flex-start">
      <label style="flex:1 1 260px">
        <div class="muted" style="font-size:12px">名称</div>
        <input type="text" name="name" required placeholder="例：西语区访客" style="width:100%">
      </label>
      <label style="flex:2 1 320px">
        <div class="muted" style="font-size:12px">备注（可不填）</div>
        <input type="text" name="note" placeholder="给同事看的说明" style="width:100%">
      </label>
    </div>

    <div id="cond-rows" style="margin-top:var(--s3)">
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
          <input type="text" name="cond[<?= $i ?>][value]" placeholder="值，多个用逗号隔开" style="flex:2 1 240px">
        </div>
      <?php endfor; ?>
    </div>
    <button class="btn btn-sm" type="button" id="cond-add" style="margin-top:var(--s2)">再添一行条件</button>

    <details style="margin-top:var(--s3)">
      <summary class="muted" style="cursor:pointer;font-size:13px">高级：用文字写条件（填了会覆盖上面的表单）</summary>
      <textarea class="input mono" name="conditions_text" rows="3" style="width:100%;margin-top:var(--s2)"
                placeholder="language 开头是 es&#10;country 在 ES, MX&#10;device != desktop"></textarea>
    </details>

    <div class="row" style="margin-top:var(--s4)">
      <button class="btn btn-primary" type="submit">保存受众条件组</button>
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
</script>
