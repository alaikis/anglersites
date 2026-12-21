<?php
/** @var array $site @var array $channels @var string $csrf */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>广告转发渠道</h1>
    <div class="sub">转发目标渠道（DB 化）：official 直连平台 API / app_proxy 转发到中央应用。事件按启用渠道 fan-out，结果落 ads_events。</div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)" id="channel-create">
  <div class="card-head">
    <h2>新建渠道</h2>
    <span class="muted" style="font-size:12.5px">official 渠道凭据可留空（用站点既有配置）；app_proxy 填 endpoint + auth_header（代理令牌）</span>
  </div>
  <form method="post" action="<?= Str::h($base) ?>/ads/channels" class="card-pad" style="display:grid;gap:10px">
    <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
    <div class="grid-2">
      <div class="field">
        <label>名称</label>
        <input type="text" name="name" placeholder="如 Meta 主像素 / sprites.ai 代理" style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>类型</label>
        <select name="channel_type" style="width:100%;margin-top:4px">
          <option value="official">official（直连平台 API）</option>
          <option value="app_proxy">app_proxy（转发到中央应用）</option>
        </select>
      </div>
      <div class="field">
        <label>平台</label>
        <select name="platform" style="width:100%;margin-top:4px">
          <option value="meta">meta</option>
          <option value="ga4">ga4</option>
          <option value="google_ads">google_ads</option>
          <option value="sprites_ai">sprites_ai</option>
        </select>
      </div>
      <div class="field">
        <label>端点（app_proxy 必填）</label>
        <input type="text" name="endpoint" placeholder="https://sprites.ai/api/ad-forward" style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>凭据头（留空=用站点既有凭据）</label>
        <input type="text" name="auth_header" placeholder="Bearer xxx / API key" style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>去重键 dedup_key</label>
        <input type="text" name="dedup_key" placeholder="同平台+类型下区分渠道，留空=主渠道" style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>载荷映射 payload_json（可选）</label>
        <input type="text" name="payload_json" placeholder='如 {"pixel_id":"123","test_event_code":"TEST"}' style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>优先级（小=先转）</label>
        <input type="number" name="priority" value="100" style="width:100%;margin-top:4px">
      </div>
      <div class="field">
        <label>状态</label>
        <select name="status" style="width:100%;margin-top:4px">
          <option value="active">active</option>
          <option value="inactive">inactive</option>
        </select>
      </div>
      <div class="field">
        <label>启用</label>
        <select name="enabled" style="width:100%;margin-top:4px">
          <option value="1">启用</option>
          <option value="0">停用</option>
        </select>
      </div>
    </div>
    <div class="row" style="gap:8px;align-items:center">
      <button class="btn btn-primary" type="submit">创建渠道</button>
    </div>
  </form>
</div>

<div class="card" style="margin-bottom:var(--s4)" id="channel-list">
  <div class="card-head">
    <h2>渠道列表</h2>
    <span class="muted" style="font-size:12.5px"><?= count($channels) ?> 个渠道</span>
  </div>
  <?php if ($channels === []): ?>
    <div class="card-pad muted" style="font-size:13px">
      暂无渠道。未配置渠道时，转发自动回退到旧多账户逻辑（site_ad_accounts + 旧 settings）。
    </div>
  <?php else: ?>
    <table class="data-table">
      <thead><tr><th>名称</th><th>类型</th><th>平台</th><th>启用</th><th>优先级</th><th style="width:100px">操作</th></tr></thead>
      <tbody>
      <?php foreach ($channels as $ch): $chId = rawurlencode((string) $ch['id']); ?>
        <tr>
          <td><?= Str::h((string) ($ch['name'] !== '' ? $ch['name'] : $ch['id'])) ?></td>
          <td>
            <?php if ((string) $ch['channel_type'] === 'official'): ?>
              <span class="badge badge-success"><span class="dot"></span>official</span>
            <?php else: ?>
              <span class="badge badge-warn"><span class="dot"></span>app_proxy</span>
            <?php endif; ?>
          </td>
          <td><code><?= Str::h((string) $ch['platform']) ?></code></td>
          <td>
            <form method="post" action="<?= Str::h($base) ?>/ads/channels/<?= $chId ?>/update" style="display:inline">
              <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
              <input type="hidden" name="enabled" value="<?= $ch['enabled'] ? 0 : 1 ?>">
              <button class="btn btn-sm" type="submit"><?= $ch['enabled'] ? '停用' : '启用' ?></button>
            </form>
          </td>
          <td><?= (int) $ch['priority'] ?></td>
          <td>
            <form method="post" action="<?= Str::h($base) ?>/ads/channels/<?= $chId ?>/delete" style="display:inline">
              <input type="hidden" name="_csrf" value="<?= Str::h($csrf) ?>">
              <button class="btn btn-sm" type="submit" onclick="return confirm('删除渠道 <?= Str::h((string) $ch['id']) ?>？')">删除</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <div class="card-pad">
    <div class="hint muted" style="font-size:12px">
      渠道凭据存数据库（auth_header 原样保存）；转发时 official 渠道空凭据回退站点既有配置，app_proxy 渠道以渠道 endpoint + auth_header 发往中央应用。
      亦可通过 MCP <code>ads_channels_list</code> / <code>ads_channel_create</code> / <code>ads_channel_test</code> 管理。
    </div>
  </div>
</div>
