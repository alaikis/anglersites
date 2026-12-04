<?php
/** @var array $site */
/** @var array $user */
/** @var string $mode off|record|enforce */
/** @var bool $emergency */
/** @var array $rules */
/** @var array $members */
/** @var array $snapshot */
/** @var array $logs */
/** @var ?array $unlock */
$base = '/admin/s/' . $site['slug'];
$labels = Access::MODE_LABELS;
$decideDeny = (string) ($snapshot['decision'] ?? 'allow') === 'deny';
$modeTone = $mode === 'enforce' ? 'badge-success' : ($mode === 'record' ? 'badge-warn' : 'badge-muted');
?>
<div class="page-head">
  <div>
    <h1>访问控制</h1>
    <p class="sub">限制后台登录的来源地区 / IP / 时段。默认关闭，规则为空时一律放行。</p>
  </div>
  <span class="badge <?= $modeTone ?>"><?= Str::h($labels[$mode] ?? $mode) ?></span>
</div>

<?php if ($emergency): ?>
  <div class="alert alert-error" style="margin-bottom:var(--s4)">
    .env 里的急救开关 <code>AUTH_GUARD_EMERGENCY=1</code> 正在生效，所有地区校验被跳过。排查完记得关掉。
  </div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:var(--s4);margin-bottom:var(--s4)">
  <div class="card">
    <h2 style="margin-top:0">校验模式</h2>
    <form method="post" action="<?= $base ?>/access/mode">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <?php foreach ($labels as $k => $label): ?>
        <?php
          $desc = '完全不判定，规则只存不生效。';
          if ($k === 'record') {
              $desc = '照常判定并写审计日志，但不拦截任何人，建议先跑一周看日志。';
          } elseif ($k === 'enforce') {
              $desc = '命中黑名单就拒绝，直接拦人。';
          }
        ?>
        <label class="row" style="gap:var(--s2);align-items:flex-start;padding:8px 0;cursor:pointer">
          <input type="radio" name="mode" value="<?= Str::h($k) ?>" <?= $mode === $k ? 'checked' : '' ?> style="margin-top:4px">
          <span>
            <strong><?= Str::h($label) ?></strong>
            <span class="hint" style="display:block"><?= Str::h($desc) ?></span>
          </span>
        </label>
      <?php endforeach; ?>
      <button class="btn btn-primary" type="submit">保存模式</button>
    </form>
  </div>

  <div class="card">
    <h2 style="margin-top:0">当前访问快照</h2>
    <table class="table">
      <tbody>
        <tr><th style="width:34%">来源 IP</th><td><code><?= Str::h((string) ($snapshot['ip'] ?? '')) ?></code></td></tr>
        <tr><th>国家 / 地区</th><td><?= Str::h((string) (($snapshot['ctx']['country'] ?? '') !== '' ? $snapshot['ctx']['country'] : '未知')) ?></td></tr>
        <tr><th>城市</th><td><?= Str::h((string) (($snapshot['ctx']['city'] ?? '') !== '' ? $snapshot['ctx']['city'] : '未知')) ?></td></tr>
        <tr><th>判定结果</th><td>
          <span class="badge <?= $decideDeny ? 'badge-danger' : 'badge-success' ?>"><?= $decideDeny ? '会被拦下' : '放行' ?></span>
          <span class="hint"><?= Str::h((string) ($snapshot['reason'] ?? '')) ?></span>
        </td></tr>
      </tbody>
    </table>
    <p class="hint" style="margin-bottom:0">Geo 查不到、内网或回环 IP 一律按“不匹配”处理，避免规则被绕过。</p>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <h2 style="margin-top:0">规则（<?= count($rules) ?> 条）</h2>
  <?php if ($rules === []): ?>
    <p class="hint">还没有规则。空规则 = 放行所有人。</p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr><th>作用范围</th><th>效果</th><th>条件</th><th>备注</th><th>状态</th><th></th></tr>
      </thead>
      <tbody>
        <?php foreach ($rules as $r): ?>
          <tr>
            <td><?= ($r['scope'] ?? 'site') === 'user' ? '账号 · ' . Str::h((string) ($r['user_name'] ?? '')) : '整站' ?></td>
            <td>
              <span class="badge <?= ($r['effect'] ?? 'allow') === 'allow' ? 'badge-success' : 'badge-danger' ?>">
                <?= ($r['effect'] ?? 'allow') === 'allow' ? '白名单' : '黑名单' ?>
              </span>
            </td>
            <td><code style="white-space:pre-wrap"><?= Str::h((string) ($r['summary'] ?? '')) ?></code></td>
            <td><?= Str::h((string) ($r['note'] ?? '')) ?></td>
            <td><span class="badge <?= (int) ($r['enabled'] ?? 1) === 1 ? 'badge-success' : 'badge-muted' ?>"><?= (int) ($r['enabled'] ?? 1) === 1 ? '启用' : '停用' ?></span></td>
            <td>
              <div class="row" style="gap:var(--s2);justify-content:flex-end">
                <form method="post" action="<?= $base ?>/access/rules/<?= Str::h((string) $r['id']) ?>/toggle">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm" type="submit"><?= (int) ($r['enabled'] ?? 1) === 1 ? '停用' : '启用' ?></button>
                </form>
                <form method="post" action="<?= $base ?>/access/rules/<?= Str::h((string) $r['id']) ?>/delete" onsubmit="return confirm('删除这条规则？')">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm btn-danger" type="submit">删除</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <p class="hint" style="margin-bottom:0">同一字段内多个值用英文逗号分隔（例如 <code>CN,HK</code>），字段之间是“并且”。白名单优先于黑名单，账号级规则优先于整站规则。</p>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <h2 style="margin-top:0">新增规则</h2>
  <form method="post" action="<?= $base ?>/access/rules">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:var(--s3)">
      <div class="field">
        <label>作用范围</label>
        <select name="scope">
          <option value="site">整站（所有成员）</option>
          <option value="user">指定账号</option>
        </select>
        <div class="hint">选“指定账号”时下面必须选人。</div>
      </div>
      <div class="field">
        <label>账号</label>
        <select name="user_id">
          <option value="">（整站规则无需选择）</option>
          <?php foreach ($members as $m): ?>
            <option value="<?= Str::h((string) $m['id']) ?>"><?= Str::h((string) ($m['email'] ?? $m['id'])) ?> · <?= Str::h((string) ($m['role'] ?? '')) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label>效果</label>
        <select name="effect">
          <option value="allow">白名单（只允许这些）</option>
          <option value="deny">黑名单（禁止这些）</option>
        </select>
      </div>
      <div class="field">
        <label>国家代码</label>
        <input type="text" name="country" placeholder="US,CN" maxlength="90">
      </div>
      <div class="field">
        <label>省 / 州</label>
        <input type="text" name="region" placeholder="California,New York">
      </div>
      <div class="field">
        <label>城市</label>
        <input type="text" name="city" placeholder="San Francisco">
      </div>
      <div class="field">
        <label>IP / 网段</label>
        <input type="text" name="ip_cidr" placeholder="1.2.3.4, 10.0.0.0/8">
      </div>
      <div class="field">
        <label>ASN</label>
        <input type="text" name="asn" placeholder="4134,13335">
      </div>
      <div class="field">
        <label>允许时段（起）</label>
        <input type="time" name="time_from">
      </div>
      <div class="field">
        <label>允许时段（止）</label>
        <input type="time" name="time_to">
      </div>
      <div class="field">
        <label>备注</label>
        <input type="text" name="note" placeholder="例如：只允许公司出口 IP">
      </div>
    </div>
    <div class="field">
      <label>仅在这些星期生效（不选 = 每天）</label>
      <div class="row" style="gap:var(--s3);flex-wrap:wrap">
        <?php foreach (Access::WEEKDAYS as $i => $d): ?>
          <label class="row" style="gap:6px;align-items:center">
            <input type="checkbox" name="days[]" value="<?= $i + 1 ?>"> <?= Str::h($d) ?>
          </label>
        <?php endforeach; ?>
      </div>
    </div>
    <button class="btn btn-primary" type="submit">保存规则</button>
    <span class="hint">至少填一个条件；国家代码两位大写字母；时段格式 HH:MM 且起早于止。</span>
  </form>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <h2 style="margin-top:0">一次性解锁码</h2>
  <p class="hint">出差到被限制地区时的急救通道：先在还能进来的地方生成，登录页填上就能临时通行 2 小时。</p>
  <?php if (!empty($unlock['code'])): ?>
    <div class="alert alert-ok" style="margin-bottom:var(--s3)">
      解锁码：<strong style="font-family:ui-monospace,monospace;font-size:17px;letter-spacing:2px"><?= Str::h((string) $unlock['code']) ?></strong>
      <div class="hint">有效期至 <?= Str::h((string) $unlock['expires_at']) ?>，只能用一次，刷新后不再显示。</div>
    </div>
  <?php endif; ?>
  <form method="post" action="<?= $base ?>/access/unlock">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <button class="btn" type="submit">生成解锁码</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0">最近判定记录</h2>
  <?php if ($logs === []): ?>
    <p class="hint">还没有记录。切到“只记录不拦截”跑一段时间再来看。</p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr><th style="width:170px">时间</th><th>动作</th><th>结果</th><th>详情</th></tr>
      </thead>
      <tbody>
        <?php foreach ($logs as $l): ?>
          <tr>
            <td><span class="hint"><?= Str::h((string) ($l['ts'] ?? '')) ?></span></td>
            <td><code><?= Str::h((string) ($l['action'] ?? '')) ?></code></td>
            <td><?= Str::h((string) ($l['result'] ?? '')) ?></td>
            <td><code style="white-space:pre-wrap;font-size:12px"><?= Str::h((string) ($l['diff_json'] ?? '')) ?></code></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
