<?php
/** @var array $site */ /** @var array $slots */ /** @var ?array $current */
/** @var array $list */ /** @var array $groups */ /** @var ?array $audit */ /** @var array $events */ /** @var array $bot */
$base = '/admin/s/' . $site['slug'];
$types = ['download' => '下载', 'html' => 'HTML', 'image' => '图片', 'video' => '视频', 'redirect' => '跳转'];
$assets = $assets ?? [];

/** 条件存的是 DSL，列表里翻成一句人话 */
$condText = static function ($raw): string {
    $conds = is_array($raw) ? $raw : json_decode((string) $raw, true);
    if (!is_array($conds) || empty($conds['all'])) {
        return '所有访客都命中';
    }
    try {
        return \App\Conditions::toText($conds);
    } catch (\Throwable $e) {
        return '已有 ' . count((array) $conds['all']) . ' 条条件';
    }
};

/** 内容存的是 JSON，列表里只说“给的是什么” */
$payloadText = static function ($raw): string {
    $p = is_array($raw) ? $raw : json_decode((string) $raw, true);
    if (!is_array($p) || $p === []) {
        return '未填内容';
    }
    if (isset($p['html'])) {
        return '自定义 HTML（' . mb_strlen((string) $p['html']) . ' 字）';
    }
    if (isset($p['url'])) {
        return '跳转到 ' . mb_substr((string) $p['url'], 0, 48);
    }
    if (isset($p['asset'])) {
        return '资源 ' . mb_substr((string) $p['asset'], 0, 48);
    }
    return '已配置 ' . count($p) . ' 个字段';
};
?>
<div class="page-head">
  <div>
    <h1>动态响应</h1>
    <div class="sub">
      一个投放位 = 一个入口地址 <span class="mono">/r/{slot}</span>。命中顺序：响应组条件 → 组内权重轮换 → 兜底。
      所有输出都先过合规门禁。
    </div>
  </div>
  <div class="row">
    <a class="btn" href="<?= Str::h($base) ?>/responses/docs">字段说明</a>
  </div>
</div>

      <div class="card" style="margin-bottom:var(--s4)">
        <div style="padding:var(--s3) var(--s4);border-bottom:1px solid var(--c-border);display:flex;justify-content:space-between;align-items:center;gap:var(--s3)">
          <b>流量构成（近 <?= (int) ($bot['days'] ?? 7) ?> 天）</b>
          <span class="muted" style="font-size:12px">只做统计剔除，不参与内容分发</span>
        </div>
        <div class="card-pad">
          <div style="display:flex;gap:var(--s5);flex-wrap:wrap;margin-bottom:var(--s3)">
            <div><div class="muted" style="font-size:12px">总访问</div><div style="font-size:20px;font-weight:600"><?= (int) ($bot['total'] ?? 0) ?></div></div>
            <div><div class="muted" style="font-size:12px">真人</div><div style="font-size:20px;font-weight:600"><?= (int) ($bot['human'] ?? 0) ?></div></div>
            <div><div class="muted" style="font-size:12px">机器</div><div style="font-size:20px;font-weight:600"><?= (int) ($bot['machine'] ?? 0) ?></div></div>
            <div><div class="muted" style="font-size:12px">真人占比</div><div style="font-size:20px;font-weight:600"><?= round(((float) ($bot['human_ratio'] ?? 0)) * 100, 1) ?>%</div></div>
          </div>

          <?php if (empty($bot['total'])): ?>
            <div class="muted" style="font-size:12.5px">这段时间还没有响应流水，跑起量之后这里会自动出数。</div>
          <?php else: ?>
            <table style="margin-bottom:var(--s3)">
              <thead><tr><th>档位</th><th style="width:90px">次数</th><th style="width:110px">占比</th></tr></thead>
              <tbody>
              <?php foreach (($bot['kinds'] ?? []) as $kind => $n): ?>
                <?php $pct = (int) ($bot['total'] ?? 0) > 0 ? round((int) $n / (int) $bot['total'] * 100, 1) : 0; ?>
                <tr>
                  <td><?= Str::h(Bot::label((string) $kind)) ?></td>
                  <td><?= (int) $n ?></td>
                  <td class="muted"><?= $pct ?>%</td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>

            <?php if (!empty($bot['platforms'])): ?>
              <div class="muted" style="font-size:12px;margin-bottom:6px">按抓取方（谁在抓，最后一次来的时间）</div>
              <table>
                <thead><tr><th>平台</th><th style="width:90px">次数</th><th style="width:170px">最近一次</th></tr></thead>
                <tbody>
                <?php foreach ($bot['platforms'] as $pf => $info): ?>
                  <tr>
                    <td class="mono" style="font-size:12.5px"><?= Str::h((string) $pf) ?></td>
                    <td><?= (int) ($info['count'] ?? 0) ?></td>
                    <td class="muted"><?= Str::h((string) (($info['last'] ?? '') !== '' ? Views::time((string) $info['last']) : '-')) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>


<div class="grid-2" style="display:grid;grid-template-columns:300px 1fr;gap:var(--s4);align-items:start">
  <div class="card" style="padding:var(--s4)">
    <div class="side-title" style="padding:0 0 var(--s2)">响应槽（<?= count($slots) ?>）</div>
    <?php if (!$slots): ?>
      <p class="muted" style="font-size:13px">还没有槽。先建一个，比如 <span class="mono">main</span>。</p>
    <?php else: ?>
      <?php foreach ($slots as $s): ?>
        <a class="nav-item <?= $current && $current['id'] === $s['id'] ? 'active' : '' ?>"
           href="<?= Str::h($base) ?>/responses?slot=<?= Str::h(rawurlencode((string) $s['ref'])) ?>">
          <span class="mono"><?= Str::h((string) $s['ref']) ?></span>
          <span class="muted" style="font-size:11.5px"> · <?= Str::h((string) $s['name']) ?></span>
          <?php if ((string) $s['status'] !== 'active'): ?>
            <span class="badge badge-muted"><?= Str::h((string) $s['status']) ?></span>
          <?php endif; ?>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>

    <div class="divider"></div>
    <form method="post" action="<?= Str::h($base) ?>/responses/slots" style="display:grid;gap:var(--s2)">
      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
      <input class="input mono" name="ref" placeholder="槽标识，如 main" required maxlength="32">
      <input class="input" name="name" placeholder="显示名，如 主入口">
      <button class="btn btn-primary btn-sm" type="submit">新建槽</button>
    </form>
  </div>

  <div>
    <?php if (!$current): ?>
      <div class="card empty">
        <h3>选一个槽</h3>
        <p>左边点一个槽，就能看到它里面的所有响应、分组和一致性检查结果。</p>
      </div>
    <?php else: ?>
      <div class="card" style="padding:var(--s4);margin-bottom:var(--s4)">
        <div class="row" style="justify-content:space-between;align-items:flex-start;gap:var(--s3)">
          <div>
            <h2 style="margin:0"><span class="mono"><?= Str::h((string) $current['ref']) ?></span> · <?= Str::h((string) $current['name']) ?></h2>
            <div class="muted" style="font-size:12.5px;margin-top:4px">
              入口 <span class="mono">/r/<?= Str::h((string) $current['ref']) ?></span> ·
              状态 <span class="badge badge-muted"><?= Str::h((string) $current['status']) ?></span> ·
              条目 <?= count($list) ?>
            </div>
          </div>
          <div class="row" style="gap:var(--s2)">
            <a class="btn btn-sm" target="_blank" rel="noopener"
               href="<?= Str::h(ResponsePool::previewUrl($current)) ?>">预览当前解析结果</a>
            <form method="post" action="<?= Str::h($base) ?>/responses/slots/<?= Str::h((string) $current['ref']) ?>/toggle" style="margin:0">
              <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
              <button class="btn btn-sm" type="submit"><?= (string) $current['status'] === 'active' ? '暂停此槽' : '启用此槽' ?></button>
            </form>
          </div>
        </div>
      </div>

      <div class="card" style="margin-bottom:var(--s4)">
        <div style="padding:var(--s3) var(--s4);border-bottom:1px solid var(--c-border)">
          <b>响应条目</b>
          <div class="muted" style="font-size:12px;margin-top:4px">血缘：<span class="badge badge-success">本体</span> = 原始响应；<span class="badge badge-warn">分身</span> = 分身，沿用本体载荷、只覆盖差异字段；编辑分身只改它自己，不动本体。</div>
        </div>
        <?php if (!$list): ?>
          <div class="empty"><p>这个槽还是空的。下面加第一条。</p></div>
        <?php else: ?>
          <?php
          $idSet = [];
          foreach ($list as $r) { $idSet[(string) $r['id']] = true; }
          $origins = [];
          $byParent = [];
          $orphans = [];
          foreach ($list as $r) {
              $pid = (string) ($r['parent_id'] ?? '');
              if ($pid === '') { $origins[] = $r; continue; }
              if (isset($idSet[$pid])) { $byParent[$pid][] = $r; } else { $orphans[] = $r; }
          }
          $originCount = count($origins) + count($orphans);
          $dvCount = count($list) - $originCount;
          $groupTitle = static function (string $key) use ($groups): string {
              if ($key === '') { return '未分组'; }
              $g = $groups[$key] ?? null;
              $name = $g !== null ? trim((string) ($g['name'] ?? '')) : '';
              return $name === '' ? $key : $key . ' · ' . $name;
          };
          $groupOrder = static function (array $rows) use ($groups): array {
              $buckets = [];
              foreach ($rows as $r) { $buckets[(string) ($r['group_key'] ?? '')][] = $r; }
              $ordered = [];
              foreach ($groups as $k => $g) {
                  $k = (string) $k;
                  if (isset($buckets[$k])) { $ordered[$k] = $buckets[$k]; unset($buckets[$k]); }
              }
              foreach ($buckets as $k => $v) { $ordered[(string) $k] = $v; }
              return $ordered;
          };
          $dvActions = static function (array $r) use ($base, $current): string {
              $id = Str::h((string) $r['id']);
              $active = (string) $r['status'] === 'active';
              return '<div class="row" style="gap:var(--s2)">'
                  . '<a class="btn btn-sm" target="_blank" rel="noopener" href="' . Str::h(ResponsePool::previewUrl($current, (string) $r['id'])) . '">预览</a>'
                  . '<a class="btn btn-sm" href="' . Str::h($base) . '/responses/' . $id . '/edit">编辑</a>'
                  . '<form method="post" action="' . Str::h($base) . '/responses/' . $id . '/toggle" style="margin:0">'
                  . '<input type="hidden" name="_csrf" value="' . Str::h(Auth::csrf()) . '">'
                  . '<button class="btn btn-sm" type="submit">' . ($active ? '停用' : '启用') . '</button></form>'
                  . '<form method="post" action="' . Str::h($base) . '/responses/' . $id . '/delete" style="margin:0" onsubmit="return confirm(\'删除这个分身？\')">'
                  . '<input type="hidden" name="_csrf" value="' . Str::h(Auth::csrf()) . '">'
                  . '<button class="btn btn-sm" type="submit">删除</button></form>'
                  . '</div>';
          };
          ?>
          <div class="muted" style="padding:var(--s2) var(--s4);font-size:12px">
            本体 <?= $originCount ?> 条 · 分身 <?= $dvCount ?> 条。默认只列本体，点「分身 N」按响应组展开查看与编辑。
          </div>
          <table>
            <thead>
            <tr>
              <th>名称</th><th style="width:80px">类型</th><th style="width:80px">响应组</th><th style="width:60px">血缘</th>
              <th style="width:70px">优先级</th><th style="width:70px">权重</th>
              <th style="width:90px">状态</th><th style="width:70px">命中</th><th style="width:290px">操作</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($origins as $r): $rid = (string) $r['id']; $kids = $byParent[$rid] ?? []; ?>
              <tr>
                <td>
                  <div><?= Str::h((string) $r['name']) ?></div>
                  <div class="muted mono" style="font-size:11px"><?= Str::h($payloadText($r['payload_json'] ?? '')) ?></div>
                </td>
                <td><?= Str::h($types[(string) $r['type']] ?? (string) $r['type']) ?></td>
                <td class="mono"><?= Str::h((string) ($r['group_key'] ?: '-')) ?></td>
                <td><span class="badge badge-success">本体</span></td>
                <td><?= (int) $r['priority'] ?></td>
                <td><?= (int) $r['weight'] ?><?= (int) $r['is_fallback'] === 1 ? ' <span class="badge badge-muted">兜底</span>' : '' ?></td>
                <td><span class="badge badge-muted"><?= Str::h((string) $r['status']) ?></span></td>
                <td><?= (int) $r['hit_count'] ?></td>
                <td>
                  <div class="row" style="gap:var(--s2)">
                    <a class="btn btn-sm" target="_blank" rel="noopener"
                       href="<?= Str::h(ResponsePool::previewUrl($current, $rid)) ?>">预览</a>
                    <a class="btn btn-sm" href="<?= Str::h($base) ?>/responses/<?= Str::h($rid) ?>/edit">编辑</a>
                    <form method="post" action="<?= Str::h($base) ?>/responses/<?= Str::h($rid) ?>/toggle" style="margin:0">
                      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                      <button class="btn btn-sm" type="submit"><?= (string) $r['status'] === 'active' ? '停用' : '启用' ?></button>
                    </form>
                    <form method="post" action="<?= Str::h($base) ?>/responses/<?= Str::h($rid) ?>/delete" style="margin:0"
                          onsubmit="return confirm('删除这条响应？')">
                      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                      <button class="btn btn-sm" type="submit">删除</button>
                    </form>
                    <?php if ($kids): ?>
                      <button class="btn btn-sm" type="button" data-dv-toggle="dv-<?= Str::h($rid) ?>"
                              data-count="<?= count($kids) ?>" aria-expanded="false"
                              aria-controls="dv-<?= Str::h($rid) ?>">分身 <?= count($kids) ?> ▾</button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php if ($kids): ?>
                <tr id="dv-<?= Str::h($rid) ?>" hidden>
                  <td colspan="9" style="padding:0 var(--s4) var(--s3);background:var(--c-bg-subtle,transparent)">
                    <?php foreach ($groupOrder($kids) as $gk => $grows): ?>
                      <details class="dv-group" open style="margin-top:var(--s2)">
                        <summary class="muted" style="cursor:pointer;font-size:12px">
                          响应组 <span class="mono"><?= Str::h($groupTitle($gk)) ?></span> · <?= count($grows) ?> 个分身
                        </summary>
                        <table style="margin-top:var(--s2)">
                          <thead>
                          <tr>
                            <th>分身名称</th><th style="width:80px">类型</th><th style="width:70px">优先级</th>
                            <th style="width:70px">权重</th><th style="width:90px">状态</th><th style="width:70px">命中</th>
                            <th style="width:230px">操作</th>
                          </tr>
                          </thead>
                          <tbody>
                          <?php foreach ($grows as $d): ?>
                            <tr>
                              <td>
                                <div><?= Str::h((string) $d['name']) ?></div>
                                <div class="muted mono" style="font-size:11px"><?= Str::h($payloadText($d['payload_json'] ?? '')) ?></div>
                              </td>
                              <td><?= Str::h($types[(string) $d['type']] ?? (string) $d['type']) ?></td>
                              <td><?= (int) $d['priority'] ?></td>
                              <td><?= (int) $d['weight'] ?><?= (int) $d['is_fallback'] === 1 ? ' <span class="badge badge-muted">兜底</span>' : '' ?></td>
                              <td><span class="badge badge-warn">分身</span> <span class="badge badge-muted"><?= Str::h((string) $d['status']) ?></span></td>
                              <td><?= (int) $d['hit_count'] ?></td>
                              <td><?= $dvActions($d) ?></td>
                            </tr>
                          <?php endforeach; ?>
                          </tbody>
                        </table>
                      </details>
                    <?php endforeach; ?>
                  </td>
                </tr>
              <?php endif; ?>
            <?php endforeach; ?>
            <?php foreach ($orphans as $r): ?>
              <tr>
                <td>
                  <div><?= Str::h((string) $r['name']) ?></div>
                  <div class="muted mono" style="font-size:11px"><?= Str::h($payloadText($r['payload_json'] ?? '')) ?></div>
                </td>
                <td><?= Str::h($types[(string) $r['type']] ?? (string) $r['type']) ?></td>
                <td class="mono"><?= Str::h((string) ($r['group_key'] ?: '-')) ?></td>
                <td><span class="badge badge-warn">分身</span><div class="muted" style="font-size:11px">所属本体已删除</div></td>
                <td><?= (int) $r['priority'] ?></td>
                <td><?= (int) $r['weight'] ?></td>
                <td><span class="badge badge-muted"><?= Str::h((string) $r['status']) ?></span></td>
                <td><?= (int) $r['hit_count'] ?></td>
                <td><?= $dvActions($r) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          <script>
          (function () {
            var btns = document.querySelectorAll('[data-dv-toggle]');
            for (var i = 0; i < btns.length; i++) {
              btns[i].addEventListener('click', function () {
                var box = document.getElementById(this.getAttribute('data-dv-toggle'));
                if (!box) { return; }
                var open = box.hasAttribute('hidden');
                if (open) { box.removeAttribute('hidden'); } else { box.setAttribute('hidden', ''); }
                this.setAttribute('aria-expanded', open ? 'true' : 'false');
                this.textContent = (open ? '收起分身 ' : '分身 ') + this.getAttribute('data-count') + (open ? ' ▴' : ' ▾');
              });
            }
          })();
          </script>
        <?php endif; ?>
      </div>

      <div class="card" style="padding:var(--s4);margin-bottom:var(--s4)">
        <b>新增响应</b>
        <form method="post" action="<?= Str::h($base) ?>/responses" style="display:grid;gap:var(--s2);margin-top:var(--s3)">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <input type="hidden" name="slot" value="<?= Str::h((string) $current['ref']) ?>">
          <div class="row" style="gap:var(--s2)">
            <input class="input" name="name" placeholder="名称，如 安卓下载包" required style="flex:1">
            <select class="input" name="type" style="width:110px">
              <?php foreach ($types as $k => $v): ?><option value="<?= Str::h($k) ?>"><?= Str::h($v) ?></option><?php endforeach; ?>
            </select>
            <input class="input mono" name="group_key" placeholder="响应组 key(可空)" style="width:120px" maxlength="32">
            <select class="input mono" name="parent_id" style="width:180px" title="作为分身时选择本体；选「无」即本体">
              <option value="">无（作为本体）</option>
              <?php foreach ($list as $r0): if (!empty($r0['parent_id'])) { continue; } ?>
                <option value="<?= Str::h((string) $r0['id']) ?>">分身于：<?= Str::h((string) $r0['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <input class="input" name="priority" type="number" value="100" style="width:90px" title="优先级">
            <input class="input" name="weight" type="number" value="100" style="width:90px" title="权重">
            <select class="input" name="status" style="width:100px">
              <option value="active">立即启用</option>
              <option value="draft">存为草稿</option>
            </select>
          </div>
          <label class="row" style="gap:6px;font-size:13px">
            <input type="checkbox" name="is_fallback" value="1"> 兜底（不满足任何条件时使用）
          </label>
          <div class="muted" style="font-size:12px">访客拿到什么</div>
          <input class="input" name="payload_html" data-type="html" placeholder="HTML 内容，如 <p>欢迎</p>">
          <input class="input mono" name="payload_asset" data-type="asset" placeholder="资产标识，如 apk-main（媒体库里传过的文件）">
          <input class="input mono" name="payload_url" data-type="url" placeholder="外部地址，https:// 开头">
          <div class="muted" style="font-size:12px">对谁生效（一行一条，留空 = 所有人都拿）</div>
          <textarea class="input mono" name="conditions_text" rows="3"
            placeholder="os = android&#10;country 在 US, CA&#10;utm_source 包含 google&#10;（多行是「同时满足」，一行里多个值用逗号隔开）"></textarea>
          <details style="margin-top:2px">
            <summary class="muted" style="font-size:12px;cursor:pointer">高级：直接写内容 JSON</summary>
            <textarea class="input mono" name="payload" rows="2" placeholder='留空即可。需要压 headers/status 时才写，如 {"asset":"apk-main","status":302}'></textarea>
          </details>
          <div><button class="btn btn-primary btn-sm" type="submit">保存响应</button></div>
        </form>
      </div>

      <div class="card" style="padding:var(--s4);margin-bottom:var(--s4)">
        <b>响应组</b>
        <p class="muted" style="font-size:12.5px;margin:4px 0 var(--s3)">
          一个响应组 = 一道组条件 + 一组响应。组条件不满足整组跳过；满足就在组内按策略挑一个响应，组内全落空才走兜底。
          优先级数字大的组先判。响应组适合放“来源/设备/地区”这类粗筛，组内响应再各自加细条件。
        </p>
        <?php if ($groups): ?>
          <table style="margin-bottom:var(--s3)">
            <thead><tr><th>响应组</th><th>名称</th><th style="width:80px">优先级</th><th style="width:100px">挑法</th><th style="width:90px">状态</th><th>组条件</th><th style="width:170px">操作</th></tr></thead>
            <tbody>
            <?php foreach ($groups as $k => $g): ?>
              <tr>
                <td class="mono"><?= Str::h((string) $k) ?></td>
                <td><?= Str::h((string) $g['name']) ?></td>
                <td><?= (int) $g['priority'] ?></td>
                <td class="mono" style="font-size:11.5px"><?= Str::h(Doppelganger::policyOf($g)) ?></td>
                <td><span class="badge badge-muted"><?= Str::h((string) $g['status']) ?></span></td>
                <td class="mono muted" style="font-size:11px"><?= Str::h($condText($g['conditions_json'] ?? '')) ?></td>
                <td>
                  <div class="row" style="gap:var(--s2)">
                    <form method="post" action="<?= Str::h($base) ?>/responses/slots/<?= Str::h((string) $current['ref']) ?>/groups/<?= Str::h((string) $k) ?>/toggle" style="margin:0">
                      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                      <button class="btn btn-sm" type="submit"><?= (string) $g['status'] === 'active' ? '暂停' : '启用' ?></button>
                    </form>
                    <form method="post" action="<?= Str::h($base) ?>/responses/slots/<?= Str::h((string) $current['ref']) ?>/groups/<?= Str::h((string) $k) ?>/delete" style="margin:0"
                          onsubmit="return confirm('删除这个组配置？组内条目不会被删。')">
                      <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
                      <button class="btn btn-sm" type="submit">删除</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
        <form method="post" action="<?= Str::h($base) ?>/responses/slots/<?= Str::h((string) $current['ref']) ?>/groups" style="display:grid;gap:var(--s2)">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <div class="row" style="gap:var(--s2)">
            <input class="input mono" name="key" placeholder="组标识，如 android" required style="width:150px" maxlength="32">
            <input class="input" name="name" placeholder="名称，如 安卓访客" style="flex:1">
            <input class="input" name="priority" type="number" value="100" style="width:90px">
            <select class="input" name="policy" style="width:150px" title="组内怎么挑响应">
              <option value="weighted">weighted 按权重轮换</option>
              <option value="failover">failover 主备切换</option>
              <option value="least_fail">least_fail 失败少的优先</option>
              <option value="random">random 纯随机（不粘）</option>
            </select>
          </div>
          <div class="muted" style="font-size:12px">这组接什么样的访客（一行一条，留空 = 兜底）</div>
          <textarea class="input mono" name="conditions_text" rows="2" placeholder="os = android&#10;utm_source 包含 google&#10;referrer_host 在 google.com, www.google.com"></textarea>
          <div><button class="btn btn-sm" type="submit">保存响应组</button></div>
        </form>
      </div>

      <div class="card" style="padding:var(--s4);margin-bottom:var(--s4)">
        <b>防飘设置（同一访客不换分身）</b>
        <p class="muted" style="font-size:12.5px;margin:4px 0 var(--s3)">
          首次访问选中的分身会写进签名 cookie <span class="mono">dfid</span>，之后刷新、换网络都还用它。
          cookie 拿不到时才按下面的顺序降级取标识重算——所以“随机”是访客之间随机，不是刷新就变。
        </p>
        <?php
          $seedNow = Doppelganger::seedsOf($current);
          $seedLabels = [
              'cookie' => '粘性 cookie（推荐，唯一主锚点）',
              'ip' => 'IP 段（IPv4 /24、IPv6 /64）',
              'ua' => 'UA + 语言 + 时区',
              'lang' => '语言',
              'session' => '会话级（最不稳定）',
          ];
        ?>
        <form method="post" action="<?= Str::h($base) ?>/responses/slots/<?= Str::h((string) $current['ref']) ?>/seed" style="display:grid;gap:var(--s2)">
          <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
          <div class="row" style="gap:var(--s3);flex-wrap:wrap">
            <?php foreach ($seedLabels as $k => $label): ?>
              <label class="row" style="gap:6px;font-size:13px">
                <input type="checkbox" name="seeds[]" value="<?= Str::h($k) ?>" <?= in_array($k, $seedNow, true) ? 'checked' : '' ?>>
                <?= Str::h($label) ?>
              </label>
            <?php endforeach; ?>
          </div>
          <div class="muted mono" style="font-size:11.5px">当前生效：<?= Str::h(implode(' → ', $seedNow)) ?></div>
          <div><button class="btn btn-sm" type="submit">保存防飘设置</button></div>
        </form>
      </div>

      <?php if ($audit): ?>
        <div class="card" style="padding:var(--s4);margin-bottom:var(--s4)">
          <div class="row" style="justify-content:space-between;align-items:center;gap:var(--s2)">
            <b>内容一致性自查</b>
            <?php $consistent = (bool) ($audit['consistent'] ?? false); ?>
            <span class="badge <?= $consistent ? 'badge-success' : 'badge-warn' ?>"><?= $consistent ? '一致' : '需核对' ?></span>
          </div>
          <p class="muted" style="font-size:12.5px;margin:4px 0 var(--s3)">
            给每条响应算指纹，和兜底版本比词袋相似度。同一入口在不同条件下文案差太多，广告平台或用户都会觉得前后不一致，建议人工确认。
          </p>
          <?php if (!empty($audit['summary'])): ?>
            <div class="muted" style="font-size:12.5px;margin-bottom:var(--s2)"><?= Str::h((string) $audit['summary']) ?></div>
          <?php endif; ?>
          <table>
            <thead><tr><th>条目</th><th style="width:80px">分组</th><th style="width:120px">指纹</th><th style="width:100px">与兜底相似度</th><th>提示</th></tr></thead>
            <tbody>
            <?php foreach ($audit['items'] as $it): ?>
              <tr>
                <td><?= Str::h((string) $it['name']) ?></td>
                <td class="mono"><?= Str::h((string) ($it['group'] ?: '-')) ?></td>
                <td class="mono muted" style="font-size:11px"><?= Str::h((string) $it['fingerprint']) ?></td>
                <td><?= $it['similarity'] === null ? '<span class="muted">-</span>' : round((float) $it['similarity'], 2) ?></td>
                <td class="muted" style="font-size:12px"><?= Str::h(implode('；', $it['flags'])) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          <?php if ($audit['warnings']): ?>
            <div class="alert alert-warn" style="margin-top:var(--s3)"><?= Str::h(implode('；', $audit['warnings'])) ?></div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="card">
        <div style="padding:var(--s3) var(--s4);border-bottom:1px solid var(--c-border)"><b>最近命中流水</b></div>
        <?php if (!$events): ?>
          <div class="empty"><p>还没有访问记录。</p></div>
        <?php else: ?>
          <table>
            <thead><tr><th style="width:160px">时间</th><th style="width:110px">流量</th><th style="width:80px">槽</th><th style="width:90px">来源</th><th style="width:60px">状态</th><th style="width:90px">设备</th><th>地区</th></tr></thead>
            <tbody>
            <?php foreach ($events as $e): ?>
              <tr>
                <td class="muted"><?= Views::time((string) $e['created_at']) ?></td>
                <td>
                  <?php $bk = (string) ($e['bot_kind'] ?? ''); ?>
                  <?php if ($bk === '' ): ?>
                    <span class="muted">未判定</span>
                  <?php else: ?>
                    <span class="badge badge-muted" title="<?= Str::h((string) ($e['bot_reason'] ?? '')) ?>"><?= Str::h(Bot::label($bk)) ?></span>
                  <?php endif; ?>
                </td>
                <td class="mono"><?= Str::h((string) ($e['slot_ref'] ?? '-')) ?></td>
                <td><span class="badge badge-muted"><?= Str::h((string) $e['source']) ?></span></td>
                <td><?= (int) $e['status'] ?></td>
                <td><?= Str::h((string) ($e['device'] ?? '-')) ?></td>
                <td><?= Str::h((string) ($e['country'] ?? '-')) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<script>
(function () {
  var form = document.querySelector('form[action$="/responses"]');
  if (!form) { return; }
  var sel = form.querySelector('select[name="type"]');
  if (!sel) { return; }
  var html = form.querySelector('[name="payload_html"]');
  var asset = form.querySelector('[name="payload_asset"]');
  var url = form.querySelector('[name="payload_url"]');
  function sync() {
    var t = sel.value;
    if (html) { html.parentNode.hidden = t !== 'html'; html.parentNode.style.display = t === 'html' ? '' : 'none'; }
    var needAsset = (t === 'download' || t === 'image' || t === 'video');
    var needUrl = (t === 'redirect' || t === 'image');
    if (asset) { asset.style.display = needAsset ? '' : 'none'; }
    if (url) { url.style.display = needUrl ? '' : 'none'; }
    if (asset) { asset.placeholder = t === 'download' ? '资产标识，如 apk-main（媒体库里传过的文件）' : (t === 'video' ? '资产标识，如 demo.mp4' : '资产标识，如 cover'); }
    if (url) { url.placeholder = t === 'redirect' ? '跳转地址，https:// 开头' : '或填外部图片地址，https:// 开头'; }
  }
  sel.addEventListener('change', sync);
  sync();
})();
</script>
