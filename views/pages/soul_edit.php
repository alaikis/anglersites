<?php
/** @var array $site @var array $soul @var array $opLabels @var array $fields */
$base = '/admin/s/' . Str::h((string) $site['slug']);
$sid = (string) $soul['id'];
$act = $base . '/souls/' . rawurlencode($sid);
$conds = json_decode((string) ($soul['conditions_json'] ?? ''), true) ?: ['all' => []];
$rows = is_array($conds['all'] ?? null) ? $conds['all'] : [];
if ($rows === []) {
    $rows = [['field' => '', 'op' => 'eq', 'value' => '']];
}
?>
<div class="page-head">
  <div>
    <div class="muted" style="font-size:12px;margin-bottom:4px"><a href="<?= $base ?>/souls">← 返回受众条件组</a></div>
    <h1>编辑受众条件组 · <?= Str::h((string) $soul['name']) ?></h1>
    <div class="sub">多行之间是「同时满足(AND)」；同一条多个值用逗号分隔。</div>
  </div>
</div>

<form method="post" action="<?= Str::h($act) ?>" class="card">
  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
  <div class="card-pad">
    <div class="grid-2">
      <div class="field">
        <label>名称</label>
        <input type="text" name="name" value="<?= Str::h((string) $soul['name']) ?>" required>
      </div>
      <div class="field">
        <label>状态</label>
        <select name="status">
          <option value="active" <?= (string) $soul['status'] === 'active' ? 'selected' : '' ?>>启用</option>
          <option value="paused" <?= (string) $soul['status'] !== 'active' ? 'selected' : '' ?>>暂停</option>
        </select>
      </div>
    </div>

    <div id="cond-rows">
      <?php foreach ($rows as $i => $r): ?>
        <div class="row cond-row" style="gap:var(--s2);flex-wrap:wrap;margin-top:var(--s2)">
          <select name="cond[<?= $i ?>][field]" style="flex:1 1 200px">
            <option value="">（不限字段）</option>
            <?php foreach ($fields as $fld): ?>
              <option value="<?= Str::h($fld) ?>" <?= (string) ($r['field'] ?? '') === $fld ? 'selected' : '' ?>><?= Str::h($fld) ?></option>
            <?php endforeach; ?>
          </select>
          <select name="cond[<?= $i ?>][op]" style="flex:0 0 160px">
            <?php foreach ($opLabels as $op => $lb): ?>
              <option value="<?= Str::h($op) ?>" <?= (string) ($r['op'] ?? '') === $op ? 'selected' : '' ?>><?= Str::h($lb) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="text" name="cond[<?= $i ?>][value]" value="<?= Str::h(is_array($r['value'] ?? null) ? implode(',', $r['value']) : (string) ($r['value'] ?? '')) ?>" placeholder="值，多个用逗号分隔" style="flex:2 1 240px">
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="card-pad row" style="gap:8px;border-top:1px solid var(--c-border)">
    <button class="btn btn-primary" type="submit">保存受众条件组</button>
    <a class="btn" href="<?= $base ?>/souls">取消</a>
  </div>
</form>
