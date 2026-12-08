<?php
/** @var array $site */ /** @var array $summary */ /** @var array $daily */
/** @var array $topPaths */ /** @var array $refs */ /** @var array $devices */ /** @var array $crawler */ /** @var int $days */
$maxPv = 1;
foreach ($daily as $d) {
    $maxPv = max($maxPv, (int) $d['pv']);
}
?>
<div class="page-head">
  <div>
    <h1>访问统计</h1>
    <div class="sub">服务端采集 + 前端 beacon 补点；IP 只保存哈希，明细保留 30 天，汇总保留 400 天。</div>
  </div>
  <form method="get" action="/admin/s/<?= Str::h($site['slug']) ?>/analytics" class="row" style="gap:var(--s2)">
    <select name="days" onchange="this.form.submit()" style="width:auto">
      <?php foreach ([7, 30, 90] as $d): ?>
        <option value="<?= $d ?>" <?= (int) $days === $d ? 'selected' : '' ?>>近 <?= $d ?> 天</option>
      <?php endforeach; ?>
    </select>
  </form>
</div>

<div class="stat-grid" style="margin-bottom:var(--s5)">
  <div class="stat"><div class="k">浏览量 PV</div><div class="v"><?= (int) $summary['pv'] ?></div><div class="d">近 <?= (int) $days ?> 天</div></div>
  <div class="stat"><div class="k">访客 UV</div><div class="v"><?= (int) $summary['uv'] ?></div><div class="d">按日去重近似值</div></div>
  <div class="stat"><div class="k">人均浏览</div><div class="v"><?= $summary['uv'] > 0 ? round($summary['pv'] / $summary['uv'], 1) : '0' ?></div><div class="d">PV / UV</div></div>
  <div class="stat"><div class="k">独立来源</div><div class="v"><?= count($refs) ?></div><div class="d">含直接访问</div></div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head">
    <h2>平台抓取观察（近 <?= (int) ($crawler['days'] ?? $days) ?> 天）</h2>
    <span class="muted" style="font-size:12.5px">只统计谁来过，不参与内容分流</span>
  </div>
  <div class="card-pad">
    <?php if (empty($crawler['machine'])): ?>
      <div class="muted" style="font-size:12.5px">这段时间没有抓取记录。跑起量后，Google / Meta 等平台的抓取会在这里出数（数据来自访问事件流水）。</div>
    <?php else: ?>
      <div style="display:flex;gap:var(--s5);flex-wrap:wrap;margin-bottom:var(--s3)">
        <div><div class="muted" style="font-size:12px">机器访问</div><div style="font-size:20px;font-weight:600"><?= (int) ($crawler['machine'] ?? 0) ?></div></div>
        <div><div class="muted" style="font-size:12px">真人访问</div><div style="font-size:20px;font-weight:600"><?= (int) ($crawler['human'] ?? 0) ?></div></div>
        <div><div class="muted" style="font-size:12px">真人占比</div><div style="font-size:20px;font-weight:600"><?= round(((float) ($crawler['human_ratio'] ?? 0)) * 100, 1) ?>%</div></div>
      </div>
      <?php if (!empty($crawler['review_relevant'])): ?>
        <div class="muted" style="font-size:12px;margin-bottom:6px">与广告审核最相关（可能包含平台审核抓取）</div>
        <table style="margin-bottom:var(--s3)">
          <thead><tr><th>平台</th><th style="width:90px">次数</th><th style="width:170px">最近一次</th></tr></thead>
          <tbody>
          <?php foreach ($crawler['review_relevant'] as $pf => $info): ?>
            <tr>
              <td><?= Str::h((string) ($info['label'] ?? $pf)) ?></td>
              <td><?= (int) ($info['count'] ?? 0) ?></td>
              <td class="muted"><?= Str::h((string) (($info['last'] ?? '') !== '' ? Views::time((string) $info['last']) : '-')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
      <?php if (!empty($crawler['official'])): ?>
        <div class="muted" style="font-size:12px;margin-bottom:6px">全部平台抓取</div>
        <table>
          <thead><tr><th>平台</th><th style="width:90px">次数</th><th style="width:170px">最近一次</th></tr></thead>
          <tbody>
          <?php foreach ($crawler['official'] as $pf => $info): ?>
            <tr>
              <td><?= Str::h((string) ($info['label'] ?? $pf)) ?></td>
              <td><?= (int) ($info['count'] ?? 0) ?></td>
              <td class="muted"><?= Str::h((string) (($info['last'] ?? '') !== '' ? Views::time((string) $info['last']) : '-')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    <?php endif; ?>
    <div class="muted" style="font-size:12px;margin-top:var(--s3)"><?= Str::h((string) ($crawler['note'] ?? '')) ?></div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-head"><h2>每日趋势</h2><span class="muted" style="font-size:12.5px">柱高为 PV，数字为 UV</span></div>
  <div class="card-pad">
    <?php if (!$daily): ?>
      <div class="empty"><p>这段时间还没有访问数据。</p></div>
    <?php else: ?>
      <div style="display:flex;align-items:flex-end;gap:6px;height:180px;padding-top:16px">
        <?php foreach ($daily as $d): ?>
          <?php $h = max(2, (int) round((int) $d['pv'] / $maxPv * 140)); ?>
          <div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:4px" title="<?= Str::h((string) $d['day']) ?> PV <?= (int) $d['pv'] ?> / UV <?= (int) $d['uv'] ?>">
            <span style="font-size:10px;color:var(--c-muted)"><?= (int) $d['uv'] ?></span>
            <div style="width:100%;max-width:34px;height:<?= $h ?>px;background:var(--c-primary);border-radius:4px 4px 0 0;opacity:.85"></div>
            <span style="font-size:10px;color:var(--c-muted);white-space:nowrap"><?= Str::h(substr((string) $d['day'], 5)) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="grid-2">
  <div class="card">
    <div class="card-head"><h2>热门页面</h2></div>
    <?php if (!$topPaths): ?>
      <div class="empty"><p>暂无数据</p></div>
    <?php else: ?>
      <table>
        <thead><tr><th>路径</th><th style="width:90px">PV</th><th style="width:90px">UV</th></tr></thead>
        <tbody>
        <?php foreach ($topPaths as $p): ?>
          <tr><td class="mono" style="font-size:12.5px"><?= Str::h((string) $p['path']) ?></td><td><?= (int) $p['pv'] ?></td><td><?= (int) $p['uv'] ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head"><h2>来源与设备</h2></div>
    <?php if (!$refs && !$devices): ?>
      <div class="empty"><p>暂无数据</p></div>
    <?php else: ?>
      <table>
        <thead><tr><th>来源</th><th style="width:80px">PV</th></tr></thead>
        <tbody>
        <?php foreach ($refs as $r): ?>
          <tr><td class="mono" style="font-size:12.5px"><?= Str::h((string) ($r['referrer_host'] ?: '直接访问')) ?></td><td><?= (int) $r['pv'] ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php if ($devices): ?>
        <div style="padding:var(--s3) var(--s4);border-top:1px solid var(--c-border)" class="row" >
          <?php foreach ($devices as $dv): ?>
            <span class="badge badge-muted"><?= Str::h((string) $dv['device']) ?> · <?= (int) $dv['pv'] ?></span>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
