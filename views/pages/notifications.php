<?php
/**
 * 通知中心：渠道管理 + 投递日志 + 联系表单留言。
 * @var array $site @var array $channels @var ?array $editChannel @var array $smtp
 * @var bool $smtpReady @var array $deliveries @var array $messages
 * @var array $kinds @var array $events @var array $ctx
 */
$base = '/admin/s/' . rawurlencode((string) $site['slug']);
$flash = (array) ($ctx['flash'] ?? []);
$ec = is_array($editChannel ?? null) ? $editChannel : null;
$ecId = $ec !== null ? (string) ($ec['id'] ?? '') : '';
$ecKind = $ec !== null ? (string) ($ec['kind'] ?? 'email') : 'email';
$ecCfg = $ec !== null && is_array($ec['config'] ?? null) ? $ec['config'] : [];
$ecEvents = $ec !== null && is_array($ec['events'] ?? null) ? $ec['events'] : ['contact.submitted'];
$ecEnabled = $ec !== null ? !empty($ec['enabled']) : true;
$eventLabels = ['contact.submitted' => '联系表单提交', 'notify.test' => '测试通知'];
?>
<div class="page-head">
  <div>
    <h1>通知中心</h1>
    <div class="sub">通知渠道（邮件 SMTP / Webhook / Telegram）· 投递日志 · 联系表单留言。SMTP 在「设置 → 通知」系统级配置。</div>
  </div>
  <div>
    <a class="btn" href="<?= Str::h($base) ?>/settings#notify">SMTP 设置</a>
  </div>
</div>

<?php if (!empty($flash['ok'])): ?><div class="flash flash-ok" style="margin-bottom:var(--s4)"><?= Str::h((string) $flash['ok']) ?></div><?php endif; ?>
<?php if (!empty($flash['err'])): ?><div class="flash flash-err" style="margin-bottom:var(--s4)"><?= Str::h((string) $flash['err']) ?></div><?php endif; ?>

<!-- SMTP 状态 -->
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>发信通道 · SMTP</h2>
    <span class="badge <?= $smtpReady ? 'badge-success' : 'badge-warn' ?>"><?= $smtpReady ? '已就绪' : '未就绪' ?></span>
  </div>
  <div class="card-pad" style="font-size:13px">
    <?php if ($smtpReady): ?>
      <span class="mono"><?= Str::h((string) ($smtp['host'] ?? '')) ?>:<?= (int) ($smtp['port'] ?? 587) ?></span>
      · 加密 <?= Str::h((string) ($smtp['encryption'] ?? 'tls')) ?>
      · 发件人 <?= Str::h((string) ($smtp['from_email'] ?? '')) ?>
      （改配置到 <a href="<?= Str::h($base) ?>/settings#notify">设置 → 通知</a>）
    <?php else: ?>
      <span class="muted">系统 SMTP 尚未启用/配置。邮件类型的通知渠道发送时会失败，请先到 <a href="<?= Str::h($base) ?>/settings#notify">设置 → 通知</a> 配置。</span>
    <?php endif; ?>
  </div>
</div>

<!-- 渠道管理 -->
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>通知渠道</h2>
    <span class="muted" style="font-size:12.5px">启用且订阅事件的渠道会收到对应通知；支持邮件 / Webhook / Telegram</span>
  </div>

  <form method="post" action="<?= Str::h($base) ?>/notifications/channels" class="card-pad" style="border-top:1px solid var(--c-border)">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <?php if ($ecId !== ''): ?>
      <input type="hidden" name="id" value="<?= Str::h($ecId) ?>">
      <input type="hidden" name="kind" value="<?= Str::h($ecKind) ?>">
    <?php endif; ?>
    <div class="grid-2">
      <div class="field">
        <label for="nt-kind">渠道类型</label>
        <?php if ($ecId !== ''): ?>
          <input class="input" type="text" id="nt-kind" value="<?= Str::h($kinds[$ecKind]['label'] ?? $ecKind) ?>" disabled>
        <?php else: ?>
          <select class="input" id="nt-kind" name="kind">
            <?php foreach ($kinds as $k => $meta): ?>
              <option value="<?= Str::h($k) ?>" <?= $k === $ecKind ? 'selected' : '' ?>><?= Str::h((string) $meta['label']) ?></option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
      </div>
      <div class="field">
        <label for="nt-name">渠道名称</label>
        <input class="input" type="text" id="nt-name" name="name" value="<?= Str::h((string) ($ec['name'] ?? '')) ?>" placeholder="例如：客服邮箱 / Telegram 群" maxlength="60">
      </div>
    </div>

    <!-- 邮件配置 -->
    <div data-kind-fields="email" <?= $ecKind !== 'email' ? 'hidden' : '' ?>>
      <div class="grid-2">
        <div class="field">
          <label for="nt-to">收件邮箱（多个用逗号分隔）</label>
          <input class="input" type="text" id="nt-to" name="to" value="<?= Str::h((string) ($ecCfg['to'] ?? '')) ?>" placeholder="support@example.com, ops@example.com">
        </div>
        <div class="field">
          <label for="nt-prefix">主题前缀（可选）</label>
          <input class="input" type="text" id="nt-prefix" name="subject_prefix" value="<?= Str::h((string) ($ecCfg['subject_prefix'] ?? '')) ?>" placeholder="[vintedl]" maxlength="80">
        </div>
      </div>
      <?php if (!$smtpReady): ?><div class="hint muted" style="margin-bottom:var(--s3)">⚠ 系统 SMTP 未就绪，邮件渠道暂时无法发送。请先到 <a href="<?= Str::h($base) ?>/settings#notify">设置 → 通知</a> 配置。</div><?php endif; ?>
    </div>

    <!-- Webhook 配置 -->
    <div data-kind-fields="webhook" <?= $ecKind !== 'webhook' ? 'hidden' : '' ?>>
      <div class="grid-2">
        <div class="field">
          <label for="nt-url">Webhook URL</label>
          <input class="input" type="url" id="nt-url" name="url" value="<?= Str::h((string) ($ecCfg['url'] ?? '')) ?>" placeholder="https://example.com/hook">
        </div>
        <div class="field">
          <label for="nt-secret">签名密钥（可选，HMAC-SHA256）</label>
          <input class="input" type="password" id="nt-secret" name="secret" value="" placeholder="<?= !empty($ecCfg['secret']) ? '已保存（留空保持不变）' : '' ?>" autocomplete="new-password">
        </div>
      </div>
      <div class="hint muted" style="margin-bottom:var(--s3)">POST JSON：<span class="mono">{event, site_id, site_name, sent_at, data}</span>；带密钥时附 <span class="mono">X-Notify-Signature: sha256=…</span>。</div>
    </div>

    <!-- Telegram 配置 -->
    <div data-kind-fields="telegram" <?= $ecKind !== 'telegram' ? 'hidden' : '' ?>>
      <div class="grid-2">
        <div class="field">
          <label for="nt-token">Bot Token（留空保持不变）</label>
          <input class="input" type="password" id="nt-token" name="bot_token" value="" placeholder="<?= !empty($ecCfg['bot_token']) ? '已保存（留空保持不变）' : '123456:ABC-DEF...' ?>" autocomplete="new-password">
        </div>
        <div class="field">
          <label for="nt-chat">Chat ID</label>
          <input class="input" type="text" id="nt-chat" name="chat_id" value="<?= Str::h((string) ($ecCfg['chat_id'] ?? '')) ?>" placeholder="-1001234567890 或 @channel">
        </div>
      </div>
    </div>

    <div class="field" style="margin-bottom:var(--s3)">
      <label>订阅事件</label>
      <div style="display:flex;gap:16px;flex-wrap:wrap">
        <?php foreach ($eventLabels as $ev => $lbl): ?>
          <label class="checkbox"><input type="checkbox" name="events[]" value="<?= Str::h($ev) ?>" style="width:auto" <?= in_array($ev, $ecEvents, true) || in_array('*', $ecEvents, true) ? 'checked' : '' ?>> <?= Str::h($lbl) ?> <span class="muted mono" style="font-size:11px"><?= Str::h($ev) ?></span></label>
        <?php endforeach; ?>
      </div>
    </div>

    <input type="hidden" name="enabled" value="0">
    <label class="checkbox" style="margin-bottom:var(--s3)"><input type="checkbox" name="enabled" value="1" style="width:auto" <?= $ecEnabled ? 'checked' : '' ?>> 启用该渠道</label>
    <div class="row" style="gap:8px">
      <button class="btn btn-primary" type="submit"><?= $ecId !== '' ? '保存修改' : '添加渠道' ?></button>
      <?php if ($ecId !== ''): ?><a class="btn" href="<?= Str::h($base) ?>/notifications">取消编辑</a><?php endif; ?>
    </div>
  </form>

  <?php if (empty($channels)): ?>
    <div class="card-pad muted" style="border-top:1px solid var(--c-border)">还没有通知渠道。上面添加一个后，联系表单提交等事件就会推送过去。</div>
  <?php else: ?>
    <table class="table" style="width:100%;border-top:1px solid var(--c-border)">
      <thead><tr><th>状态</th><th>类型</th><th>名称</th><th>订阅事件</th><th>配置</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($channels as $ch): ?>
        <?php
        $cfg = is_array($ch['config'] ?? null) ? $ch['config'] : [];
        $kind = (string) $ch['kind'];
        $summary = $kind === 'email'
            ? (string) ($cfg['to'] ?? '')
            : ($kind === 'webhook' ? (string) ($cfg['url'] ?? '') : ('chat ' . (string) ($cfg['chat_id'] ?? '')));
        ?>
        <tr>
          <td><?php if (!empty($ch['enabled'])): ?><span class="badge badge-success">启用</span><?php else: ?><span class="badge badge-muted">停用</span><?php endif; ?></td>
          <td><?= Str::h((string) ($kinds[$kind]['label'] ?? $kind)) ?></td>
          <td><?= Str::h((string) $ch['name']) ?></td>
          <td style="font-size:12px"><?= Str::h(implode(', ', array_map(static fn($e) => (string) $e, (array) ($ch['events'] ?? [])))) ?></td>
          <td class="mono" style="font-size:11.5px;max-width:220px;word-break:break-all"><?= Str::h($summary) ?></td>
          <td style="white-space:nowrap;text-align:right">
            <form method="post" action="<?= Str::h($base) ?>/notifications/channels/<?= Str::h((string) $ch['id']) ?>/test" style="display:inline">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <button class="btn btn-sm" type="submit">测试</button>
            </form>
            <a class="btn btn-sm" href="<?= Str::h($base) ?>/notifications?edit=<?= Str::h(rawurlencode((string) $ch['id'])) ?>">编辑</a>
            <form method="post" action="<?= Str::h($base) ?>/notifications/channels/<?= Str::h((string) $ch['id']) ?>/toggle" style="display:inline">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <button class="btn btn-sm" type="submit"><?= !empty($ch['enabled']) ? '停用' : '启用' ?></button>
            </form>
            <form method="post" action="<?= Str::h($base) ?>/notifications/channels/<?= Str::h((string) $ch['id']) ?>/delete" style="display:inline" onsubmit="return confirm('删除该通知渠道？')">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <button class="btn btn-sm btn-danger" type="submit">删除</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<!-- 投递日志 -->
<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>投递日志</h2>
    <span class="muted" style="font-size:12.5px">最近 30 条；失败可重试</span>
  </div>
  <?php if (empty($deliveries)): ?>
    <div class="card-pad muted">暂无投递记录。</div>
  <?php else: ?>
    <table class="table" style="width:100%">
      <thead><tr><th>时间</th><th>渠道</th><th>事件</th><th>状态</th><th>错误</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($deliveries as $d): ?>
        <tr>
          <td class="muted" style="font-size:12px;white-space:nowrap"><?= Str::h(Views::time((string) $d['created_at'])) ?></td>
          <td style="font-size:12.5px"><?= Str::h((string) ($d['channel_name'] ?? '(已删除)')) ?></td>
          <td class="mono" style="font-size:12px"><?= Str::h((string) $d['event']) ?></td>
          <td>
            <?php if ((string) $d['status'] === 'sent'): ?><span class="badge badge-success">已发送</span>
            <?php elseif ((string) $d['status'] === 'failed'): ?><span class="badge badge-danger">失败</span>
            <?php else: ?><span class="badge badge-warn"><?= Str::h((string) $d['status']) ?></span><?php endif; ?>
          </td>
          <td class="muted" style="font-size:12px;max-width:280px;word-break:break-word"><?= Str::h((string) $d['last_error']) ?></td>
          <td style="text-align:right">
            <?php if ((string) $d['status'] === 'failed'): ?>
              <form method="post" action="<?= Str::h($base) ?>/notifications/deliveries/<?= Str::h((string) $d['id']) ?>/retry" style="display:inline">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit">重试</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<!-- 联系留言 -->
<div class="card">
  <div class="card-head">
    <h2>联系表单留言</h2>
    <span class="muted" style="font-size:12.5px">最近 30 条 · 提交时会自动触发通知渠道</span>
  </div>
  <?php if (empty($messages)): ?>
    <div class="card-pad muted">还没有收到留言。在页面正文放 <span class="mono">[[contact:form]]</span> 即可生成联系表单。</div>
  <?php else: ?>
    <table class="table" style="width:100%">
      <thead><tr><th>时间</th><th>发件人</th><th>主题 / 内容</th><th>来源页</th><th>状态</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($messages as $m): ?>
        <tr>
          <td class="muted" style="font-size:12px;white-space:nowrap"><?= Str::h(Views::time((string) $m['created_at'])) ?></td>
          <td style="font-size:12.5px">
            <div><?= Str::h((string) $m['name']) ?></div>
            <div class="muted mono" style="font-size:11.5px"><?= Str::h((string) $m['email']) ?></div>
          </td>
          <td style="max-width:380px">
            <?php if ((string) $m['subject'] !== ''): ?><div style="font-weight:600;font-size:13px"><?= Str::h((string) $m['subject']) ?></div><?php endif; ?>
            <div class="muted" style="font-size:12.5px;white-space:pre-wrap"><?= Str::h((string) $m['message']) ?></div>
          </td>
          <td class="mono muted" style="font-size:11.5px"><?= Str::h((string) $m['page']) ?></td>
          <td>
            <?php $st = (string) $m['status']; ?>
            <span class="badge <?= $st === 'new' ? 'badge-warn' : ($st === 'spam' ? 'badge-danger' : 'badge-muted') ?>"><?= $st === 'new' ? '新留言' : ($st === 'spam' ? '垃圾' : '已读') ?></span>
          </td>
          <td style="white-space:nowrap;text-align:right">
            <?php if ((string) $m['status'] !== 'read'): ?>
              <form method="post" action="<?= Str::h($base) ?>/notifications/messages/<?= Str::h((string) $m['id']) ?>/status" style="display:inline">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <input type="hidden" name="status" value="read">
                <button class="btn btn-sm" type="submit">标记已读</button>
              </form>
            <?php endif; ?>
            <form method="post" action="<?= Str::h($base) ?>/notifications/messages/<?= Str::h((string) $m['id']) ?>/delete" style="display:inline" onsubmit="return confirm('删除这条留言？')">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <button class="btn btn-sm btn-danger" type="submit">删除</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<script>
(function () {
  var sel = document.querySelector('select#nt-kind');
  if (!sel) { return; }
  var groups = document.querySelectorAll('[data-kind-fields]');
  function sync() {
    for (var i = 0; i < groups.length; i++) {
      groups[i].hidden = groups[i].getAttribute('data-kind-fields') !== sel.value;
    }
  }
  sel.addEventListener('change', sync);
  sync();
})();
</script>
