<?php
/** @var array $site */ /** @var array $summary */ /** @var array $daily */
/** @var array $topPaths */ /** @var array $refs */ /** @var array $devices */ /** @var array $crawler */ /** @var int $days */
/** @var array $events */ /** @var array $breakdown */ /** @var int $limit */
/** @var array $adAttribution */ /** @var array $offsite */ /** @var array $pageHeat */
$adAttribution = $adAttribution ?? ['by_campaign' => [], 'by_platform' => [], 'recent' => []];
$offsite = $offsite ?? ['by_target' => [], 'daily' => [], 'total' => 0];
$pageHeat = $pageHeat ?? ['pages' => []];
$retentionDays = (int) ($retentionDays ?? 0);
$maxPv = 1;
foreach ($daily as $d) {
    $maxPv = max($maxPv, (int) $d['pv']);
}
$countryNames = ['US'=>'美国','GB'=>'英国','CA'=>'加拿大','DE'=>'德国','FR'=>'法国','JP'=>'日本','KR'=>'韩国','CN'=>'中国','IN'=>'印度','BR'=>'巴西','RU'=>'俄罗斯','AU'=>'澳大利亚','NL'=>'荷兰','ES'=>'西班牙','IT'=>'意大利','ID'=>'印尼','PH'=>'菲律宾','MY'=>'马来西亚','TH'=>'泰国','VN'=>'越南','SG'=>'新加坡','AE'=>'阿联酋','SA'=>'沙特','TR'=>'土耳其','PL'=>'波兰','SE'=>'瑞典','NO'=>'挪威','FI'=>'芬兰','DK'=>'丹麦','CH'=>'瑞士','AT'=>'奥地利','BE'=>'比利时','IE'=>'爱尔兰','PT'=>'葡萄牙','IL'=>'以色列','ZA'=>'南非','EG'=>'埃及','NG'=>'尼日利亚'];
$pfLabels = Analytics::platformLabelMap();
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
    <select name="limit" onchange="this.form.submit()" style="width:auto">
      <?php foreach ([20, 50, 100, 200] as $l): ?>
        <option value="<?= $l ?>" <?= (int) $limit === $l ? 'selected' : '' ?>>日志 <?= $l ?> 条</option>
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

<div class="analytics-tabs" role="tablist">
  <button type="button" class="analytics-tab active" data-tab="overview" role="tab">概览</button>
  <button type="button" class="analytics-tab" data-tab="visitor" role="tab">访客特征</button>
  <button type="button" class="analytics-tab" data-tab="ads" role="tab">广告来源</button>
  <button type="button" class="analytics-tab" data-tab="heat" role="tab">热力</button>
  <button type="button" class="analytics-tab" data-tab="log" role="tab">访问日志</button>
</div>

<!-- ==================== 概览 ==================== -->
<section class="analytics-panel" data-panel="overview">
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

  <!-- 站外下载效果 -->
  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <h2>站外下载效果</h2>
      <span class="muted" style="font-size:12.5px">动态响应 /dl 下载与跳转的站外目标 · 近 <?= (int) $days ?> 天 · 共 <?= (int) $offsite['total'] ?> 次</span>
    </div>
    <?php if (empty($offsite['by_target'])): ?>
      <div class="card-pad"><div class="empty"><p>暂无站外目标点击记录。动态响应里的站外下载 / 跳转发生后，这里会按目标地址出数。</p></div></div>
    <?php else: ?>
      <div class="card-pad" style="overflow-x:auto">
        <table style="min-width:760px">
          <thead><tr><th style="min-width:220px">站外目标</th><th style="width:70px">点击</th><th style="width:70px">去重</th><th style="width:70px">真人</th><th style="min-width:140px">设备 / 国家</th><th style="width:130px">最近</th></tr></thead>
          <tbody>
          <?php foreach ($offsite['by_target'] as $t): ?>
            <?php $devs = array_map(static fn(array $d): string => Str::h((string) ($d['device'] ?: '?')) . ' / ' . Str::h((string) (($d['country'] ?: '-')) . ' ×' . (int) $d['n']), array_slice((array) ($t['devices'] ?? []), 0, 3)); ?>
            <tr>
              <td class="mono" style="font-size:12px;word-break:break-all" title="<?= Str::h((string) $t['target_url']) ?>"><?= Str::h((string) $t['target_url']) ?></td>
              <td><?= (int) $t['clicks'] ?></td>
              <td><?= (int) $t['uv'] ?></td>
              <td><?= (int) $t['human'] ?></td>
              <td class="muted" style="font-size:12px;max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= Str::h(implode('、', $devs)) ?>"><?= Str::h(implode('、', $devs)) ?></td>
              <td class="muted" style="font-size:12px"><?= Str::h(Views::time((string) $t['last_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- ==================== 访客特征 ==================== -->
<section class="analytics-panel" data-panel="visitor" hidden>
  <div class="grid-2" style="margin-bottom:var(--s4)">
    <div class="card">
      <div class="card-head"><h2>国家分布</h2><span class="muted" style="font-size:12.5px">真人访问 · 按 <code>cf-ipcountry</code></span></div>
      <?php if (empty($breakdown['countries'])): ?>
        <div class="empty"><p>暂无国家数据（需 Cloudflare 代理或 <code>cf-ipcountry</code> 头）</p></div>
      <?php else: ?>
        <table>
          <thead><tr><th>国家</th><th style="width:70px">次数</th></tr></thead>
          <tbody>
          <?php foreach ($breakdown['countries'] as $c):
            $cc = strtoupper((string) $c['country']); ?>
            <tr><td><?= $countryNames[$cc] ?? $cc ?></td><td><?= (int) $c['n'] ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card-head"><h2>浏览器 / 系统 / 设备</h2><span class="muted" style="font-size:12.5px">真人访问</span></div>
      <?php if (empty($breakdown['browsers'])): ?>
        <div class="empty"><p>暂无数据</p></div>
      <?php else: ?>
        <table>
          <thead><tr><th>浏览器</th><th>系统</th><th>设备</th><th style="width:60px">次数</th></tr></thead>
          <tbody>
          <?php foreach ($breakdown['browsers'] as $b): ?>
            <tr>
              <td><?= Str::h((string) $b['browser']) ?></td>
              <td><?= Str::h((string) $b['os']) ?></td>
              <td><?= Str::h((string) $b['device']) ?></td>
              <td><?= (int) $b['n'] ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>

  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <h2>广告 / 审核 / 投放平台</h2>
      <span class="muted" style="font-size:12.5px">按 <code>bot_platform</code> + <code>crawl_kind</code> 聚合 · 近 <?= (int) $days ?> 天</span>
    </div>
    <?php if (empty($breakdown['ad_platforms'])): ?>
      <div class="card-pad"><div class="empty"><p>暂无广告 / 审核 / 抓取平台访问记录。跑起投放后，Google AdsBot / Meta 审核 / 各社交平台预览抓取会出现在这里。</p></div></div>
    <?php else: ?>
      <table>
        <thead><tr><th>平台</th><th>类型</th><th style="width:60px">次数</th><th style="width:130px">最近</th></tr></thead>
        <tbody>
        <?php foreach ($breakdown['ad_platforms'] as $ap): ?>
          <tr>
            <td><?= Str::h((string) $ap['label']) ?></td>
            <td><span class="badge <?= $ap['crawl_kind'] === 'ad_review' ? 'badge-warn' : 'badge-muted' ?>"><?= Str::h(Analytics::crawlKindLabel((string) $ap['crawl_kind'])) ?></span></td>
            <td><?= (int) $ap['count'] ?></td>
            <td class="muted" style="font-size:12px"><?= Str::h(Views::time((string) $ap['last_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head"><h2>广告相关访问说明</h2></div>
    <div class="card-pad">
      <ul style="font-size:13px;line-height:1.7;padding-left:1.2em;margin:0">
        <li><strong>广告审核（ad_review）</strong>：Google AdsBot / Meta 审核抓取，平台在投放审核时抓取落地页确认内容与声明一致。被标记为 <span class="badge badge-warn">广告审核</span> 的记录即来自这类 UA。</li>
        <li><strong>搜索引擎（search）</strong>：Googlebot / Bingbot / Baiduspider 等常规索引抓取，用于 SEO 收录。</li>
        <li><strong>社交平台（social）</strong>：Meta / Twitter / LinkedIn / Telegram / Discord 等的链接预览抓取（Open Graph 抓取）。</li>
        <li><strong>真人 vs 机器</strong>：PV 口径只剔除「明确的机器」（官方爬虫 / 声明型 / 预览型），疑似伪装仍按人计入。</li>
        <li><strong>IP 摘要</strong>：不存明文 IP，只存 <code>session_hash</code>（SHA256 摘要前 8 位），同一访客 30 天内保持一致。</li>
      </ul>
    </div>
  </div>
</section>

<!-- ==================== 广告来源 ==================== -->
<section class="analytics-panel" data-panel="ads" hidden>
  <div class="grid-2" style="margin-bottom:var(--s4)">
    <div class="card">
      <div class="card-head"><h2>按广告活动（utm_campaign × 平台）</h2><span class="muted" style="font-size:12.5px">近 <?= (int) $days ?> 天 · 真人访问</span></div>
      <?php if (empty($adAttribution['by_campaign'])): ?>
        <div class="empty"><p>暂无广告归因数据。跑起投放并带 UTM / click-id 进来后，这里会出数。</p></div>
      <?php else: ?>
        <table>
          <thead><tr><th>广告活动</th><th>平台</th><th style="width:60px">次数</th><th style="width:60px">付费</th><th style="width:130px">最近</th></tr></thead>
          <tbody>
          <?php foreach ($adAttribution['by_campaign'] as $row): ?>
            <tr>
              <td class="mono" style="font-size:12.5px"><?= Str::h((string) (($row['campaign'] !== null && (string) $row['campaign'] !== '') ? $row['campaign'] : '(未归因)')) ?></td>
              <td><?= Str::h((string) (($row['platform'] !== null && (string) $row['platform'] !== '') ? $row['platform'] : '-')) ?></td>
              <td><?= (int) $row['n'] ?></td>
              <td><?= (int) $row['paid'] ?></td>
              <td class="muted" style="font-size:12px"><?= Str::h(Views::time((string) $row['last_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card-head"><h2>按流源平台 / medium</h2><span class="muted" style="font-size:12.5px">utm_medium 细分</span></div>
      <?php if (empty($adAttribution['by_platform'])): ?>
        <div class="empty"><p>暂无平台归因数据。</p></div>
      <?php else: ?>
        <table>
          <thead><tr><th>平台</th><th>medium</th><th style="width:60px">次数</th><th style="width:130px">最近</th></tr></thead>
          <tbody>
          <?php foreach ($adAttribution['by_platform'] as $row): ?>
            <tr>
              <td><?= Str::h((string) $row['source_platform']) ?></td>
              <td class="muted" style="font-size:12.5px"><?= Str::h((string) (($row['utm_medium'] !== null && (string) $row['utm_medium'] !== '') ? $row['utm_medium'] : '-')) ?></td>
              <td><?= (int) $row['n'] ?></td>
              <td class="muted" style="font-size:12px"><?= Str::h(Views::time((string) $row['last_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><h2>最近归因事件（click_id / 引荐）</h2><span class="muted" style="font-size:12.5px">带 click-id 或 UTM 的访问</span></div>
    <?php if (empty($adAttribution['recent'])): ?>
      <div class="card-pad"><div class="empty"><p>暂无带归因维度的访问事件。</p></div></div>
    <?php else: ?>
      <div class="card-pad" style="overflow-x:auto">
        <table style="min-width:860px">
          <thead><tr><th style="width:130px">时间</th><th style="min-width:140px">路径</th><th>utm</th><th>平台 / 类型</th><th style="min-width:160px">click_id 值</th><th style="width:70px">设备</th></tr></thead>
          <tbody>
          <?php foreach ($adAttribution['recent'] as $ev): ?>
            <?php $utmParts = array_filter([(string) ($ev['utm_source'] ?? ''), (string) ($ev['utm_medium'] ?? ''), (string) ($ev['utm_campaign'] ?? '')]); ?>
            <tr>
              <td class="muted" style="font-size:12px;white-space:nowrap"><?= Str::h(Views::time((string) $ev['ts'])) ?></td>
              <td class="mono" style="font-size:12px"><?= Str::h((string) $ev['path']) ?></td>
              <td class="mono muted" style="font-size:12px"><?= Str::h(implode(' / ', $utmParts) ?: '-') ?></td>
              <td style="font-size:12px">
                <?= Str::h((string) (($ev['source_platform'] ?? '') !== '' ? $ev['source_platform'] : '-')) ?>
                <?php if (!empty($ev['traffic_type'])): ?><span class="badge badge-muted"><?= Str::h((string) $ev['traffic_type']) ?></span><?php endif; ?>
              </td>
              <td class="mono muted" style="font-size:11px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= Str::h((string) ($ev['click_id'] ?? '')) ?>"><?= Str::h((string) ($ev['click_id'] ?? '-')) ?></td>
              <td class="muted" style="font-size:12px"><?= Str::h((string) ($ev['device'] ?? '')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- ==================== 热力 ==================== -->
<section class="analytics-panel" data-panel="heat" hidden>
  <div class="card" style="margin-bottom:var(--s4)">
    <div class="card-head">
      <h2>页面热点 · 热门元素</h2>
      <span class="muted" style="font-size:12.5px">近 <?= (int) $days ?> 天 · heat_value = 本元素点击 / 该页最高点击（0..1）· click_density = 点击 / 该页 PV</span>
    </div>
    <?php if (empty($pageHeat['pages'])): ?>
      <div class="card-pad"><div class="empty"><p>暂无交互数据。公开页加载的 heat.js 会采集点击 / 滚动 / 停留（无 PII），数据回流后这里出热点。</p></div></div>
    <?php else: ?>
      <?php $pageList = $pageHeat['pages']; krsort($pageList); $shown = 0; ?>
      <?php foreach ($pageList as $p => $pg): ?>
        <?php if ($shown >= 6) { break; } $shown++; ?>
        <div style="padding:var(--s3) 0;border-bottom:1px solid var(--c-border)">
          <div class="row" style="gap:var(--s2);margin-bottom:6px">
            <span class="mono" style="font-size:13px;font-weight:600"><?= Str::h((string) $p) ?></span>
            <span class="muted" style="font-size:12px">PV <?= (int) (($pg['top_path_clicks'] ?? 0) > 0 ? 1 : 1) ?> · 元素 <?= count($pg['elements']) ?></span>
          </div>
          <table>
            <thead><tr><th>元素</th><th>类型</th><th style="width:64px">点击</th><th style="width:64px">滚动</th><th style="width:90px">停留(均值)</th><th style="width:90px">热点值</th></tr></thead>
            <tbody>
            <?php foreach ($pg['elements'] as $el): ?>
              <?php $hv = (float) ($el['heat_value'] ?? 0); $barW = (int) round($hv * 100); ?>
              <tr>
                <td class="mono" style="font-size:12px"><?= Str::h((string) ($el['el_id'] !== '' ? $el['el_id'] : '(页级)')) ?></td>
                <td class="muted" style="font-size:12px"><?= Str::h((string) ($el['el_type'] !== '' ? $el['el_type'] : '-')) ?></td>
                <td><?= (int) $el['clicks'] ?></td>
                <td><?= (int) $el['scrolls'] ?></td>
                <td class="muted" style="font-size:12px"><?= (int) $el['dwell_avg_ms'] > 0 ? round($el['dwell_avg_ms'] / 1000, 1) . 's' : '-' ?></td>
                <td style="min-width:120px">
                  <div style="display:flex;align-items:center;gap:6px">
                    <div style="flex:1;height:8px;background:var(--c-bg-2);border-radius:4px;overflow:hidden">
                      <div style="width:<?= $barW ?>%;height:100%;background:var(--c-primary);opacity:.85"></div>
                    </div>
                    <span style="font-size:11px;color:var(--c-muted)"><?= number_format($hv, 2) ?></span>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</section>

<!-- ==================== 访问日志 ==================== -->
<section class="analytics-panel" data-panel="log" hidden>
  <div class="card">
    <div class="card-head">
      <h2>详细访问日志</h2>
      <span class="muted" style="font-size:12.5px">共 <?= (int) ($logTotal ?? 0) ?> 条 · 近 <?= (int) $days ?> 天 · 明细<?= $retentionDays > 0 ? '保留 ' . $retentionDays . ' 天' : '永久保留' ?> · 按时间倒序 · 机器访问高亮</span>
    </div>
    <div class="card-pad" style="border-bottom:1px solid var(--c-border);display:flex;gap:var(--s3);flex-wrap:wrap;align-items:center">
      <form method="post" action="/admin/s/<?= Str::h($site['slug']) ?>/analytics/retention" class="row" style="gap:var(--s2);align-items:center;margin:0">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <span class="muted" style="font-size:12.5px">日志保留</span>
        <select name="retention_days" style="width:auto">
          <option value="0" <?= $retentionDays === 0 ? 'selected' : '' ?>>永久保留</option>
          <?php foreach ([30, 90, 180, 365, 730] as $rd): ?>
            <option value="<?= $rd ?>" <?= $retentionDays === $rd ? 'selected' : '' ?>>保留 <?= $rd ?> 天</option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-sm" type="submit">保存保留期</button>
      </form>
      <form method="post" action="/admin/s/<?= Str::h($site['slug']) ?>/analytics/prune" class="row" style="gap:var(--s2);align-items:center;margin:0"
            onsubmit="return confirm('清理选定天数前的访问日志明细？不可恢复（聚合数据保留）。')">
        <input type="hidden" name="_csrf" value="<?= Str::h(Auth::csrf()) ?>">
        <select name="days" style="width:auto">
          <?php foreach ([30, 90, 180, 365] as $pd): ?>
            <option value="<?= $pd ?>"><?= $pd ?> 天前</option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-sm" type="submit">立即清理</button>
      </form>
      <span class="muted" style="font-size:11.5px">默认永久保留；设了保留期后每天自动清一次明细，聚合不受影响。</span>
    </div>
    <div class="card-pad" style="border-bottom:1px solid var(--c-border)">
      <form method="get" action="/admin/s/<?= Str::h($site['slug']) ?>/analytics" class="row" style="gap:var(--s2);flex-wrap:wrap;align-items:center">
        <input type="hidden" name="days" value="<?= (int) $days ?>">
        <input type="hidden" name="limit" value="<?= (int) $limit ?>">
        <input type="hidden" name="tab" value="log">
        <select name="log_tag" style="width:auto">
          <option value="">全部标签</option>
          <?php foreach (['default' => '默认', 'paid' => '付费', 'bot' => '机器'] as $tv => $tl): ?>
            <option value="<?= $tv ?>" <?= (string) ($filters['log_tag'] ?? '') === $tv ? 'selected' : '' ?>><?= $tl ?></option>
          <?php endforeach; ?>
        </select>
        <select name="log_variant" style="width:auto">
          <option value="">全部展示</option>
          <?php foreach (['derivative' => '分身', 'variant' => '变体', 'origin' => '本体', 'none' => '未记录'] as $vv => $vl): ?>
            <option value="<?= $vv ?>" <?= (string) ($filters['variant'] ?? '') === $vv ? 'selected' : '' ?>><?= $vl ?></option>
          <?php endforeach; ?>
        </select>
        <select name="country" style="width:auto">
          <option value="">全部国家</option>
          <?php foreach (($countries ?? []) as $cc): $k = strtoupper((string) $cc['country']); ?>
            <option value="<?= Str::h($k) ?>" <?= strtoupper((string) ($filters['country'] ?? '')) === $k ? 'selected' : '' ?>><?= Str::h($countryNames[$k] ?? $k) ?> (<?= (int) $cc['n'] ?>)</option>
          <?php endforeach; ?>
        </select>
        <select name="bot" style="width:auto">
          <option value="">真人+机器</option>
          <option value="0" <?= (string) ($filters['bot'] ?? '') === '0' ? 'selected' : '' ?>>仅真人</option>
          <option value="1" <?= (string) ($filters['bot'] ?? '') === '1' ? 'selected' : '' ?>>仅机器</option>
        </select>
        <select name="log_status" style="width:auto">
          <option value="">全部状态</option>
          <?php foreach ([200, 301, 302, 404, 403, 500] as $sc): ?>
            <option value="<?= $sc ?>" <?= (string) ($filters['status'] ?? '') === (string) $sc ? 'selected' : '' ?>><?= $sc ?></option>
          <?php endforeach; ?>
        </select>
        <input class="input" type="search" name="log_path" value="<?= Str::h((string) ($filters['path'] ?? '')) ?>" placeholder="路径包含…" style="min-width:160px">
        <button class="btn btn-sm btn-primary" type="submit">筛选</button>
        <?php if (array_filter([$filters['country'] ?? '', $filters['status'] ?? '', $filters['bot'] ?? '', $filters['path'] ?? '', $filters['log_tag'] ?? '', $filters['variant'] ?? '']) !== []): ?>
          <a class="btn btn-sm" href="/admin/s/<?= Str::h($site['slug']) ?>/analytics?days=<?= (int) $days ?>&amp;limit=<?= (int) $limit ?>&amp;tab=log">清除筛选</a>
        <?php endif; ?>
      </form>
    </div>
    <div class="card-pad" style="overflow-x:auto">
      <?php if (empty($events)): ?>
        <div class="empty"><p>这段时间还没有访问记录。</p></div>
      <?php else: ?>
        <table style="min-width:960px">
          <thead>
            <tr>
              <th style="width:130px">时间</th>
              <th style="min-width:160px">路径</th>
              <th style="width:45px">状态</th>
              <th style="width:70px">国家</th>
              <th style="min-width:120px">浏览器 / OS</th>
              <th style="width:70px">设备</th>
              <th style="min-width:100px">来源</th>
              <th style="min-width:120px">广告归因</th>
              <th style="width:60px">IP摘要</th>
              <th style="min-width:150px">类型 / 平台</th>
              <th style="min-width:190px">本体 / 分身 · 规则</th>
              <th style="width:64px">标签</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($events as $ev):
            $isBot = (int)($ev['is_bot'] ?? 0) === 1;
            $botKind = (string)($ev['bot_kind'] ?? '');
            $crawlKind = (string)($ev['crawl_kind'] ?? '');
            $pf = (string)($ev['bot_platform'] ?? '');
            // 类型标签：优先 平台+类型，其次 bot_kind
            $typeLabel = '';
            $typeBadge = 'badge-muted';
            if ($pf !== '' && $crawlKind !== 'human') {
              $typeLabel = ($pfLabels[$pf] ?? $pf) . ' · ' . Analytics::crawlKindLabel($crawlKind);
              if ($crawlKind === 'ad_review') { $typeBadge = 'badge-warn'; }
              elseif ($isBot) { $typeBadge = 'badge-danger'; }
            } elseif ($botKind !== '' && $botKind !== 'human') {
              $typeLabel = Analytics::botKindLabel($botKind);
              if ($isBot) { $typeBadge = 'badge-warn'; }
            }
          ?>
          <tr <?= $isBot ? 'class="log-row-bot"' : '' ?>>
            <td class="muted" style="font-size:12px;white-space:nowrap"><?= Str::h(Views::time((string) $ev['ts'])) ?></td>
            <td class="mono" style="font-size:12px"><?= Str::h((string) $ev['path']) ?></td>
            <td>
              <?php $st = (int) $ev['status'];
              if ($st >= 500) { ?><span class="badge badge-danger"><?= $st ?></span><?php }
              elseif ($st >= 400) { ?><span class="badge badge-warn"><?= $st ?></span><?php }
              else { ?><span class="badge badge-success"><?= $st ?></span><?php } ?>
            </td>
            <td>
              <?php $cc = strtoupper((string)($ev['country'] ?? ''));
              if ($cc !== '') { ?><span title="<?= Str::h($cc) ?>"><?= $countryNames[$cc] ?? $cc ?></span><?php }
              else { ?><span class="muted">—</span><?php } ?>
            </td>
            <td class="muted" style="font-size:12px">
              <?= Str::h((string)($ev['browser'] ?? '')) ?><?= !empty($ev['os']) ? ' / ' . Str::h((string) $ev['os']) : '' ?>
            </td>
            <td class="muted" style="font-size:12px"><?= Str::h((string)($ev['device'] ?? '')) ?></td>
            <td class="mono muted" style="font-size:12px;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= Str::h((string)($ev['referrer_host'] ?? '')) ?>">
              <?= Str::h((string)($ev['referrer_host'] ?: '直接访问')) ?>
            </td>
            <td class="mono muted" style="font-size:11px;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= Str::h((string)($ev['click_id'] ?? '')) ?>">
              <?php $attrParts = array_filter([(string)($ev['utm_campaign'] ?? ''), (string)($ev['source_platform'] ?? ''), (string)($ev['utm_medium'] ?? '')]);
              if ($attrParts !== [] || !empty($ev['click_id'])): ?>
                <?= Str::h(implode(' · ', $attrParts)) ?><?= !empty($ev['click_id']) ? ' <span class="badge badge-muted">cid</span>' : '' ?>
              <?php else: ?><span class="muted">—</span><?php endif; ?>
            </td>
            <td class="mono muted" style="font-size:11px;letter-spacing:.5px" title="SHA256 会话摘要前 8 位（不存明文 IP）">
              <?= Str::h(substr((string)($ev['session_hash'] ?? ''), 0, 8)) ?>
            </td>
            <td style="font-size:12px">
              <?php if ($typeLabel !== ''): ?>
                <span class="badge <?= $typeBadge ?>"><?= Str::h($typeLabel) ?></span>
              <?php else: ?>
                <span class="muted">真人</span>
              <?php endif; ?>
            </td>
            <td style="font-size:12px;max-width:230px">
              <?php
                $vr = (string) ($ev['variant_role'] ?? '');
                $vname = (string) ($ev['variant_name'] ?? '');
                $vsrc = (string) ($ev['variant_source'] ?? '');
                $rtext = (string) ($ev['rule_text'] ?? '');
              ?>
              <?php if ($vr !== ''): ?>
                <span class="badge <?= $vr === 'derivative' || $vr === 'variant' ? 'badge-warn' : 'badge-success' ?>">
                  <?= $vr === 'derivative' ? '分身' : ($vr === 'variant' ? '变体' : '本体') ?>
                </span>
                <?php if ($vsrc === 'fallback'): ?><span class="badge badge-muted">兜底</span><?php endif; ?>
                <?php if ($vname !== ''): ?><div style="margin-top:2px"><?= Str::h($vname) ?></div><?php endif; ?>
                <?php if ($rtext !== ''): ?>
                  <div class="muted" style="font-size:11px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= Str::h($rtext) ?>"><?= Str::h($rtext) ?></div>
                <?php endif; ?>
              <?php else: ?>
                <span class="muted">—</span>
              <?php endif; ?>
            </td>
            <td><span class="badge badge-muted"><?= Str::h((string) ($ev['log_tag'] ?? 'default')) ?></span></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?php $pages = max(1, (int) ceil(((int) ($logTotal ?? 0)) / max(1, (int) ($logPer ?? $limit)))); if ($pages > 1): ?>
    <div class="row" style="gap:var(--s2);padding:10px 16px;align-items:center;border-top:1px solid var(--c-border)">
      <span class="muted" style="font-size:12.5px">第 <?= (int) ($logPage ?? 1) ?> / <?= (int) $pages ?> 页 · 共 <?= (int) ($logTotal ?? 0) ?> 条</span>
      <?php
        $mkBase = $_GET;
        $mkPage = static function (int $p) use ($mkBase): string {
            $q = $mkBase;
            $q['page'] = $p;
            $q['tab'] = 'log';
            return '?' . http_build_query($q);
        };
        $curP = (int) ($logPage ?? 1);
      ?>
      <a class="btn btn-sm" href="<?= Str::h($mkPage(max(1, $curP - 1))) ?>" <?= $curP <= 1 ? 'style="pointer-events:none;opacity:.5"' : '' ?>>上一页</a>
      <a class="btn btn-sm" href="<?= Str::h($mkPage(min($pages, $curP + 1))) ?>" <?= $curP >= $pages ? 'style="pointer-events:none;opacity:.5"' : '' ?>>下一页</a>
    </div>
    <?php endif; ?>
    <div class="muted" style="font-size:11px;padding:8px 16px;border-top:1px solid var(--c-border)">
      IP 不存明文，只显示 SHA256 会话摘要前 8 位。国家来自 Cloudflare <code>cf-ipcountry</code> 头（需 Cloudflare 代理；直连或 <code>cf-ipcountry</code> 缺失时显示 —）。
    </div>
  </div>
</section>

<script>
(function () {
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.analytics-tab'));
  var panels = Array.prototype.slice.call(document.querySelectorAll('.analytics-panel'));
  function show(name) {
    tabs.forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-tab') === name); });
    panels.forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== name; });
  }
  tabs.forEach(function (b) {
    b.addEventListener('click', function () {
      show(b.getAttribute('data-tab'));
      if (history.replaceState) { history.replaceState(null, '', '#' + b.getAttribute('data-tab')); }
    });
  });
  var m = (location.search || '').match(/[?&]tab=([a-z]+)/);
  var tab = m ? m[1] : (location.hash || '').replace('#', '');
  if (['overview','visitor','ads','heat','log'].indexOf(tab) !== -1) { show(tab); }
})();
</script>

<style>
.analytics-tabs { display:flex;gap:0;border-bottom:2px solid var(--c-border);margin-bottom:var(--s4) }
.analytics-tab {
  padding:8px 20px;border:none;background:transparent;cursor:pointer;
  font-size:14px;font-weight:500;color:var(--c-muted);
  border-bottom:2px solid transparent;margin-bottom:-2px;transition:all .15s;
}
.analytics-tab:hover { color:var(--c-primary);background:rgba(100,150,255,0.06) }
.analytics-tab.active { color:var(--c-primary);font-weight:600;border-bottom-color:var(--c-primary) }
.log-row-bot { background:rgba(240,200,80,0.06) }
</style>
