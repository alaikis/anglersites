<?php
/** @var array $site */
/** @var array $pageData */
$slug = (string) $site['slug'];
$base = '/admin/s/' . $slug;
$mode = (string) ($mode ?? 'local');
$s3Ready = (bool) ($s3Ready ?? false);
$usage = (array) ($usage ?? ['used' => 0, 'quota' => 0, 'percent' => 0, 'files' => 0]);
$previewUrl = (string) ($previewUrl ?? ('/preview/' . $slug . '/'));
$primaryHost = $primaryHost ?? null;
$usedMb = round(((int) ($usage['used_bytes'] ?? 0)) / 1048576, 2);
$quotaGb = round(((int) ($usage['quota_bytes'] ?? 0)) / 1073741824, 2);
$sections = [
    ['id' => 'quick', 'label' => '1. 快速上手'],
    ['id' => 'model', 'label' => '2. 内容类型与字段'],
    ['id' => 'entries', 'label' => '3. 文章与发布'],
    ['id' => 'media', 'label' => '4. 媒体上传'],
    ['id' => 'storage', 'label' => '5. 对象存储（重点）'],
    ['id' => 'domains', 'label' => '6. 域名绑定'],
    ['id' => 'api', 'label' => '7. 接口与令牌'],
    ['id' => 'stats', 'label' => '8. 统计与审计'],
    ['id' => 'update', 'label' => '9. 版本升级与自动更新'],
    ['id' => 'tags', 'label' => '10. 模板标签'],
    ['id' => 'blocks', 'label' => '11. 页面编辑（块）'],
    ['id' => 'layout', 'label' => '12. 布局画布与全屏'],
    ['id' => 'elementor', 'label' => '13. Elementor 编辑器体系'],
];
?>
<style>
.doc { font-size: 13.5px; line-height: 1.95; color: var(--c-text); }
.doc > section + section { margin-top: var(--s5); }
.doc h2 { font-size: 15px; margin: 0; }
.doc h3 { font-size: 13.5px; margin: var(--s4) 0 var(--s2); color: var(--c-text); }
.doc h3:first-of-type { margin-top: var(--s2); }
.doc p { margin: 0 0 var(--s2); }
.doc ul, .doc ol { margin: 0 0 var(--s2); padding-left: 20px; }
.doc li { margin: 2px 0; }
.doc table { font-size: 12.5px; }
.doc th, .doc td { vertical-align: top; }
.doc th { white-space: nowrap; }
.doc td { line-height: 1.75; }
.doc code { font-size: 12px; background: var(--c-bg); padding: 1px 5px; border-radius: 4px; }
.doc pre { background: var(--c-bg); border: 1px solid var(--c-border); border-radius: 8px; padding: 10px 12px; overflow-x: auto; font-size: 12px; line-height: 1.7; margin: 0 0 var(--s3); }
.doc pre code { background: none; padding: 0; }
.doc-nav { display: flex; flex-wrap: wrap; gap: 6px; }
.doc-nav a { font-size: 12.5px; padding: 5px 10px; border: 1px solid var(--c-border); border-radius: 999px; text-decoration: none; color: var(--c-text); background: var(--c-surface); }
.doc-nav a:hover { border-color: var(--c-primary); color: var(--c-primary); }
.doc-note { border-left: 3px solid var(--c-primary); background: var(--c-bg); padding: 9px 12px; border-radius: 0 6px 6px 0; margin: 0 0 var(--s3); font-size: 12.5px; }
.doc-warn { border-left: 3px solid var(--c-danger); background: var(--c-bg); padding: 9px 12px; border-radius: 0 6px 6px 0; margin: 0 0 var(--s3); font-size: 12.5px; }
.doc-kv { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: var(--s3); }
.doc-kv .k { font-size: 11.5px; color: var(--c-muted); }
.doc-kv .v { font-size: 13px; font-weight: 600; word-break: break-all; }
</style>

<div class="page-head">
  <div>
    <h1>使用文档</h1>
    <div class="sub">渔夫建站 · 租户后台操作手册（内容、媒体、域名、接口、统计与对象存储接入）</div>
  </div>
  <div class="row" style="gap:var(--s2)">
    <span class="badge <?= $mode === 's3' ? ($s3Ready ? 'badge-success' : 'badge-danger') : 'badge-muted' ?>">
      媒体存储：<?= $mode === 's3' ? ($s3Ready ? '对象存储 S3' : '对象存储 S3（配置不完整）') : '本地磁盘' ?>
    </span>
    <a class="btn" href="<?= Str::h($previewUrl) ?>" target="_blank" rel="noopener">前台预览</a>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-pad doc-kv">
    <div>
      <div class="k">站点标识（slug）</div>
      <div class="v mono"><?= Str::h($slug) ?></div>
    </div>
    <div>
      <div class="k">后台地址</div>
      <div class="v mono"><?= Str::h($base) ?></div>
    </div>
    <div>
      <div class="k">对外域名</div>
      <div class="v mono"><?= $primaryHost ? Str::h((string) $primaryHost) : '未绑定（见第 6 节）' ?></div>
    </div>
    <div>
      <div class="k">媒体用量</div>
      <div class="v"><?= $usedMb ?> MB / <?= $quotaGb ?> GB（<?= (int) ($usage['files'] ?? 0) ?> 个文件）</div>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:var(--s4)">
  <div class="card-pad">
    <div class="doc-nav">
      <?php foreach ($sections as $s): ?>
        <a href="#<?= Str::h($s['id']) ?>"><?= Str::h($s['label']) ?></a>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-pad doc">

    <!-- ========== 1 快速上手 ========== -->
    <section id="quick">
      <h2>1. 快速上手</h2>
      <p>本系统是单入口、多租户的建站服务：一个实例承载多个站点，内容和配置存在 SQLite，媒体文件存在本地磁盘或 S3 兼容对象存储。你在后台看到的、能改的，都只属于当前站点。</p>

      <h3>1.1 六步上线</h3>
      <ol>
        <li><strong>建站</strong>：首次登录后按引导填站点名称，系统生成唯一 slug（重名会自动追加 <code>-2</code>、<code>-3</code>）。新站默认媒体配额 5 GB。</li>
        <li><strong>选入口</strong>：后台是 <code><?= Str::h($base) ?></code>；想先看效果用前台预览 <code><?= Str::h($previewUrl) ?></code>（需要登录，只有你自己能看）。</li>
        <li><strong>看内容类型</strong>：新站自带两个内容类型 —— <code>posts</code>（文章，前台路径 <code>/blog/{slug}</code>）和 <code>pages</code>（独立页面，前台路径 <code>/{slug}</code>）。</li>
        <li><strong>传媒体</strong>：媒体库上传图片或 PDF，拿到稳定的 <code>/media/{id}</code> 地址（第 4 节）。</li>
        <li><strong>写第一篇</strong>：文章 → 新建 → 填必填字段 → 先存草稿，确认没问题再发布（第 3 节）。</li>
        <li><strong>对外开放</strong>：绑定域名并做解析检测 → 配 SEO 标题描述 → 给前端/自动化建一个只读令牌（第 6、7 节）。</li>
      </ol>

      <h3>1.2 三条访问路径的区别</h3>
      <table>
        <tr><th>入口</th><th>地址形态</th><th>是否需要登录</th><th>用途</th></tr>
        <tr><td>后台</td><td><code><?= Str::h($base) ?>/…</code></td><td>需要</td><td>日常编辑、上传、配置</td></tr>
        <tr><td>前台预览</td><td><code>/preview/<?= Str::h($slug) ?>/…</code></td><td>需要</td><td>改完马上看渲染结果，不影响线上</td></tr>
        <tr><td>正式域名</td><td><code>https://你的域名/…</code></td><td>不需要</td><td>对外访问；必须先在「域名」里绑定并通过检测</td></tr>
      </table>
      <div class="doc-warn">
        前台按请求的 Host 去匹配已绑定的域名，<strong>未绑定域名时用任何外部域名访问都只会看到占位页</strong>，不存在 <code>{slug}.平台域名</code> 这种自动地址。所以「能预览」不等于「已能对外访问」，正式上线必须完成第 6 节的域名绑定。
      </div>
    </section>

    <!-- ========== 2 内容类型与字段 ========== -->
    <section id="model">
      <h2>2. 内容类型与字段模型</h2>
      <p>内容类型（Collection）就是一类内容的模板，用 slug 在同站点内唯一标识。内容类型定义里最重要的一项是字段列表，它同时决定后台编辑器长什么样、以及接口提交时怎么校验。</p>

      <h3>2.1 字段类型</h3>
      <table>
        <tr><th>类型</th><th>适用</th><th>保存与校验行为</th></tr>
        <tr><td><code>string</code></td><td>标题、摘要、外链</td><td>按字符串保存，超长自行截断控制</td></tr>
        <tr><td><code>text</code></td><td>多行正文、说明</td><td>按字符串保存，保留换行</td></tr>
        <tr><td><code>number</code></td><td>价格、排序值</td><td>必须是可解析的数字，否则报 <code>FIELD_INVALID</code></td></tr>
        <tr><td><code>boolean</code></td><td>开关、置顶</td><td>按布尔值保存，空值不落库</td></tr>
        <tr><td><code>datetime</code></td><td>发布时间、活动时间</td><td>按字符串保存，建议统一 <code>YYYY-MM-DDTHH:MM:SSZ</code></td></tr>
        <tr><td><code>select</code></td><td>分类、状态</td><td>取值必须落在该字段的可选列表里，否则 <code>FIELD_INVALID</code></td></tr>
        <tr><td><code>slug</code></td><td>URL 片段</td><td>写入前自动规范化（小写、去符号、空格转连字符）</td></tr>
        <tr><td><code>reference</code></td><td>指向另一条内容</td><td>保存目标条目的 ID 字符串，系统不做跨集合存在性校验，由你保证</td></tr>
        <tr><td><code>portableText</code></td><td>富文本块</td><td>可传数组则原样保存，否则按字符串保存</td></tr>
        <tr><td><code>json</code></td><td>结构化配置、图集</td><td>同上：数组原样存，字符串按原文存</td></tr>
        <tr><td><code>media</code></td><td>封面图、附件</td><td>保存媒体 ID，渲染时拼成 <code>/media/{id}</code></td></tr>
      </table>

      <h3>2.2 四条必须知道的规则</h3>
      <ul>
        <li><strong>必填是真校验</strong>：字段标记必填后，空值或空字符串都会返回 <code>422 FIELD_REQUIRED</code>，草稿也一样。</li>
        <li><strong>未声明字段会被丢弃</strong>：内容类型里没有的字段，提交上来不会入库。这不是静默容错，而是防止脏数据污染线上版本 —— 加字段请先在「内容类型」里声明。</li>
        <li><strong>slug 重名自动改名</strong>：同一内容类型内 slug 冲突时，系统自动尝试 <code>-2</code>、<code>-3</code>，不会覆盖已有文章。</li>
        <li><strong>内容类型 slug 全局唯一（站内）</strong>：重复创建会返回 <code>409 COLLECTION_EXISTS</code>。</li>
      </ul>
    </section>

    <!-- ========== 3 文章与发布 ========== -->
    <section id="entries">
      <h2>3. 文章编辑与发布</h2>
      <p>文章有两份数据：<strong>草稿</strong>（你正在编辑的内容）和<strong>线上版本</strong>（前台正在展示的内容）。编辑只动草稿，点「发布」才会把草稿整体推成线上版本。</p>

      <h3>3.1 状态机</h3>
      <table>
        <tr><th>状态</th><th>含义</th><th>前台可见</th><th>如何进入</th></tr>
        <tr><td><code>draft</code></td><td>草稿，可以反复改</td><td>否</td><td>新建默认；或从已发布撤回</td></tr>
        <tr><td><code>published</code></td><td>已发布</td><td>是</td><td>点「发布」</td></tr>
        <tr><td><code>trashed</code></td><td>已删除（软删）</td><td>否</td><td>点「删除」</td></tr>
      </table>

      <h3>3.2 编辑流程与注意事项</h3>
      <ol>
        <li>进「文章」→ 选内容类型 → 新建，填完必填项后保存。保存即写入草稿，不改变线上。</li>
        <li>每次保存版本号 <code>rev</code> 加 1，并留一条修订记录，便于追溯改了什么。</li>
        <li>点「发布」：草稿被复制成线上版本，同时写入发布时间（首次发布时固定，之后沿用原值，避免旧文重新上架时时间被刷新）。</li>
        <li>点「撤回」：状态回到 <code>draft</code>，前台立即不可见，但线上那份数据仍保留，改完再发布会覆盖它。</li>
      </ol>
      <div class="doc-note">
        两个人同时改同一条内容时，后提交的一方会收到 <code>409 REV_CONFLICT</code>（提示里带当前 <code>rev</code>）。刷新页面重新编辑即可，不建议强行覆盖，否则会丢掉对方刚写的版本。
      </div>
    </section>

    <!-- ========== 4 媒体上传 ========== -->
    <section id="media">
      <h2>4. 媒体上传</h2>
      <p>媒体是全站复用的：上传一次，拿到 <code>/media/{id}</code> 这个稳定地址，在内容里引用它即可。更换存储后端不会改变对外地址，这是刻意设计。</p>

      <h3>4.1 三条上传通道</h3>
      <table>
        <tr><th>通道</th><th>入口</th><th>单文件大小</th><th>适合</th></tr>
        <tr><td>后台媒体库</td><td>媒体库 → 上传（表单提交，服务端代传）</td><td>≤ 32 MB</td><td>日常图片、PDF</td></tr>
        <tr><td>接口直传</td><td><code>POST /api/v1/media/begin</code> 拿预签名地址 → 直传 → <code>POST /api/v1/media/{id}/complete</code></td><td>受配额限制</td><td>自动化、批量、脚本</td></tr>
        <tr><td>接口分片</td><td><code>POST /api/media/{id}/chunk</code></td><td>每片 8 MB</td><td>直传被网络/CORS 挡住时的兜底</td></tr>
      </table>

      <h3>4.2 允许的格式</h3>
      <p>系统按文件真实内容判定类型，只接受以下 7 种：<code>image/png</code>、<code>image/jpeg</code>、<code>image/webp</code>、<code>image/gif</code>、<code>image/avif</code>、<code>application/pdf</code>、<code>video/mp4</code>。其他类型返回 <code>415 MIME_NOT_ALLOWED</code>（例如 SVG 需要先转成 PNG）。</p>

      <h3>4.3 配额与去重</h3>
      <ul>
        <li>默认配额 5 GB/站点，可在站点设置里调整；用满后上传返回 <code>413 QUOTA_EXCEEDED</code>。</li>
        <li>回收站里的媒体不计入配额，清理后空间才真正释放。</li>
        <li>上传时计算文件校验和，同站内相同内容的文件会被识别复用，不重复占空间。</li>
        <li>对象在存储里的路径按 <code>站点ID/uploads/年/月/媒体ID.扩展名</code> 组织，便于按站点做成本核算与批量迁移。</li>
      </ul>
      <div class="doc-warn">
        <code>/media/{id}</code> 是<strong>公开可读</strong>地址（带一年强缓存与 ETag），任何拿到链接的人都能打开。不要把合同、证件、内部报表之类敏感文件放进媒体库；id 虽然不可枚举猜测，但链接一旦被转发就等于公开。
      </div>
    </section>

    <!-- ========== 5 对象存储（重点） ========== -->
    <section id="storage">
      <h2>5. 对象存储（面向海外站点的接入指南）</h2>
      <p>媒体默认存在服务器本地磁盘。站点面向海外访问时，本地磁盘会拖慢远端首屏，也占满实例空间，这时应该切到 S3 兼容对象存储：内容放在离访客近的区域，服务器只负责签发地址和转发读取。</p>

      <h3>5.1 先建立四个认知</h3>
      <ul>
        <li><strong>这是实例级配置，不是站点级配置。</strong> 存储参数写在服务端 <code>.env</code>，对整个实例的所有站点生效；租户在后台只能看到「当前用哪种存储」，看不到也改不了 Endpoint 和密钥。</li>
        <li><strong>只支持 path-style 寻址。</strong> 对象地址由 <code>{S3_ENDPOINT}/{S3_BUCKET}/{key}</code> 拼成，所以 Endpoint 填到区域根域名，<strong>不要带桶名、不要带路径、不要带结尾斜杠</strong>，也不要写成 <code>https://桶名.xxx.com</code> 这种 virtual-hosted 形式。</li>
        <li><strong>桶必须保持私有。</strong> 本系统全程使用带签名的服务端请求，从不需要公共读权限；给桶开公共读只会扩大暴露面。</li>
        <li><strong>对外地址永远是 <code>/media/{id}</code>。</strong> 访客、内容里的引用、搜索结果里出现的都是这个地址，不含任何存储服务商域名。</li>
      </ul>

      <h3>5.2 .env 配置项</h3>
      <table>
        <tr><th>变量</th><th>必填</th><th>说明</th><th>示例</th></tr>
        <tr><td><code>MEDIA_MODE</code></td><td>是</td><td><code>local</code> 用本地磁盘，<code>s3</code> 用对象存储</td><td><code>s3</code></td></tr>
        <tr><td><code>S3_ENDPOINT</code></td><td>是</td><td>区域根地址，含协议，不含桶名与路径</td><td><code>https://s3.us-east-1.amazonaws.com</code></td></tr>
        <tr><td><code>S3_BUCKET</code></td><td>是</td><td>桶名（区分大小写）</td><td><code>mysite-media</code></td></tr>
        <tr><td><code>S3_REGION</code></td><td>建议</td><td>参与签名计算，必须与服务商要求一致；不填默认 <code>auto</code></td><td><code>us-east-1</code> / <code>auto</code></td></tr>
        <tr><td><code>S3_ACCESS_KEY</code></td><td>是</td><td>访问密钥 ID</td><td><code>AKIA...</code></td></tr>
        <tr><td><code>S3_SECRET_KEY</code></td><td>是</td><td>访问密钥 Secret，只写在这台服务器上</td><td>——</td></tr>
      </table>
      <div class="doc-warn">
        <code>S3_ENDPOINT</code> 或 <code>S3_BUCKET</code> 为空时，切到 <code>s3</code> 模式会让整个媒体模块不可用（上传、读取都报错）。改配置请一次性写全六个值。
      </div>

      <h3>5.3 主流 S3 兼容服务商对照（国际为主）</h3>
      <p>下表是各服务商控制台的申请入口、Endpoint 形态与密钥获取位置。填 <code>.env</code> 时把 <code>{region}</code>、<code>{account_id}</code> 换成你自己控制台里显示的实际值。</p>
      <table>
        <tr><th>服务商</th><th>申请入口（控制台）</th><th>Endpoint 形态</th><th>Region 示例</th><th>Access Key / Secret 获取位置</th><th>注意点</th></tr>
        <tr>
          <td><strong>AWS S3</strong></td>
          <td><code>s3.console.aws.amazon.com/s3/buckets</code></td>
          <td><code>https://s3.{region}.amazonaws.com</code></td>
          <td><code>us-east-1</code>、<code>eu-west-1</code>、<code>ap-southeast-1</code></td>
          <td>IAM → 用户 → 安全凭证 → 创建访问密钥</td>
          <td>默认区块公共访问保持开启；请求与出网流量单独计费，海外多区域要选离访客近的区</td>
        </tr>
        <tr>
          <td><strong>Cloudflare R2</strong></td>
          <td><code>dash.cloudflare.com</code> → R2 → 创建存储桶</td>
          <td><code>https://{account_id}.r2.cloudflarestorage.com</code></td>
          <td><strong><code>auto</code></strong>（必须写 auto）</td>
          <td>R2 → Manage R2 API Tokens → 创建 API 令牌，产出 Access Key ID 与 Secret Access Key</td>
          <td>Secret 只显示一次；region 填具体区名会签名失败；无出网流量费，海外覆盖好，性价比首选</td>
        </tr>
        <tr>
          <td><strong>Backblaze B2</strong></td>
          <td><code>secure.backblaze.com/b2_buckets.htm</code></td>
          <td><code>https://s3.{region}.backblazeb2.com</code></td>
          <td><code>us-west-004</code>、<code>eu-central-003</code></td>
          <td>App Keys → Add a New Application Key：<code>keyID</code> 填 Access Key，<code>applicationKey</code> 填 Secret</td>
          <td>Secret 只显示一次；建桶时选 Private；只给该桶授权，不要用 master key</td>
        </tr>
        <tr>
          <td><strong>Wasabi</strong></td>
          <td><code>console.wasabisys.com</code></td>
          <td><code>https://s3.{region}.wasabisys.com</code></td>
          <td><code>us-east-1</code>、<code>eu-central-1</code>、<code>ap-southeast-1</code></td>
          <td>Access Keys → Create New Access Key</td>
          <td>无出网费但按最短存储期计费，小文件频繁删改可能产生额外费用；删桶前要清空</td>
        </tr>
        <tr>
          <td><strong>DigitalOcean Spaces</strong></td>
          <td><code>cloud.digitalocean.com/spaces</code></td>
          <td><code>https://{region}.digitaloceanspaces.com</code></td>
          <td><code>nyc3</code>、<code>sfo3</code>、<code>ams3</code>、<code>sgp1</code></td>
          <td>API → Spaces Keys → Generate New Key（Key 与 Secret 各一份）</td>
          <td>建 Space 时把 File Listing 关掉、权限设 Private；密钥对账号下所有 Space 有效，注意最小化使用</td>
        </tr>
        <tr>
          <td><strong>Linode / Akamai Object Storage</strong></td>
          <td><code>cloud.linode.com/object-storage/buckets</code></td>
          <td><code>https://{region}.linodeobjects.com</code></td>
          <td><code>us-east-1</code>、<code>eu-central-1</code>、<code>ap-south-1</code></td>
          <td>Object Storage → Access Keys → Create Access Key</td>
          <td>需先开通对象存储并在就近区域建桶；不同区域是独立端点，桶不能跨区访问</td>
        </tr>
        <tr>
          <td><strong>Scaleway Object Storage</strong></td>
          <td><code>console.scaleway.com</code> → Object Storage → 创建存储桶</td>
          <td><code>https://s3.{region}.scw.cloud</code></td>
          <td><code>fr-par</code>、<code>nl-ams</code>、<code>pl-waw</code></td>
          <td>IAM → API keys → 生成密钥（Access Key / Secret Key）</td>
          <td>需先有 Project；密钥权限要覆盖对象存储读写；欧洲访问延迟低</td>
        </tr>
        <tr>
          <td><strong>Vultr Object Storage</strong></td>
          <td><code>my.vultr.com/objectstorage/</code></td>
          <td><code>https://{region}.vultrobjects.com</code></td>
          <td><code>ewr1</code>、<code>sjc1</code>、<code>ams1</code>、<code>sgp1</code></td>
          <td>对象存储详情页 → S3 凭据（Access Key / Secret Key）</td>
          <td>凭证与桶同区域绑定；部分区域需单独开通，开通后在详情页复制端点</td>
        </tr>
        <tr>
          <td><strong>Hetzner Object Storage</strong></td>
          <td><code>console.hetzner.cloud</code> → Object Storage</td>
          <td><code>https://{location}.your-objectstorage.com</code></td>
          <td><code>fsn1</code>、<code>nbg1</code>、<code>hel1</code></td>
          <td>Security → S3 credentials → 生成凭据</td>
          <td>端点形式为「位置 + 固定后缀」，不是 <code>s3.</code> 前缀，别照抄 AWS 格式；桶名需全局唯一</td>
        </tr>
        <tr>
          <td><strong>MinIO（自建）</strong></td>
          <td>自建控制台（默认 9001 端口）</td>
          <td><code>https://你的域名或IP:9000</code></td>
          <td><code>us-east-1</code>（与服务端签名保持一致）</td>
          <td>Console → Access Keys → Create Access Key</td>
          <td>适合自有服务器；对外必须走 HTTPS，否则密钥在链路上裸传；桶仍要设私有</td>
        </tr>
      </table>
      <div class="doc-note">
        服务商的入口地址、端点格式、权限页名称会随版本调整，填写前以你控制台实际显示为准。上表只用于快速定位「去哪里申请、Endpoint 长什么样」。如果你的服务商强制 virtual-hosted 寻址，需要改代码适配，本系统默认不支持。
      </div>

      <h3>5.4 接入步骤（七步）</h3>
      <ol>
        <li><strong>建私有桶</strong>：在服务商控制台建一个 bucket，区域选离目标访客最近的，权限设私有，记下桶名与区域代码。</li>
        <li><strong>建最小权限密钥</strong>：只授予该桶的读、写、删、列举权限，不要用账号主密钥。</li>
        <li><strong>确认网络可达</strong>：在服务器上先 <code>curl -I https://你的端点</code>，能通再改配置，否则只会看到 502。</li>
        <li><strong>写 .env</strong>：一次写全 <code>MEDIA_MODE=s3</code> 与五个 S3 参数（见 5.2）。</li>
        <li><strong>生效</strong>：系统在每个请求开始时读取 <code>.env</code>，保存后刷新页面即生效；若你用常驻进程模式（如 Swoole / RoadRunner），需重启进程。</li>
        <li><strong>自测上传</strong>：进媒体库传一张 PNG，进度完成即表示写入成功。</li>
        <li><strong>自测读取</strong>：打开该媒体的 <code>/media/{id}</code>，应返回 200、正确的 Content-Type，并带一年强缓存头。</li>
      </ol>
      <pre><code># .env 片段（以 Cloudflare R2 为例）
MEDIA_MODE=s3
S3_ENDPOINT=https://1a2b3c4d5e6f.r2.cloudflarestorage.com
S3_BUCKET=mysite-media
S3_REGION=auto
S3_ACCESS_KEY=你的AccessKeyID
S3_SECRET_KEY=你的SecretAccessKey</code></pre>

      <h3>5.5 三种存储模式的行为差异</h3>
      <table>
        <tr><th>模式</th><th>上传怎么走</th><th>读取怎么走</th><th>存储地址是否外露</th></tr>
        <tr>
          <td>本地磁盘（<code>MEDIA_MODE=local</code>）</td>
          <td>服务端写入实例磁盘目录</td>
          <td><code>/media/{id}</code> 直接读文件</td>
          <td>不外露（本来也没有外部地址）</td>
        </tr>
        <tr>
          <td>对象存储 + 代理上传</td>
          <td>浏览器先拿预签名地址直传；失败自动回落到应用服务器分片转发（8 MB/片）</td>
          <td>应用服务器带签名取回对象再输出</td>
          <td>不外露</td>
        </tr>
        <tr>
          <td>对象存储 + 接口直传</td>
          <td>接口返回 <code>mode=direct</code> 与预签名 PUT 地址，由调用方直接上传</td>
          <td>同上一行</td>
          <td><strong>该次上传会外露</strong>：预签名地址包含存储域名，有效期 15 分钟、仅限单个对象</td>
        </tr>
      </table>

      <h3>5.6 proxy 模式下的地址隔离约束（务必对齐）</h3>
      <ul>
        <li><strong>读取永不跳转。</strong> 服务端不会对访客返回 302 指向存储域名，而是取回对象后由应用服务器输出，响应头里没有 <code>Location</code>，也没有服务商域名。</li>
        <li><strong>不做签名直链。</strong> 系统不使用「临时签名 GET 地址」这种方案，所以不存在链接过期后页面裂图的问题。</li>
        <li><strong>上传是唯一的暴露口。</strong> 只有走接口直传时，预签名 PUT 地址会交给调用方；如果你要求「任何客户端都看不到存储域名」，就让上传也走应用服务器（后台表单或分片通道），不要使用 direct 模式。</li>
        <li><strong>内容里只放 <code>/media/{id}</code>。</strong> 如果历史内容里曾经粘过服务商直链，切换存储后这些链接会失效且绕过缓存策略，需要批量替换。</li>
        <li><strong>自定义媒体域名 / CDN：当前版本没有对应配置项。</strong> 想加速只能在应用层做：把 <code>/media/</code> 作为回源路径接到你的 CDN 或反向代理上做缓存；不要把桶直接开放给访客，也不要把 S3 域名写进页面。</li>
        <li><strong>代价要认。</strong> proxy 模式下所有媒体流量都经过应用服务器，会吃带宽和 CPU（读取时整对象先落到临时文件再输出）。媒体量大时请在应用前面加缓存层，而不是期待对象存储自动分流。</li>
      </ul>

      <h3>5.7 故障对照表</h3>
      <table>
        <tr><th>现象</th><th>真实原因</th><th>处理</th></tr>
        <tr><td>页面上只看到「对象存储操作失败」（502）</td><td>服务端对存储的请求返回了 4xx/5xx，详细原因只在日志里</td><td>打开 <code>data/logs/s3-当天日期.jsonl</code>，看 <code>s3.request_failed</code> 的 <code>status</code> 字段</td></tr>
        <tr><td>日志 status 403 / <code>SignatureDoesNotMatch</code></td><td>Region 与服务商要求不一致（R2 必须 <code>auto</code>）；或 Endpoint 写成了 virtual-hosted；或密钥抄漏字符</td><td>核对 <code>S3_REGION</code> 与 <code>S3_ENDPOINT</code>，密钥重新生成一次</td></tr>
        <tr><td>日志 status 404 / <code>NoSuchBucket</code></td><td>桶名写错、桶在别的区域、或端点与桶区域不匹配</td><td>从控制台复制桶名与端点，注意大小写</td></tr>
        <tr><td>日志 status 403 / <code>AccessDenied</code></td><td>密钥没有该桶的读写权限，或桶策略拒绝</td><td>给密钥补 PutObject / GetObject / DeleteObject 权限</td></tr>
        <tr><td>日志里 curl 错误非空、连接超时</td><td>服务器出网被拦，或端点不可达</td><td>先在服务器上 curl 端点确认连通性，再查防火墙/代理</td></tr>
        <tr><td>历史图片切到对象存储后 404</td><td>旧对象还在原存储里，新存储没有同 key 的对象</td><td>按 <code>站点ID/uploads/…</code> 的 key 路径迁移过去，或先切回原模式</td></tr>
        <tr><td>上传报 415</td><td>文件类型不在白名单</td><td>转成 PNG / JPG / WEBP / GIF / AVIF / PDF / MP4</td></tr>
        <tr><td>上传报 413</td><td>站点媒体配额用满</td><td>清理回收站里的旧媒体释放空间</td></tr>
      </table>

      <h3>5.8 运维与迁移</h3>
      <ul>
        <li><strong>key 结构固定</strong>为 <code>站点ID/uploads/年/月/媒体ID.扩展名</code>，可按前缀做生命周期规则与成本归属。</li>
        <li><strong>切换存储前先迁对象</strong>：本地与对象存储之间切换，必须保持相对 key 一致；只改 .env 不迁对象，历史媒体全部读不到。</li>
        <li><strong>备份要成对</strong>：数据库里只存 key 与元信息，备份 SQLite 的同时必须备份桶（或本地媒体目录），否则恢复后全是空引用。</li>
        <li><strong>密钥只放 .env</strong>：不要写进代码、不要提交进仓库、不要贴到工单里。后台文档页刻意只显示「当前用哪种存储、是否配置完整」，不显示端点与密钥。</li>
      </ul>
    </section>

    <!-- ========== 6 域名绑定 ========== -->
    <section id="domains">
      <h2>6. 域名绑定</h2>
      <p>域名决定访客用哪个地址打开你的站点。一个站点可以绑多个域名，但只有一个是主域名，用于生成站内绝对地址与 SEO 规范链接。</p>

      <h3>6.1 操作步骤</h3>
      <ol>
        <li>进「域名」→ 填主机名（<strong>不要带 <code>https://</code>、不要带路径</strong>），提交。</li>
        <li>到域名服务商那里加解析记录（见 6.2），等待生效。</li>
        <li>回到「域名」点「检测」，系统会查该主机的 A / AAAA / CNAME 记录。</li>
        <li>检测到记录后状态变为已生效；需要的话点「设为主域」。</li>
      </ol>

      <h3>6.2 解析记录怎么加</h3>
      <table>
        <tr><th>场景</th><th>记录类型</th><th>主机记录</th><th>记录值</th></tr>
        <tr><td>用子域名（推荐）</td><td>A</td><td><code>blog</code></td><td>服务器公网 IP</td></tr>
        <tr><td>用根域名</td><td>A</td><td><code>@</code></td><td>服务器公网 IP</td></tr>
        <tr><td>走 CDN / 代理（如 Cloudflare）</td><td>CNAME</td><td>你要的子域名</td><td>CDN 分配的接入地址</td></tr>
        <tr><td>IPv6</td><td>AAAA</td><td>同上</td><td>服务器 IPv6 地址</td></tr>
      </table>
      <div class="doc-warn">
        检测的含义是「这个域名现在有解析记录」，<strong>不代表它已经指向本系统所在服务器</strong>。检测通过后如果仍打不开，请检查 A/CNAME 是否指向正确的机器，以及反向代理是否把该域名转发进来。证书同理：系统不签发 HTTPS 证书，需要在外层（Cloudflare、nginx 等）配置，后台的证书状态列不会因为你加了 DNS 就自动变成有效。
      </div>
    </section>

    <!-- ========== 7 接口与令牌 ========== -->
    <section id="api">
      <h2>7. 接口与令牌</h2>
      <p>接口用于把内容接到自建前端、静态站生成器或自动化脚本。鉴权用站点级令牌（PAT），令牌只属于一个站点，天然隔离。</p>

      <h3>7.1 创建令牌</h3>
      <ol>
        <li>进「设置与令牌」→ 填令牌名称 → 勾选权限范围 → 创建。</li>
        <li>创建后明文<strong>只回显这一次</strong>，请立刻复制保存；服务端只存哈希，丢了只能吊销重建。</li>
        <li>调用时放在请求头：<code>Authorization: Bearer ac_pat_xxx</code>。</li>
      </ol>
      <div class="doc-note">
        站点上下文由令牌自身携带，因此不必再传 <code>X-Site-Id</code>；如果你按旧文档传了，也会被忽略（不报错）。这样设计是为了避免「拿着 A 站令牌改 B 站内容」的越权。
      </div>

      <h3>7.2 常用接口</h3>
      <table>
        <tr><th>方法</th><th>路径</th><th>作用</th><th>所需权限</th></tr>
        <tr><td>GET</td><td><code>/api/v1/whoami</code></td><td>验证令牌、返回用户/站点/权限范围</td><td>任意</td></tr>
        <tr><td>GET</td><td><code>/api/v1/system/info</code></td><td>系统状态探测（版本、站点/用户/媒体计数、数据库大小、剩余磁盘、最近备份时间、健康项），只读</td><td>admin</td></tr>
        <tr><td>GET</td><td><code>/api/v1/site</code></td><td>站点基本信息</td><td>content:read</td></tr>
        <tr><td>GET</td><td><code>/api/v1/collections</code></td><td>集合列表</td><td>content:read</td></tr>
        <tr><td>GET</td><td><code>/api/v1/collections/{slug}</code></td><td>单个集合及其字段定义</td><td>content:read</td></tr>
        <tr><td>GET</td><td><code>/api/v1/entries</code></td><td>条目列表（可按集合、状态筛选）</td><td>content:read</td></tr>
        <tr><td>POST</td><td><code>/api/v1/entries</code></td><td>新建条目</td><td>content:write</td></tr>
        <tr><td>GET</td><td><code>/api/v1/entries/{id}</code></td><td>条目详情</td><td>content:read</td></tr>
        <tr><td>PATCH</td><td><code>/api/v1/entries/{id}</code></td><td>更新条目（建议带 <code>rev</code> 做并发保护）</td><td>content:write</td></tr>
        <tr><td>POST</td><td><code>/api/v1/entries/{id}/publish</code></td><td>发布条目</td><td>content:publish</td></tr>
        <tr><td>DELETE</td><td><code>/api/v1/entries/{id}</code></td><td>删除条目（软删）</td><td>content:delete</td></tr>
        <tr><td>GET</td><td><code>/api/v1/media</code></td><td>媒体列表</td><td>media:read</td></tr>
        <tr><td>POST</td><td><code>/api/v1/media/begin</code></td><td>申请上传，返回直传地址或代理模式标记</td><td>media:write</td></tr>
        <tr><td>POST</td><td><code>/api/v1/media/{id}/complete</code></td><td>确认上传完成、写入元信息</td><td>media:write</td></tr>
        <tr><td>POST</td><td><code>/api/media/{id}/chunk</code></td><td>分片上传（8 MB/片）</td><td>media:write</td></tr>
        <tr><td>DELETE</td><td><code>/api/v1/media/{id}</code></td><td>删除媒体</td><td>media:delete</td></tr>
        <tr><td>GET / POST</td><td><code>/api/v1/domains</code></td><td>域名列表 / 添加域名</td><td>domain:read / domain:write</td></tr>
        <tr><td>POST</td><td><code>/api/v1/domains/{id}/verify</code></td><td>触发域名解析检测</td><td>domain:write</td></tr>
        <tr><td>GET</td><td><code>/api/v1/analytics/summary</code></td><td>访问统计汇总</td><td>analytics:read</td></tr>
        <tr><td>GET</td><td><code>/api/v1/logs/audit</code></td><td>审计日志（第 8.2 节）</td><td>logs:read 或 admin</td></tr>
      </table>

      <h3>7.3 权限范围（scopes）</h3>
      <p>创建令牌时按需勾选，最小化授权：<code>content:read</code>、<code>content:write</code>、<code>content:publish</code>、<code>content:delete</code>、<code>media:read</code>、<code>media:write</code>、<code>media:delete</code>、<code>domain:read</code>、<code>domain:write</code>、<code>analytics:read</code>、<code>logs:read</code>、<code>settings:read</code>、<code>settings:write</code>、<code>admin</code>。其中 <code>admin</code> 是通配，包含全部权限，仅在服务端集成时使用。</p>
      <pre><code>curl -H "Authorization: Bearer ac_pat_xxxxxxxx" \
     https://你的域名/api/v1/whoami</code></pre>
      <h3>7.4 智能体接入（MCP 与 skills.md）</h3>
      <p><code>GET /mcp</code> 返回服务概览与工具清单；<code>POST /mcp</code> 走 JSON-RPC 2.0（<code>initialize</code>、<code>ping</code>、<code>tools/list</code>、<code>tools/call</code>、<code>resources/list</code>、<code>resources/read</code>、<code>prompts/list</code>），鉴权同样用 <code>Authorization: Bearer &lt;令牌&gt;</code>。工具覆盖内容模型、条目、首页与模板外观，读 <code>anglersites://skills.md</code> 资源可拿到完整说明。</p>
      <p>把 <a href="/skills.md" target="_blank" rel="noopener">/skills.md</a> 这一页直接交给外部智能体，它就能自己装好并开始建页面、做模板；人读版在 <a href="/docs" target="_blank" rel="noopener">/docs</a>。模板类工具需要 <code>site:write</code> 权限。</p>

      <h3>7.5 首页与正文编辑器</h3>
      <p>在「文章」里对已发布文章点「设为首页」，站点根路径就渲染这张页面；点「取消首页」回到文章列表。草稿不能设首页。</p>
      <p>正文有两种字段：<code>text</code> 是富文本，存 HTML（加粗、标题、列表、链接，脚本会被清洗）；<code>portableText</code> 是块编辑器，存块数组，块类型有 <code>paragraph</code>、<code>h1</code>、<code>h2</code>、<code>h3</code>、<code>quote</code>、<code>code</code>、<code>ul</code>、<code>ol</code>、<code>image</code>、<code>hr</code>。老内容里的纯文本会自动按段落渲染，不需要迁移。</p>
      <p>外观在「模板外观」里调：颜色、圆角、内容宽度、字号、字体、页头布局、列表样式、首页大标题、页脚文字，右侧实时预览，保存后点「启用」才对前台生效。</p>

      <div class="doc-warn">
        写操作的 <code>dry_run</code> 预演当前版本<strong>尚未提供</strong>，请不要按该参数接入；除本章列出的地址外，其余路径都不可依赖。
      </div>
    </section>

    <!-- ========== 8 统计与审计 ========== -->
    <section id="stats">
      <h2>8. 访问统计与审计</h2>

      <h3>8.1 访问统计</h3>
      <p>「访问统计」按天汇总浏览量、独立访客、热门路径、来源与设备分布，可切换近 7 / 30 / 90 天。逐次访问明细保留 30 天，按天汇总保留 400 天，超出后只留汇总。</p>
      <table>
        <tr><th>指标</th><th>口径</th></tr>
        <tr><td>浏览量（PV）</td><td>按页面路径累计的访问次数，机器人流量不计入</td></tr>
        <tr><td>独立访客（UV）</td><td>同一自然日内、同一会话首次访问该路径算一次；会话基于「IP + 浏览器标识 + 盐值」的哈希，不做用户级追踪</td></tr>
        <tr><td>热门路径</td><td>按 PV 排序的前 10 条路径</td></tr>
        <tr><td>来源</td><td>按 referrer 主机名归组；直接访问归入空来源</td></tr>
        <tr><td>设备</td><td>按 User-Agent 粗分桌面 / 移动 / 平板</td></tr>
      </table>
      <div class="doc-note">
        系统<strong>不会自动往你的前台页面注入统计脚本</strong>。数据来自前台模板主动上报到 <code>/_e</code>：请求体里带 <code>path</code>，可选 <code>referrer</code>、<code>status</code>、<code>utm_source</code>、<code>duration_ms</code>。想让统计页有数据，请在你的站点模板里加一段上报逻辑；否则统计页会一直是空的。
      </div>

      <h3>8.2 审计日志</h3>
      <p>关键动作会留下审计记录，用于事后追溯「谁在什么时候改了什么」。审计日志目前<strong>没有后台页面</strong>，通过接口读取：<code>GET /api/v1/logs/audit</code>，需要 <code>logs:read</code> 或 <code>admin</code> 权限。</p>
      <table>
        <tr><th>类别</th><th>记录的动作</th></tr>
        <tr><td>账号</td><td><code>user.register</code>、<code>user.login</code></td></tr>
        <tr><td>内容</td><td><code>content.publish</code>、<code>content.unpublish</code>、<code>content.trash</code>；接口侧另有 <code>entry.create</code>、<code>entry.update</code>、<code>entry.publish</code>、<code>entry.delete</code></td></tr>
        <tr><td>媒体</td><td><code>media.upload</code>、<code>media.trash</code>；接口侧另有 <code>media.begin</code>、<code>media.complete</code>、<code>media.delete</code></td></tr>
        <tr><td>域名</td><td><code>domain.add</code>、<code>domain.primary</code>、<code>domain.remove</code></td></tr>
        <tr><td>配置与令牌</td><td><code>site.settings.update</code>、<code>token.revoke</code></td></tr>
      </table>
      <p>每条记录包含时间、操作者、站点、目标对象与关键参数（如发布时的版本号、上传时的文件大小与类型）。排查异常时，先在审计里定位动作，再对照 <code>data/logs/</code> 下的服务端日志看请求细节。</p>
    </section>

    <section id="update">
      <h2>9. 版本升级与自动更新</h2>

      <h3>9.1 版本号与发布资产</h3>
      <p>版本号只有一个来源：仓库根目录的 <code>VERSION</code> 文件（内容如 <code>1.0.0</code>）。正式版本以 <code>v*</code> 标签（如 <code>v1.0.1</code>）触发 GitHub Actions 自动打包，产物挂在 GitHub Releases 上，每个 Release 固定包含两个资产：</p>
      <table>
        <tr><th style="width:34%">资产</th><th>说明</th></tr>
        <tr><td class="mono">anglersites-&lt;版本&gt;.zip</td><td>完整程序代码，已排除 <code>.env</code>、<code>data/</code> 目录、<code>backups/</code>、缓存与临时文件；解包即可运行，不携带任何密钥与业务数据。</td></tr>
        <tr><td class="mono">SHA256SUMS.txt</td><td>上面 zip 的 SHA256 校验值。后台与命令行安装都会强制校验，校验不通过直接终止，不会覆盖任何文件。</td></tr>
      </table>
      <div class="doc-note">Release 正文由 Actions 自动生成，列出本次提交的变更清单；后台「检查更新」看到的更新说明就是这段正文。</div>

      <h3>9.2 在后台检查更新</h3>
      <p>进入「设置」页顶部的<b>系统版本与更新</b>卡片，可看到当前版本与自动安装开关状态。点击<b>检查更新</b>后：</p>
      <ul>
        <li>读取 GitHub Releases 的最新正式版本，与本地版本比较（<code>1.0.10</code> 大于 <code>1.0.9</code>，不是字符串比较）；</li>
        <li>存在新版本时展示版本号、发布时间、预发布标记、更新说明全文，以及 Release 页面、安装包、SHA256 校验文件三个下载入口；</li>
        <li>检查本身是<b>只读</b>操作，只写一份结果缓存到 <code>data/tmp/update-check.json</code>，不会下载或改动任何程序文件。</li>
      </ul>
      <p>确认要升级时，勾选「我已知晓覆盖风险，并已手工备份 <code>data/app.sqlite</code>」再点<b>安装更新</b>。未勾选不会执行。若服务器未启用 PHP <code>zip</code> 扩展，后台安装按钮不出现，只能走命令行。</p>

      <h3>9.3 命令行更新（推荐用于生产）</h3>
      <table>
        <tr><th style="width:38%">命令</th><th>作用</th></tr>
        <tr><td class="mono">php bin/update.php</td><td>只检查并打印当前版本、最新版本与变更说明；退出码 0=已是最新，2=有新版本，1=检查失败（网络/仓库/无 Release）。</td></tr>
        <tr><td class="mono">php bin/update.php --json</td><td>同上，输出 JSON，便于监控脚本采集。</td></tr>
        <tr><td class="mono">php bin/update.php --auto</td><td>供 cron 调用。<b>自动安装未开启时只检查不安装</b>；<code>.env</code> 里 <code>UPDATE_AUTO_INSTALL=true</code> 时才真正下载并覆盖安装。</td></tr>
        <tr><td class="mono">php bin/update.php --apply</td><td>人工安装最新版。交互终端会要求输入 <code>yes</code> 确认；非交互环境必须再加 <code>--yes</code>。</td></tr>
        <tr><td class="mono">php bin/update.php --apply --yes --force</td><td>强制重装同一版本（修复性重装时使用）。</td></tr>
      </table>
      <div class="doc-note">cron 示例（每天 03:00 检查；未开启自动安装时该命令不会改动任何文件）：<br>
        <code>0 3 * * * cd /path/to/anglersites &amp;&amp; php bin/update.php --auto &gt;&gt; data/logs/update-cron.log 2&gt;&amp;1</code>
      </div>

      <h3>9.4 安装过程做了什么</h3>
      <table>
        <tr><th style="width:22%">步骤</th><th>行为</th></tr>
        <tr><td>1. 校验</td><td>下载 zip 与 <code>SHA256SUMS.txt</code>，比对 SHA256；不一致立即终止。</td></tr>
        <tr><td>2. 解包</td><td>解压到 <code>data/tmp/update-&lt;时间戳&gt;/</code>，并检查包内 <code>VERSION</code> 与 Release 标签一致。</td></tr>
        <tr><td>3. 备份</td><td>把现有程序目录整体复制到 <code>backups/code-&lt;版本&gt;-&lt;时间戳&gt;/</code>，失败时用它回滚。</td></tr>
        <tr><td>4. 覆盖</td><td>用包内文件覆盖 <code>app/ views/ public/ bin/ migrations/ VERSION</code> 等程序文件。</td></tr>
        <tr><td>5. 保留</td><td><code>.env</code> 与 <code>data/</code>（SQLite 库、日志、媒体文件）<b>不会被覆盖或删除</b>。</td></tr>
        <tr><td>6. 迁移</td><td>执行 <code>php bin/migrate.php</code>，补齐新增的表与字段。</td></tr>
        <tr><td>7. 回滚</td><td>任一步失败即用备份恢复代码目录，并把错误写入日志与后台提示。</td></tr>
      </table>

      <h3>9.5 风险与回滚边界</h3>
      <div class="doc-warn">
        <b>更新是高风险操作。</b>覆盖会<b>直接替换磁盘上的程序文件</b>：如果你改过源码、改过视图模板或打过本地补丁，它们都会丢失；<b>失败回滚只恢复代码，数据库结构变更不可回退</b>。务必在升级前手工备份 <code>data/app.sqlite</code>，并优先在低峰期操作。
      </div>
      <ul>
        <li>自动安装默认关闭；开启需在 <code>.env</code> 写明 <code>UPDATE_AUTO_INSTALL=true</code>，关闭则删掉该行或置为 <code>false</code>。</li>
        <li>回滚是手动动作：把 <code>backups/code-*</code> 中对应目录的内容复制回程序目录，再恢复自己备份的 SQLite 文件。</li>
        <li>升级后先访问首页与后台设置页，确认页面正常、无 500，再恢复业务流量。</li>
        <li>版本降级不受支持，只能用备份手动恢复。</li>
      </ul>
      <div class="doc-note">相关 <code>.env</code> 变量：<code>UPDATE_REPO</code>（默认 <code>alaikis/anglersites</code>，换仓库时填写）、<code>UPDATE_AUTO_INSTALL</code>（默认 <code>false</code>）。</div>

      <h3>9.6 检查更新报错怎么办</h3>
      <table>
        <tr><th style="width:32%">报错特征</th><th>原因与处理</th></tr>
        <tr><td>缺少 CA 证书 / certificate problem</td><td>服务器 PHP 未配置根证书。下载 <code>https://curl.se/ca/cacert.pem</code> 保存为 <code>data/cacert.pem</code>（升级不会删除 data 目录），或在 <code>.env</code> 指定 <code>UPDATE_CA_BUNDLE=/绝对路径/cacert.pem</code>。程序会依次尝试该变量、<code>php.ini</code> 的 <code>curl.cainfo</code>/<code>openssl.cafile</code>、<code>data/cacert.pem</code>。</td></tr>
        <tr><td>仓库暂未发布任何 Release</td><td>仓库还没有打过 <code>v*</code> 标签，或仓库是私有的。公开仓库打标签即产出 Release；私有仓库需在 <code>.env</code> 配 <code>UPDATE_GITHUB_TOKEN</code>（只读权限即可）。</td></tr>
        <tr><td>API 限流（403 / rate limit）</td><td>GitHub 对匿名请求限流，配置 <code>UPDATE_GITHUB_TOKEN</code> 可提升额度。</td></tr>
        <tr><td>连接超时</td><td>服务器出网受限，需放通 <code>api.github.com</code>、<code>github.com</code>、<code>objects.githubusercontent.com</code>，或经代理出网。</td></tr>
      </table>
      <div class="doc-warn">内网无 CA 的应急开关 <code>UPDATE_SSL_INSECURE=true</code> 会<b>关闭证书校验</b>，仅建议在完全可信的内网临时使用；正式环境请正确配置 CA。注意：即便关闭证书校验，安装包仍会强制校验 SHA256。</div>
    </section>

    <section id="tags">
      <h2>10. 模板标签</h2>
      <p>模板的「页面骨架」里可以直接写 HTML，再用 <code>[[标签:引用 参数]]</code> 从数据库取内容。留空骨架就继续用系统默认页面，不影响现有站点。语法是双中括号包裹，标签名后面紧跟冒号，再跟一个引用名；参数用空格分隔，支持 <code>key=value</code> 和引号值。</p>

      <h3>10.1 常用标签速查</h3>
      <table>
        <tr><th style="width:34%">写法</th><th>输出</th></tr>
        <?php foreach (TemplateTags::catalog() as $item): ?>
        <tr><td class="mono"><?= Str::h((string) $item['tag']) ?></td><td><?= Str::h((string) $item['desc']) ?></td></tr>
        <?php endforeach; ?>
      </table>

      <h3>10.2 三个通用参数</h3>
      <table>
        <tr><th style="width:26%">参数</th><th>作用</th></tr>
        <tr><td class="mono">variant=名字</td><td>给这个标签挂一个版本。命中条件时用版本里的属性、文字或整段 HTML 覆盖原结果；不命中就原样输出。<b>一个标签只能挂一个版本</b>，多个同时命中时按优先级取最高的一条。</td></tr>
        <tr><td class="mono">when="表达式"</td><td>条件成立才输出，不成立就整段消失（连外层包裹标签一起不输出）。表达式如 <code>device=mobile</code>、<code>language in es-es,en</code>。</td></tr>
        <tr><td class="mono">as="h2"</td><td>给纯文本结果包一层标签，省得手写 &lt;h2&gt;。目前支持 h1/h2/h3/p/span/div。</td></tr>
      </table>
      <div class="doc-note">例子：<code>&lt;h1&gt;[[field:title variant=hero-title when="device=mobile"]]&lt;/h1&gt;</code>，手机端访客看到的是龙抬头版本的标题，桌面端还是原标题。</div>

      <h3>10.3 在后台怎么配</h3>
      <ul>
        <li>模板编辑页下方「页面骨架（模板源）」写 HTML，上面一排按钮点一下就把标签插到光标处，右侧预览会跟着刷新。</li>
        <li>走「模板 → 标签版本」页给 <code>variant=名字</code> 挂条件：左边选字段和操作符，右边填值；下面再填要覆盖的属性和文字。模板骨架里已经写过的 <code>variant=</code> 名字会自动出现在输入框的待选清单里。</li>
        <li>版本页面不绑任何条目，改一次全站生效。暂停（而不是删除）可以立刻验证「下线后是否回到原样」。</li>
      </ul>

      <h3>10.4 边界与安全</h3>
      <div class="doc-warn">
        <b>骨架是源码但会被净化。</b>保存时走 <code>Render::sanitizeHtml()</code>：<code>&lt;script&gt;</code>、<code>&lt;iframe&gt;</code>、<code>on*</code> 事件属性、<code>javascript:</code> 链接一律丢弃；图片地址只允许站内 <code>/media/{id}</code> 和 <code>https://</code>。所以不要指望在骨架里写 JS 交互逻辑。
      </div>
      <ul>
        <li><b>机器判定字段不能做分流条件。</b><code>is_bot</code>、<code>risk_score</code>、指纹这类字段只能用于统计、剔除和排查，写进 <code>when</code> 或版本条件会被直接拒绝，标签不输出。</li>
        <li><b>未识别的标签原样保留</b>，不会让页面 500；引用不存在的资源输出空串。</li>
        <li><b>版本文字的覆盖对象是原输出</b>：原来没输出内容的标签，改用「整段 HTML」覆盖才有效果。</li>
        <li>骨架上限 200KB，超出部分截断保存。</li>
      </ul>
    </section>

    <section id="blocks">
      <h2>11. 页面编辑（块编辑器）</h2>
      <p>一篇内容除了「字段」之外，还可以用搭积木的方式拼整页：进「内容 → 某篇文章 → 页面编辑（块）」，左边点组件，中间填内容，顺序就是页面顺序。不建块的内容继续按原来的正文渲染，两者互不影响。</p>

      <h3>11.1 内置组件</h3>
      <table>
        <tr><th style="width:26%">分组</th><th>组件</th></tr>
        <?php foreach (Blocks::grouped() as $group => $items): ?>
        <tr>
          <td><?= Str::h((string) $group) ?></td>
          <td><?= Str::h(implode('、', array_map(static fn (array $d): string => (string) $d['label'], $items))) ?></td>
        </tr>
        <?php endforeach; ?>
      </table>

      <h3>11.2 每个组件都能挂版本</h3>
      <ul>
        <li>每个块存下来时带一把钥匙（<code>blk_</code> 开头的编号），块编辑器下方的「组件版本」就用这把钥匙挂条件。</li>
        <li>命中条件时，用版本里填的字段覆盖这个块；<b>也可以把 type 改成别的组件</b>，比如桌面端是横幅、手机端换成纯文字段落。</li>
        <li>条件和条目版本共用一套字段与操作符；<b>机器判定字段（<code>is_bot</code>、<code>risk_score</code>）一律不能当条件</b>，填了会被丢弃。</li>
        <li>暂停版本立刻回到原块，删除版本不影响原块本身。</li>
      </ul>

      <h3>11.3 边界</h3>
      <div class="doc-note">
        单条内容最多 300 个块、块数据总量上限 240KB；富文本与自定义 HTML 走和模板骨架同一套净化规则（去 <code>&lt;script&gt;</code>、事件属性、<code>javascript:</code>，图片只认 <code>/media/{id}</code> 与 https）。保存带版本号，两个人同时改同一条会提示刷新，不会互相覆盖。
      </div>
    </section>

    <section id="layout">
      <h2>12. 布局画布与全屏</h2>
      <p>块编辑器（第 11 节）支持两种排版模式：<strong>堆叠</strong>（默认，块按文档顺序纵向排列）和<strong>自由</strong>（每个块可在画布上拖到任意坐标）。切到自由模式后，页面变成一块可缩放、可平移的画布，块用 x/y 坐标与 z 层叠定位；前台按坐标渲染，窄屏自动降级为堆叠，阅读顺序不变。</p>

      <h3>12.1 自由定位</h3>
      <ul>
        <li>工具条或属性面板的「布局」标签可整页切「堆叠 / 自由」，也可逐块设置。</li>
        <li>自由模式下直接拖拽块到画布任意位置，坐标归一化到设计单位（1200 基准宽）后保存；缩放只影响视口，不写入数据。</li>
        <li>可选吸附：对齐 8px 网格或块边线，避免像素级手抖。</li>
        <li>前台渲染时容器高度自动计算；视口宽度不足时自动回退为堆叠流式布局。</li>
      </ul>

      <h3>12.2 缩放与平移</h3>
      <ul>
        <li>画布支持 <strong>25%–200%</strong> 缩放：点工具条放大/缩小按钮，或按住 Ctrl 滚轮。</li>
        <li>平移画布：空格键拖拽、中键拖拽，或用抓手工具。</li>
        <li>缩放与平移只改变视口（CSS <code>transform</code>），不修改块数据；关闭页面无任何持久化副作用。</li>
      </ul>

      <h3>12.3 全屏沉浸</h3>
      <ul>
        <li>点「全屏」按钮：后台侧栏与顶栏隐藏，画布占满整个视口，顶部出现悬浮工具条（返回 / 保存 / 退出全屏 / 缩放控制）。</li>
        <li>全屏状态记在 <code>sessionStorage</code>，同会话刷新后仍保持全屏；换浏览器或关闭标签后恢复。</li>
        <li>全屏下仍可打开整页预览浮层（<code>#blk-fp</code>），不影响沉浸编辑。</li>
      </ul>

      <h3>12.4 属性面板「布局」标签</h3>
      <p>选中一个块后，右侧属性面板出现「布局」标签页，可精确输入 <code>x</code>、<code>y</code>、<code>w</code>（宽）、<code>h</code>（高）、<code>z</code>（层叠顺序）数值，以及该块的「堆叠 / 自由」模式开关。数值即时生效，与拖拽等效。</p>

      <div class="doc-note">
        未设置 layout 的旧条目前台渲染与之前完全一致（像素级回归基线）；内容变体与 AI 覆盖逻辑不改动 layout 数据。自由块的 DOM 顺序保留，视觉位置变化不影响阅读顺序与可访问性。
      </div>
    </section>

    <section id="elementor">
      <h2>13. Elementor 编辑器体系（内容 + 模板）</h2>
      <p>统一的 Elementor 式文档模型与可视化编辑器同时驱动<b>内容</b>（条目正文块、整页/首页设计）和<b>模板</b>（模板库、主题模板）。旧块编辑器与整页设计器已并入统一编辑器，统一入口包括整页设计/首页设计、条目内容块、模板库、主题模板与站点外观模板。</p>

      <h3>13.1 统一文档格式（v2）</h3>
      <p>文档结构为 <code>{"version":2,"sections":[{"id","settings","style","responsive","when","columns":[{"id","width","blocks":[...]}]}]}</code>；16 种组件沿用原有类型。结构节点：</p>
      <ul>
        <li><code>container</code>：可嵌套容器（最大深度 3），settings 支持 direction / gap / align / justify / wrap / max_width；</li>
        <li><code>template_ref</code>：<code>{"type":"template_ref","template_id":"etpl_..."}</code> 引用模板库模板，内联渲染并带循环/深度保护；</li>
        <li><code>loop</code>：<code>{"type":"loop","settings":{"collection":"posts","limit":10,"offset":0,"order":"recent"}}</code> 按集合循环渲染子节点，支持 empty_blocks 空态。</li>
      </ul>
      <p>节点样式白名单：bg / color / font_size / font_family / line_height / padding / margin / radius / max_width / align；响应式覆盖写入 <code>responsive.tablet</code>（≤1024px）与 <code>responsive.mobile</code>（≤640px），输出受控媒体查询 CSS。旧 page_designs 文档与 entries._blocks 扁平数组自动兼容，无需数据迁移。</p>

      <h3>13.2 模板库与主题模板</h3>
      <ul>
        <li><b>模板库</b>（kind=library）：page / section / container / widget 类型可复用模板；选中画布节点或整文档「存为模板」，插入时默认创建 template_ref 链接，也可「分离展开」复制节点并重映射 ID。</li>
        <li><b>主题模板</b>（kind=theme）：header / footer / single / archive / page / 404 部件模板；显示条件 conditions 支持 targets（front/page/post/archive/404）、collections、entries、languages 与 when（内联条件或 soul:xxx 受众条件组）。解析按 priority 小者先 → 条件精确度 → updated_at 新者先 → id 确定性选出；未命中回退旧渲染。</li>
        <li><b>全局样式令牌</b>：站点设置 <code>design.tokens</code> 覆盖全局令牌，页面/模板文档 <code>settings.tokens</code> 覆盖单文档；与站点主题的 12 个既有令牌兼容并增量扩展 space、heading_font_size、small_font_size、shadow。</li>
        <li><b>修订</b>：模板、整页设计、条目块保存都会写入 <code>element_revisions</code> 快照（每目标保留最近 20 条），可在编辑器历史抽屉查看并恢复。</li>
      </ul>

      <h3>13.3 动态绑定与 loop</h3>
      <p>组件 <code>bindings</code> 按字段 key 绑定动态数据源：<code>entry_field</code>（当前条目/循环项字段）、<code>site_field</code>（name/slug/locale/id/url）、<code>term_field</code>（归档分类/标签）、<code>token</code>（全局/文档令牌）、<code>template_tag</code>（复用 [[标签]] 表达式）。缺失/空值/非法来源回退组件 data 字面值，结果按字段类型净化。节点级 <code>when</code> 条件覆盖 section/column/container/template_ref/loop/组件，复用条件匹配并拒绝机器判定字段。</p>

      <h3>13.4 导入导出（anglersites.elementor/v1）</h3>
      <p>JSON 格式包含 <code>format</code>、<code>version</code>、<code>exported_at</code>、<code>templates[]</code>、<code>page_designs[]</code>；不包含站点密钥/令牌等敏感数据，媒体引用保留 <code>/media/{id}</code>。导入限制 ≤2MB，先整体校验再在单事务写入，失败整批回滚；<code>copy</code> 生成新 ID 并重映射 template_ref，<code>overwrite</code> 按同 ID 更新并校验 rev。入口：模板库/主题模板列表的「导入 / 导出」页。</p>

      <h3>13.5 MCP 工具</h3>
      <p>MCP 新增工具：<code>element_template_list</code>、<code>element_template_get</code>、<code>element_template_create</code>、<code>element_template_update</code>、<code>element_template_delete</code>、<code>element_template_duplicate</code>、<code>element_template_export</code>、<code>element_template_import</code>、<code>page_design_list</code>、<code>page_design_get</code>、<code>page_design_save</code>、<code>page_design_delete</code>、<code>entry_blocks_get</code>、<code>entry_blocks_save</code>。具体参数见 <a href="/skills.md" target="_blank" rel="noopener">/skills.md</a> 与 <code>tools/list</code>。</p>
    </section>

  </div>
</div>

<div class="muted" style="margin-top:var(--s3);font-size:12.5px">
  本文档随系统版本更新。对象存储相关配置属于服务端实例级设置，如需变更 .env 请由运维操作；租户侧可在此页面确认当前生效的存储模式。
</div>
