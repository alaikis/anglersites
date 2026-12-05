<?php
/** @var array $site @var array $variants @var array $refs @var string $back */
$base = '/admin/s/' . $site['slug'];
$back = $back ?? '/templates/tags';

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

$payloadText = function (array $v): string {
    $payload = json_decode((string) ($v['payload_json'] ?? ''), true);
    if (!is_array($payload) || $payload === []) {
        return '不改内容';
    }
    $bits = [];
    foreach ($payload as $k => $val) {
        if (is_array($val)) {
            $pairs = [];
            foreach ($val as $kk => $vv) {
                $pairs[] = $kk . '=' . (is_scalar($vv) ? Str::h((string) $vv) : '…');
            }
            $bits[] = $k . ': ' . implode(' ', $pairs);
            continue;
        }
        $v2 = (string) $val;
        if (mb_strlen($v2) > 40) {
            $v2 = mb_substr($v2, 0, 40) . '…';
        }
        $bits[] = $k . ': ' . Str::h($v2);
    }
    return implode(' · ', $bits);
};
?>

<div class="card">
  <div class="row" style="justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:var(--s2)">
    <div>
      <h2 style="margin:0">标签版本</h2>
      <div class="sub">
        给模板里的某个标签挂条件分流：标签上写 <code>variant=名字</code>，同一个位置，西语访客看西语，手机端看移动版。
        这里不挂在任何一条内容上，改一次全站生效。
      </div>
    </div>
    <div class="row" style="gap:var(--s2)">
      <a class="btn btn-sm" href="<?= Str::h($base) ?>/templates">模板列表</a>
      <a class="btn btn-sm" href="<?= Str::h($base) ?>/souls">受众条件组</a>
    </div>
  </div>
</div>

<div class="card" style="margin-top:var(--s3)">
  <h2 style="margin:0 0 var(--s2)">已有标签版本（<?= count($variants) ?>）</h2>
  <?php if (empty($variants)): ?>
    <div class="sub">还没有。下面填一张表就能加一个。</div>
  <?php else: ?>
    <table class="table">
      <thead>
      <tr>
        <th>版本名</th>
        <th>作用标签</th>
        <th>命中条件</th>
        <th>替换内容</th>
        <th>优先级 / 状态</th>
        <th></th>
      </tr>
      </thead>
      <tbody>
      <?php foreach ($variants as $v): ?>
        <?php
        $vid = (string) $v['id'];
        $active = (string) ($v['status'] ?? '') === 'active';
        ?>
        <tr>
          <td>
            <strong><?= Str::h((string) ($v['name'] ?? '未命名')) ?></strong>
            <?php if (!empty($v['is_fallback'])): ?><span class="badge">兜底</span><?php endif; ?>
            <div class="muted" style="font-size:12px">命中 <?= (int) ($v['hit_count'] ?? 0) ?> 次</div>
          </td>
          <td class="mono" style="font-size:12px">variant=<?= Str::h((string) ($v['target_ref'] ?? '')) ?></td>
          <td class="muted" style="font-size:12px"><?= Str::h($condText($v)) ?></td>
          <td class="muted" style="font-size:12px"><?= $payloadText($v) ?></td>
          <td>
            <?= (int) ($v['priority'] ?? 0) ?> ·
            <?= $active ? '<span class="badge badge-success">生效中</span>' : '<span class="badge badge-warn">已暂停</span>' ?>
          </td>
          <td style="text-align:right">
            <div class="row" style="gap:var(--s2);justify-content:flex-end">
              <form method="post" action="<?= Str::h($base) ?>/templates/tags/<?= Str::h($vid) ?>/toggle">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="back" value="<?= Str::h($back) ?>">
                <button class="btn btn-sm" type="submit"><?= $active ? '暂停' : '启用' ?></button>
              </form>
              <form method="post" action="<?= Str::h($base) ?>/templates/tags/<?= Str::h($vid) ?>/delete"
                    onsubmit="return confirm('删除这个标签版本？删掉模板里的标签就只剩原样输出了。')">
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
  <h2 style="margin:0 0 var(--s2)">新建标签版本</h2>
  <div class="sub">
    先说是改哪个标签，再填什么条件下命中、命中了换成什么。留空的项表示这一项继续用原样。
  </div>

  <form method="post" action="<?= Str::h($base) ?>/templates/tags/save" style="margin-top:var(--s3)">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <input type="hidden" name="back" value="<?= Str::h($back) ?>">

    <div class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:flex-start">
      <label style="flex:1 1 240px">
        <div class="muted" style="font-size:12px">作用引用（模板里标签上的 variant=名字）</div>
        <input type="text" name="target_ref" list="tag-refs" required placeholder="例：hero" style="width:100%">
        <datalist id="tag-refs">
          <?php foreach ($refs as $r): ?>
            <option value="<?= Str::h($r) ?>"></option>
          <?php endforeach; ?>
        </datalist>
      </label>
      <label style="flex:1 1 220px">
        <div class="muted" style="font-size:12px">版本名（自己认得出就行）</div>
        <input type="text" name="name" required placeholder="例：西语移动端首屏" style="width:100%">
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

    <h3 style="margin:var(--s4) 0 var(--s2)">什么条件下命中</h3>
    <div class="sub">多行之间是「同时满足」；同一行多个值用逗号隔开；字段留空当作不限。</div>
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
          <input type="text" name="cond[<?= $i ?>][value]" placeholder="值，多个用逗号隔开" style="flex:2 1 240px">
        </div>
      <?php endfor; ?>
    </div>

    <h3 style="margin:var(--s4) 0 var(--s2)">命中了换成什么</h3>
    <div class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:flex-start">
      <label style="flex:1 1 300px">
        <div class="muted" style="font-size:12px">属性覆盖（一行一个 k=v，会盖到标签属性上）</div>
        <textarea name="attrs_text" rows="3" placeholder="as=h1&#10;class=hero-es" style="width:100%"></textarea>
      </label>
      <label style="flex:1 1 300px">
        <div class="muted" style="font-size:12px">换成这段文字（留空则不改文字）</div>
        <input type="text" name="text" placeholder="例：Hola, pescador" style="width:100%">
      </label>
    </div>
    <label style="display:block;margin-top:var(--s2)">
      <div class="muted" style="font-size:12px">整段替换（写 HTML 就整块换掉，留空则只做上面的覆盖）</div>
      <textarea name="html" rows="4" placeholder="&lt;h1 class=&quot;hero&quot;&gt;Hola, pescador&lt;/h1&gt;" style="width:100%"></textarea>
    </label>

    <div class="row" style="margin-top:var(--s3)">
      <button class="btn btn-primary" type="submit">创建标签版本</button>
      <span class="muted" style="font-size:12px">脚本、iframe、on* 事件属性都会被过滤掉。</span>
    </div>
  </form>
</div>
