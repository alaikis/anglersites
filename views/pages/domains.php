<?php
/** @var array $site */ /** @var array $domains */ /** @var ?array $probe */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>域名</h1>
    <div class="sub">一个站点可以绑多个域名；主域用于生成对外链接，别名域 301 到主域。</div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>已绑定</h2><span class="muted" style="font-size:12.5px"><?= count($domains) ?> 个</span></div>
  <?php if (!$domains): ?>
    <div class="empty"><h3>还没有域名</h3><p>先在下面填一个，比如 shop.example.com。</p></div>
  <?php else: ?>
    <table>
      <thead>
      <tr><th>域名</th><th style="width:96px">角色</th><th style="width:130px">证书/接入</th><th style="width:130px">解析探测</th><th style="width:190px">操作</th></tr>
      </thead>
      <tbody>
      <?php foreach ($domains as $d): ?>
        <tr>
          <td>
            <span class="mono"><?= Str::h((string) $d['hostname']) ?></span>
            <?= (int) $d['is_primary'] === 1 ? ' <span class="badge badge-success">主域</span>' : '' ?>
          </td>
          <td class="muted"><?= Str::h((string) $d['role']) ?></td>
          <td>
            <?php if ($d['cf_status'] === 'active'): ?>
              <span class="badge badge-success"><span class="dot"></span>已生效</span>
            <?php elseif ($d['cf_status'] === 'pending'): ?>
              <span class="badge badge-warn"><span class="dot"></span>待验证</span>
            <?php else: ?>
              <span class="badge badge-muted"><?= Str::h((string) $d['cf_status']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($d['dns_status'] === 'ok'): ?>
              <span class="badge badge-success">解析正常</span>
            <?php elseif ($d['dns_status'] === 'pending'): ?>
              <span class="badge badge-warn">未生效</span>
            <?php else: ?>
              <span class="badge badge-muted">未探测</span>
            <?php endif; ?>
          </td>
          <td>
            <div class="row" style="gap:var(--s2)">
              <?php if ((int) $d['is_primary'] !== 1): ?>
                <form method="post" action="<?= Str::h($base) ?>/domains/<?= Str::h((string) $d['id']) ?>/primary" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                  <button class="btn btn-sm" type="submit">设为主域</button>
                </form>
              <?php endif; ?>
              <form method="post" action="<?= Str::h($base) ?>/domains/<?= Str::h((string) $d['id']) ?>/verify" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm" type="submit">检测</button>
              </form>
              <form method="post" action="<?= Str::h($base) ?>/domains/<?= Str::h((string) $d['id']) ?>/delete" style="margin:0"
                    onsubmit="return confirm('解绑这个域名？')">
                <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                <button class="btn btn-sm btn-danger" type="submit">解绑</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php if (!empty($probe)): ?>
  <div class="alert alert-warn">
    <div>
      <strong><?= Str::h((string) $probe['hostname']) ?></strong> 检测结果：
      <?= Str::h((string) $probe['message']) ?>
      <?php if (!empty($probe['records'])): ?>
        <div class="mono" style="margin-top:6px;font-size:12px"><?= Str::h(implode(' · ', $probe['records'])) ?></div>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<div class="card">
  <div class="card-head"><h2>接入新域名</h2></div>
  <form method="post" action="<?= Str::h($base) ?>/domains" class="card-pad">
    <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
    <div class="grid-2">
      <div class="field">
        <label for="d-host">域名</label>
        <input type="text" id="d-host" name="hostname" placeholder="shop.example.com" required>
        <div class="hint">不带协议头；支持 punycode 国际化域名。</div>
      </div>
      <div class="field">
        <label for="d-role">角色</label>
        <select id="d-role" name="role">
          <option value="primary">主域（对外主地址）</option>
          <option value="alias">别名域（301 到主域）</option>
        </select>
      </div>
    </div>
    <button class="btn btn-primary" type="submit">绑定</button>
  </form>
</div>

<div class="card" style="margin-top:var(--s4)">
  <div class="card-head"><h2>DNS 怎么配</h2></div>
  <div class="card-pad muted" style="font-size:13px;line-height:1.9">
    子域：加一条 <span class="mono">CNAME</span> 指向平台接入地址，然后点「检测」等解析生效。<br>
    根域：不支持 CNAME 的域名服务商请改用 A 记录或把 NS 交给 Cloudflare。<br>
    证书与接入状态以「证书/接入」列为准，生效后前台即可访问。
  </div>
</div>
