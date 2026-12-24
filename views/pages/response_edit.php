<?php
/** @var array $site @var ?array $slot @var array $row @var array $origins @var array $groups @var int $kidsCount @var string $condsText */
$base = '/admin/s/' . $site['slug'];
$id = (string) $row['id'];
$ref = (string) ($slot['ref'] ?? '');
$types = ['download' => '下载', 'html' => 'HTML', 'image' => '图片', 'video' => '视频', 'redirect' => '跳转'];
$type = (string) ($row['type'] ?? 'html');
$payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
$payload = is_array($payload) ? $payload : [];
$isFallback = (int) ($row['is_fallback'] ?? 0) === 1;
$parentId = (string) ($row['parent_id'] ?? '');
$isOrigin = $parentId === '';
$canReparent = !$isOrigin || $kidsCount === 0;
$curGroup = (string) ($row['group_key'] ?? '');
$groupKeys = array_map('strval', array_keys($groups));
if ($curGroup !== '' && !in_array($curGroup, $groupKeys, true)) {
    $groupKeys[] = $curGroup;
}
$advanced = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$back = $base . '/responses' . ($ref !== '' ? '?slot=' . rawurlencode($ref) : '');
?>
<div class="page-head">
  <div>
    <div class="muted" style="font-size:12px;margin-bottom:4px"><a href="<?= Str::h($back) ?>">← 返回动态响应</a></div>
    <h1>编辑<?= $isOrigin ? '本体' : '分身' ?> · <?= Str::h((string) $row['name']) ?></h1>
    <div class="sub">
      投放位 <span class="mono">/r/<?= Str::h($ref) ?></span> · 类型 <?= Str::h($types[$type] ?? $type) ?>
      <?= $isOrigin ? '· 改这里只动本体，不动分身' : '· 改这里只动这个分身，不动本体' ?>
    </div>
  </div>
</div>

<div class="card">
  <form method="post" action="<?= Str::h($base) ?>/responses/<?= Str::h($id) ?>" class="card-pad" style="display:grid;gap:10px">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <input type="hidden" name="type" value="<?= Str::h($type) ?>">

    <div class="grid-2">
      <div class="field">
        <label>名称</label>
        <input type="text" name="name" value="<?= Str::h((string) $row['name']) ?>" required style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>状态</label>
        <select name="status" style="width:100%;margin-top:4px">
          <option value="active" <?= (string) $row['status'] === 'active' ? 'selected' : '' ?>>启用</option>
          <option value="draft" <?= (string) $row['status'] === 'draft' ? 'selected' : '' ?>>草稿</option>
          <option value="paused" <?= (string) $row['status'] === 'paused' ? 'selected' : '' ?>>暂停</option>
        </select>
      </div>
    </div>

    <div class="grid-2">
      <div class="field">
        <label>响应组</label>
        <select name="group_key" style="width:100%;margin-top:4px">
          <option value="">未分组</option>
          <?php foreach ($groupKeys as $gk): ?>
            <option value="<?= Str::h($gk) ?>" <?= $gk === $curGroup ? 'selected' : '' ?>>
              <?= Str::h($gk . (isset($groups[$gk]['name']) && (string) $groups[$gk]['name'] !== '' ? ' · ' . (string) $groups[$gk]['name'] : '')) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <div class="hint">响应组决定这一条在哪一组条件通过后被挑中。</div>
      </div>
      <div class="field">
        <label>血缘</label>
        <select name="parent_id" style="width:100%;margin-top:4px" <?= $canReparent ? '' : 'disabled' ?>>
          <option value="">无（作为本体）</option>
          <?php foreach ($origins as $o): ?>
            <?php if ((string) $o['id'] === $id) { continue; } ?>
            <option value="<?= Str::h((string) $o['id']) ?>" <?= (string) $o['id'] === $parentId ? 'selected' : '' ?>>
              分身于：<?= Str::h((string) $o['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <div class="hint">
          <?= $canReparent ? '选「无」就是本体；选一个本体就成为它的分身（沿用本体载荷，只覆盖差异字段）。' : '这个本体已有 ' . (int) $kidsCount . ' 个分身，不能再改挂到别的本体。' ?>
        </div>
      </div>
    </div>

    <div class="grid-2">
      <div class="field">
        <label>优先级</label>
        <input type="number" name="priority" value="<?= (int) $row['priority'] ?>" style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>权重</label>
        <input type="number" name="weight" value="<?= (int) $row['weight'] ?>" min="1" max="1000" style="width:100%;margin-top:4px">
      </div>
    </div>

    <label class="row" style="gap:6px;font-size:13px">
      <input type="checkbox" name="is_fallback" value="1" <?= $isFallback ? 'checked' : '' ?>>
      兜底（不满足任何条件时使用；勾选后条件不生效）
    </label>

    <div class="field">
      <label>访客拿到什么</label>
      <?php if ($type === 'html'): ?>
        <textarea name="payload_html" rows="5" style="width:100%;margin-top:4px" placeholder="HTML 内容，如 <p>欢迎</p>"><?= Str::h((string) ($payload['html'] ?? '')) ?></textarea>
      <?php else: ?>
        <input type="text" name="payload_asset" value="<?= Str::h((string) ($payload['asset'] ?? '')) ?>" placeholder="资产标识，如 apk-main（媒体库里传过的文件）" style="width:100%;margin-top:4px">
        <input type="text" name="payload_url" value="<?= Str::h((string) ($payload['url'] ?? '')) ?>" placeholder="外部地址，https:// 开头" style="width:100%;margin-top:6px">
        <?php if (isset($payload['media_id']) && (string) $payload['media_id'] !== ''): ?>
          <div class="hint">当前引用的 media_id：<span class="mono"><?= Str::h((string) $payload['media_id']) ?></span>（保留时请填进下面的高级 JSON）</div>
        <?php endif; ?>
      <?php endif; ?>
    </div>

    <details>
      <summary class="muted" style="cursor:pointer;font-size:12.5px">高级：直接写内容 JSON（填了会覆盖上面的表单）</summary>
      <textarea class="input mono" name="payload" rows="3" style="width:100%;margin-top:6px" placeholder='<?= Str::h($advanced) ?>'></textarea>
      <div class="hint">需要保留 status / headers / media_id 等额外字段时，把完整 JSON 填进来。</div>
    </details>

    <div class="field">
      <label>对谁生效（一行一条，留空 = 所有人都拿）</label>
      <textarea class="input mono" name="conditions_text" rows="3" style="width:100%;margin-top:4px"
                placeholder="os = android&#10;country 在 US, CA&#10;utm_source 包含 google"><?= Str::h($condsText) ?></textarea>
      <?php if ($isFallback): ?>
        <div class="hint">这是兜底响应，条件不参与判定；取消勾选「兜底」后这里才会生效。</div>
      <?php endif; ?>
    </div>

    <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
      <button class="btn btn-primary" type="submit">保存修改 →</button>
      <a class="btn" href="<?= Str::h($back) ?>">取消</a>
      <a class="btn" target="_blank" rel="noopener" href="<?= Str::h(ResponsePool::previewUrl($slot ?? [], $id)) ?>">预览这条</a>
    </div>
  </form>
</div>
