<?php
/** @var array $site @var array $collection @var array $entry @var array $variant @var array $payload @var array $souls @var string $condsText */
$base = '/admin/s/' . $site['slug'];
$eid = (string) $entry['id'];
$vid = (string) $variant['id'];
$back = $base . '/entries/' . $eid . '/variants';
$title = (string) ($entry['data']['title'] ?? $entry['slug']);
$ok = trim((string) (Req::query('ok') ?? ''));
$err = trim((string) (Req::query('err') ?? ''));
$fields = array_values(array_filter((array) ($collection['fields'] ?? []), static function (array $f): bool {
    $t = (string) ($f['type'] ?? '');
    return in_array($t, ['string', 'text', 'html', 'richtext', 'markdown'], true);
}));
?>
<div class="page-head">
  <div>
    <div class="muted" style="font-size:12px;margin-bottom:4px"><a href="<?= Str::h($back) ?>">← 返回内容变体</a></div>
    <h1>编辑分身 · <?= Str::h((string) $variant['name']) ?></h1>
    <div class="sub">
      本体：<a href="<?= Str::h($base . '/entries/' . $eid) ?>"><?= Str::h($title) ?></a>
      · 受众条件组命中时，用这里填的字段替换本体；留空 = 沿用本体
    </div>
  </div>
  <div class="row" style="gap:8px">
    <a class="btn btn-sm" target="_blank" rel="noopener" href="<?= Str::h($base . '/entries/' . $eid . '/variants/' . $vid . '/preview') ?>">预览分身</a>
    <a class="btn btn-sm" href="<?= Str::h($back) ?>">管理变体</a>
  </div>
</div>

<?php if ($ok !== ''): ?><div class="alert alert-ok"><?= Str::h($ok) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="alert alert-error"><?= Str::h($err) ?></div><?php endif; ?>

<div class="card">
  <form method="post" action="<?= Str::h($base . '/entries/' . $eid . '/variants/' . $vid . '/edit') ?>" class="card-pad" style="display:grid;gap:10px">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">

    <div class="grid-2">
      <div class="field">
        <label>分身名称</label>
        <input type="text" name="name" value="<?= Str::h((string) $variant['name']) ?>" required style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>状态</label>
        <select name="status" style="width:100%;margin-top:4px">
          <option value="active" <?= (string) $variant['status'] === 'active' ? 'selected' : '' ?>>启用</option>
          <option value="paused" <?= (string) $variant['status'] === 'paused' ? 'selected' : '' ?>>暂停</option>
        </select>
      </div>
    </div>

    <div class="grid-2">
      <div class="field">
        <label>受众条件组</label>
        <select name="soul_id" style="width:100%;margin-top:4px">
          <option value="">不引用（用下面的条件）</option>
          <?php foreach ($souls as $s): $sid = (string) $s['id']; ?>
            <option value="<?= Str::h($sid) ?>" <?= $sid === (string) ($variant['soul_id'] ?? '') ? 'selected' : '' ?>>
              <?= Str::h((string) $s['name']) ?>（<?= Str::h((string) $s['status']) ?>）
            </option>
          <?php endforeach; ?>
        </select>
        <div class="hint">引用受众条件组后，条件归组管；这里填的条件不生效。</div>
      </div>
      <div class="field">
        <label>优先级</label>
        <input type="number" name="priority" value="<?= (int) $variant['priority'] ?>" style="width:100%;margin-top:4px">
      </div>
    </div>

    <div class="field">
      <label>条件（未引用受众条件组时生效，一行一条）</label>
      <textarea class="input mono" name="conditions_text" rows="3" style="width:100%;margin-top:4px"
                placeholder="country 在 ES, MX&#10;device = mobile"><?= Str::h($condsText) ?></textarea>
    </div>

    <div class="card" style="box-shadow:none;border:1px solid var(--c-border)">
      <div class="card-head"><h2 style="font-size:14px">这个分身的内容</h2><span class="muted" style="font-size:12px">留空 = 沿用本体</span></div>
      <div class="card-pad" style="display:grid;gap:10px">
        <?php foreach ($fields as $f): $slug = (string) $f['slug']; $type = (string) $f['type']; $val = (string) ($payload[$slug] ?? ''); ?>
          <div class="field">
            <label><?= Str::h((string) $f['label']) ?> <span class="mono muted" style="font-size:11px"><?= Str::h($slug) ?></span></label>
            <?php if (in_array($type, ['text', 'html', 'richtext', 'markdown'], true)): ?>
              <textarea class="input mono" name="pv_<?= Str::h($slug) ?>" rows="<?= $type === 'string' ? 2 : 6 ?>" style="width:100%;margin-top:4px"><?= Str::h($val) ?></textarea>
            <?php else: ?>
              <input type="text" name="pv_<?= Str::h($slug) ?>" value="<?= Str::h($val) ?>" style="width:100%;margin-top:4px">
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <details>
      <summary class="muted" style="cursor:pointer;font-size:12.5px">高级：直接写内容 JSON（填了会覆盖上面的字段）</summary>
      <textarea class="input mono" name="payload_json" rows="4" style="width:100%;margin-top:6px"
                placeholder='<?= Str::h((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>'></textarea>
    </details>

    <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
      <button class="btn btn-primary" type="submit">保存分身 →</button>
      <a class="btn" href="<?= Str::h($back) ?>">取消</a>
      <span class="muted" style="font-size:12px">保存后，下一次受众命中时生效</span>
    </div>
  </form>
</div>
