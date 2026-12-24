<?php
/** @var array $site */ /** @var array $catalog */
$base = '/admin/s/' . $site['slug'];
?>
<div class="page-head">
  <div>
    <h1>字段说明</h1>
    <div class="sub">搭模板时能用的标签、响应类型要填什么、条件能写哪些字段，都在这一页。</div>
  </div>
  <div><a class="btn" href="<?= Str::h($base) ?>/responses">← 回到动态响应</a></div>
</div>

<div class="card" style="padding:var(--s4);margin-bottom:var(--s4)">
  <b>模板标签</b>
  <p class="muted" style="font-size:12.5px;margin:4px 0 var(--s3)">
    直接写进模板 HTML 或条目正文，渲染时会被替换。参数写 <span class="mono">键="值"</span>，未知标签原样保留。
  </p>
  <table>
    <thead><tr><th style="width:300px">标签</th><th>作用</th></tr></thead>
    <tbody>
    <?php foreach ($catalog as $row): ?>
      <tr><td class="mono"><?= Str::h((string) $row['tag']) ?></td><td class="muted"><?= Str::h((string) $row['desc']) ?></td></tr>
    <?php endforeach; ?>
    <tr><td class="mono">[[slot:main label="免费下载"]]</td><td class="muted">自定义按钮文案</td></tr>
    </tbody>
  </table>
</div>

<div class="card" style="padding:var(--s4);margin-bottom:var(--s4)">
  <b>响应内容怎么写</b>
  <table>
    <thead><tr><th style="width:110px">类型</th><th>载荷 JSON</th><th style="width:260px">行为</th></tr></thead>
    <tbody>
      <tr><td>download</td><td class="mono" style="font-size:12px">{"asset":"apk-main"} 或 {"url":"https://..."}</td><td class="muted">302 到签名下载地址，支持 Range 续传</td></tr>
      <tr><td>html</td><td class="mono" style="font-size:12px">{"html":"&lt;p&gt;内容&lt;/p&gt;"}</td><td class="muted">直接输出该 HTML，自动加 noindex</td></tr>
      <tr><td>image</td><td class="mono" style="font-size:12px">{"asset":"cover"} / {"media_id":"..."} / {"url":"https://..."}</td><td class="muted">302 到图片地址</td></tr>
      <tr><td>video</td><td class="mono" style="font-size:12px">同上</td><td class="muted">302 到视频地址</td></tr>
      <tr><td>redirect</td><td class="mono" style="font-size:12px">{"url":"https://..."}</td><td class="muted">302 跳转，仅允许 http/https</td></tr>
    </tbody>
  </table>
</div>

<div class="card" style="padding:var(--s4)">
  <b>条件能写什么</b>
  <p class="muted" style="font-size:12.5px;margin:4px 0 var(--s3)">
    顶层只认 <span class="mono">all</span>，写成 <span class="mono">{"all":[{"field":"os","op":"eq","value":"android"}]}</span>。
    空条件表示永远命中。合规门禁永远先于条件判定。
  </p>
  <table>
    <thead><tr><th style="width:120px">操作符</th><th>说明</th></tr></thead>
    <tbody>
      <tr><td class="mono">eq / neq</td><td class="muted">相等 / 不等</td></tr>
      <tr><td class="mono">in / not_in</td><td class="muted">值在列表内 / 不在列表内，value 传数组</td></tr>
      <tr><td class="mono">contains / starts_with / ends_with</td><td class="muted">字符串包含、前后缀</td></tr>
      <tr><td class="mono">gt / gte / lt / lte / between</td><td class="muted">数值比较，between 的 value 传 [min,max]</td></tr>
      <tr><td class="mono">exists / is_true / is_false</td><td class="muted">字段是否有值 / 布尔判定</td></tr>
    </tbody>
  </table>
  <p class="muted" style="font-size:12.5px;margin:var(--s3) 0 0">
    字段白名单以站点上下文为准（设备、系统、浏览器、语言、国家/地区、来源参数等）；UA 原文、审核员字段、正则在服务端直接拒收。
  </p>
</div>

<div class="card" style="padding:var(--s4);margin-top:var(--s4)">
  <b>响应组怎么用</b>
  <p class="muted" style="font-size:12.5px;margin:4px 0 var(--s3)">
    一个响应组 = 一道组条件 + 一种挑法 + 一组响应。组条件不管用就整组跳过；管用就在组内挑一个，组内全落空才走兜底。
    组条件粗筛（来源/设备/地区），组内响应再各自加细条件，两层是“并且”的关系。
  </p>
  <table>
    <thead><tr><th style="width:120px">挑法</th><th>行为</th></tr></thead>
    <tbody>
      <tr><td class="mono">weighted</td><td class="muted">按权重稳定轮换，默认</td></tr>
      <tr><td class="mono">failover</td><td class="muted">按优先级取第一台健康的，主备切换用</td></tr>
      <tr><td class="mono">least_fail</td><td class="muted">先比熔断，再比连续失败次数，再比优先级</td></tr>
      <tr><td class="mono">random</td><td class="muted">纯随机，不保证同一访客稳定，只建议压测用</td></tr>
    </tbody>
  </table>
  <p class="muted" style="font-size:12.5px;margin:var(--s3) 0 var(--s2)">
    <b>防飘</b>：首次访问定下的分身会写进签名 cookie <span class="mono">dfid</span>，之后刷新、换网络都还用它；
    只有 cookie 拿不到时才按 <span class="mono">cookie → ip → ua → lang → session</span> 降级取标识重算。
    所以“随机”是访客之间随机，不是刷新就变。可勾选的维度在响应页的「防飘设置」里。
  </p>
  <p class="muted" style="font-size:12.5px;margin:0">
    <b>按来源分流</b>：搜索用 <span class="mono">referrer_host</span>（如 <span class="mono">google.com</span>、<span class="mono">bing.com</span>），
    广告用 <span class="mono">utm_source / utm_medium / utm_campaign</span>。
    来源适合当组条件，不适合当种子——同一人从广告进又从搜索进时，粘性 cookie 必须优先，不能因为来源变了就换分身。
  </p>
</div>
