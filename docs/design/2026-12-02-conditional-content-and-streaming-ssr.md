---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_36246e67ee4611f1961f525400f8a581
    ReservedCode1: 3gHZlZnAm2X1yoLzo6qqGhgX3RsjzAOwV9ENzJU8FUAqMnw7ZXcjVt/bnwss57/kZB5+1a5pPFuNaVa6vgPrtIZ+l0t9zutPZYgSA3JWwntZICtnkid6tNEmr4B1y5puqYNsjgqx8/mu+Wb2uNTEgS/h98hmYhuOfg0k0FnYbLBqfcIsO3ta1q9ZQHk=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_36246e67ee4611f1961f525400f8a581
    ReservedCode2: 3gHZlZnAm2X1yoLzo6qqGhgX3RsjzAOwV9ENzJU8FUAqMnw7ZXcjVt/bnwss57/kZB5+1a5pPFuNaVa6vgPrtIZ+l0t9zutPZYgSA3JWwntZICtnkid6tNEmr4B1y5puqYNsjgqx8/mu+Wb2uNTEgS/h98hmYhuOfg0k0FnYbLBqfcIsO3ta1q9ZQHk=
---

# 渔夫建站 / AnglerSites：按条件显示不同内容 —— 方案与分析

> 状态：设计分析稿（未实施，待确认）
> 日期：2026-12-02
> 输入：《APK落地页下载按钮机制分析.md》（附件）、现有 `output/anglersites` 代码现状
> 结论关键词：条件变体（Variant）优先，Streaming SSR 暂不引入

---

## 0. 结论先行

| 问题 | 结论 |
|---|---|
| 「内容资源」能否按附件那套方式展示？ | **能，且 v2 已把身份/地区判定纳入范围**。附件里 60% 是常规内容路由（后台配置、设备、语言地区、来源归因、时间配额），直接落地；剩余部分的"地区差异化"是**法律合规义务**，本方案做到**州/省级细分 + 四种策略 + 451 状态码 + 年龄门**（超出附件水平）；按 UA 分流作为 SEO/防护能力提供，但不作为合规手段（技术上限见 §5.5.2）。 |
| 限制性内容（美国大麻、荷兰成人）怎么支持？ | **核心答案是 geo-fencing + 年龄门 + 部署模式隔离，不是 cloaking**。真正保护平台的做法是：SaaS 共享层只开 `general`，限制性内容强制走"租户自带域名"或"独立部署"，从架构上让责任主体分开（§5.4）。 |
| 要不要用 Streaming SSR 实现内容加载？ | **现阶段不做全站 Streaming SSR**。当前站点单页模板 4KB、数据在本地 SQLite、查询毫秒级，TTFB 已经是几十毫秒，流式带来的收益远小于代价（CDN 缓冲、gzip 缓冲、错误后置、SEO 无收益）。真正的需求是「按条件选不同内容」，这是**内容模型问题，不是传输层问题**。 |
| 「经常需要根据情况显示不同内容」该怎么做？ | 建一套 **内容变体（Content Variant）+ 条件表达式引擎**，在现有 SSR 渲染链路里加一层 resolve。区块级变体优先（同一页面里 hero / CTA / 价格表各自按条件切换），比整页条件更实用、缓存更可控。 |
| 什么时候才值得上流式？ | 只有两种情况：① 页面里有**慢外部数据源**（第三方 API、远程图片处理、AI 生成）；② 超长列表（千级以上）。即便那时，也优先做"局部异步补齐"，而不是整页 chunked。 |

---

## 1. 需求拆解：「按情况显示不同内容」其实是三件不同的事

很多方案一上来就聊 SSR / 边缘计算，是因为把三个层次混成了一个。拆开后选型立刻清晰：

| 层次 | 语义 | 典型例子 | 技术落点 |
|---|---|---|---|
| **L1 条件路由** | 不同 URL → 不同页面 | `/es/` 西语站、`/app/android` | 现有 `collections.url_pattern` 扩展即可 |
| **L2 内容变体** | **同一 URL，服务端按条件选不同内容/区块** | Android 访客看到 APK 按钮，iOS 看到 App Store 按钮；西班牙 IP 看到欧元价 | 新增 Variant 模型 + 渲染期 resolve（**核心**） |
| **L3 客户端占位** | 先出骨架，前端再拉局部内容 | 首页统计条、推荐位、评论 | 局部 `fetch` + 缓存友好 |

**「网站经常需要根据情况显示不同内容」落在 L2。** L3 只在数据慢的时候补，L1 是 SEO 与多语言的事。

---

## 2. 现状盘点（事实，不是假设）

| 项 | 现状 |
|---|---|
| 入口 | `public/index.php` → 按 Host 定位站点 → `PublicSite::render()` |
| 路由 | `PublicSite::build()` 里正则匹配 `/post/{slug}`、`/p/{slug}`、首页 `Home::get()`、页面集合 slug、以及集合自定义 `url_pattern`（支持 `{slug}`） |
| 渲染 | `Views::render('site', ...)` 用 `ob_start` **一次性拼完整 HTML** → `Res::html()` 一次输出。无 flush、无 chunked |
| 内容模型 | `collections`（posts/pages + `url_pattern`）+ `fields`（字段结构，`options_json`）+ `entries`（`data_json` / `draft_json` / `rev` / `locale` / `status`） |
| 样式 | `Templates` 主题 tokens → 内联 `<style id="theme-css">`；静态资源走 `Str::asset()` 带 `filemtime` 版本号 |
| 缓存 | 应用层无页面缓存；线上有 Cloudflare（曾因长缓存踩坑，已用 `?v=` 版本号解决） |
| 发布 | Jenkins `sites_elstella_net` → `/www/wwwroot/sites.elstella.net/app` |
| 事实约束 | `entries.locale` 字段**已存在**但前台未真正参与分流 —— 这是现成的多语言/变体锚点 |

关键判断：**渲染链路已经是"决策在服务端、输出整串 HTML"的结构，加一层条件 resolve 是低侵入改造**；改成流式则是把它推倒重排，收益不匹配。

---

## 3. 方案 A（推荐）：内容资源 + 条件变体

### 3.1 数据模型

新增一张表，不污染 `entries`（保留"一个条目一份正文 + 草稿 + 修订"的语义）：

```sql
CREATE TABLE variants (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  entry_id      TEXT,              -- NULL = 站点级/集合级变体
  collection_id TEXT,
  target        TEXT NOT NULL,     -- 'entry' | 'block' | 'field'
  target_ref    TEXT,              -- target=block 时为 block id；target=field 时为字段 slug
  name          TEXT NOT NULL,     -- 后台可读名，如 "Android 下载按钮"
  priority      INTEGER DEFAULT 100, -- 大者优先，同优先按 created_at
  status        TEXT DEFAULT 'draft',-- draft | active | paused
  is_fallback   INTEGER DEFAULT 0,   -- 兜底变体，条件不命中时用
  conditions_json TEXT NOT NULL,     -- 条件表达式（见 3.2）
  payload_json  TEXT NOT NULL,       -- 覆盖内容：{ "body": [...blocks] } 或 { "text": "..." }
  hit_count     INTEGER DEFAULT 0,
  created_at    TEXT, updated_at TEXT
);
CREATE INDEX idx_variants_site_entry ON variants(site_id, entry_id, status);
```

为什么独立表而不是塞进 `entries.data_json`：
- 变体需要**单独启停**（`paused` 不用动正文）；
- 需要**命中统计**（`hit_count`），JSON 里放统计会频繁重写整条 entry；
- 后台编辑粒度不同：正文编辑器 vs 变体规则编辑器。

`payload_json` 复用现有块结构（`Render::portableToHtml` 已能吃），所以变体内容天然支持块编辑/富文本，**不需要新造编辑器内核**。

### 3.2 条件表达式（DSL）

单层 `all`（AND）+ 数组元素 OR，够 95% 场景，不做嵌套布尔树（避免后台 UI 变成逻辑炸弹）：

```json
{
  "all": [
    { "field": "device",      "op": "in", "value": ["mobile", "tablet"] },
    { "field": "os",          "op": "eq", "value": "android" },
    { "field": "country",     "op": "in", "value": ["ES", "MX", "AR"] },
    { "field": "language",    "op": "startsWith", "value": "es" },
    { "field": "referrer_host", "op": "eq", "value": "facebook.com" },
    { "field": "utm_source",  "op": "eq", "value": "fb" },
    { "field": "query.app",   "op": "eq", "value": "1" },
    { "field": "time",        "op": "between", "value": ["2026-12-01T00:00", "2026-12-31T23:59"] },
    { "field": "bucket",      "op": "in", "value": ["A"] }
  ]
}
```

- `op` 白名单：`eq / ne / in / notIn / contains / startsWith / exists / between / inCidr`
- **字段白名单**（不在白名单一律拒绝保存，防止后台被当成表达式注入面）：  
  `device, os, os_version, browser, language, country, region, city, referrer_host, utm_source, utm_medium, utm_campaign, query.*, time, day_of_week, bucket, is_new_visitor, entry_tag`
- `region` / `city` 在 v2 中升为主要字段（GeoIP 精确到州/省，见 §5.2），不再只是国家级的补充
- **2026-12-03 修订**：`is_bot` 已从上述白名单移除。机器判定改为"只读观测"，写入 `response_events` 的 `bot_kind / bot_score / bot_reason / bot_platform`，用于统计剔除与流量排查；`Conditions::MACHINE_FIELDS` 显式拒绝这批字段作为条件，避免出现"给爬虫一套、给真人一套"的 cloaking 能力
- **明确不提供**：`user_agent_raw`、`is_reviewer`、`is_auditor` 等指向"识别审核方"的字段（命名本身就是教唆，见 §5.1 能力 C 与 §5.5.2）

### 3.3 请求上下文采集 `Context`

新增 `app/Context.php`，一次请求只算一次，纯函数、可缓存：

```php
Context::fromRequest(): array
  - country：Cloudflare CF-IPCountry（快，但只到国家级）
  - region / city：Geo::locate()（GeoLite2 City，本地 mmdb，见 §5.2.1）
  - is_bot：`Bot::detect()` 三层判定（UA 声明 → 反向 DNS / 官方网段自证 → 行为信号），输出档位 `human / verified_bot / search_bot / preview_bot / declared_bot / suspect_bot`；仅采集落库，不进条件字段白名单
  - UA 轻解析：device（mobile/tablet/desktop）、os、browser
  - Accept-Language 取首选 tag
  - query / referrer（只取 host）/ utm_*
  - server time（用站点时区）
  - bucket：cookie `ab_bucket` 不存在则按 1/1000 哈希分配并 Set-Cookie（SameSite=Lax）
```

> 注意 1：`CF-IPCountry` 在 Cloudflare 免费版就有；若某环境不经 CF，则 `country` 条件自动降级为"不匹配"，要有兜底，不能 500。
> 注意 2（v2）：`region` / `city` 必须来自本地 mmdb，**不要**在请求路径上调用第三方 Geo API（一次外网往返 = 把 TTFB 从 30ms 拉到 150ms+，且对方挂了全站 451）。mmdb 缺失时降级为"region/city 条件不匹配"，并在后台醒目告警——这会导致白名单州的合法流量被挡，属于**宁可错挡也不放行**的方向，可接受但要让人知道。

### 3.4 渲染期 resolve（改造点，逐文件）

| 文件 | 改动 |
|---|---|
| `app/Context.php` | **新增**，上下文采集 |
| `app/Conditions.php` | **新增**，`matches(array $conds, array $ctx): bool` + 保存期校验 |
| `app/Variants.php` | **新增**，`forEntry($siteId,$entryId,$ctx)` / `forBlock(...)` / `resolve()`（按 priority 降序，首个命中返回，否则 fallback，再否则返回 null = 用原内容） |
| `app/Controllers/PublicSite.php` | `build()` 里采集 `$ctx` 并透传给视图；`$view` 判定逻辑不动 |
| `views/site.php` | `Render::portableToHtml($entry['data']['body'])` 改为 `Render::entryBody($entry, $ctx)`，内部先做变体覆盖再渲染 |
| `app/Render.php` | 新增 `renderBlocks($blocks, $ctx)`：遇到 `block.type === 'variant-slot'` 时查该 slot 的变体 |
| `app/Controllers/Admin.php` + `views/pages/variant_*.php` | 后台变体列表 / 编辑（复用 `field_editor` 与 `block_editor` 的交互范式） |
| `migrations/003_variants.sql` | 建表 |

**核心 resolve 语义（写进文档，防歧义）：**
1. 变体只在 `status='active'` 且条件全部命中时生效；
2. 多个命中 → `priority` 最大者；并列 → `created_at` 最早者（保证幂等，不随机）；
3. 全部不命中 → 用 `is_fallback=1` 的变体；再没有 → **原条目内容**（永远有兜底，绝不出现空白页）；
4. 每个响应只 resolve 一次，结果写进 debug 头 `X-Variant: v_123|fallback|none`（线上可关），便于排查和统计。

### 3.5 后台编辑与预览（决定这套东西能不能真被用起来）

- 变体编辑器 = 名字 + 条件构建器（下拉选字段/运算符/值，多行 AND）+ 内容块编辑 + 优先级 + 启停；
- **预览沙箱**：任意页面 URL 加 `?__ctx=device=mobile&country=ES&utm_source=fb` 强制上下文（仅登录后台可见，线上对匿名用户忽略），用来验证"这种访客看到什么"；
- 一个"条件体检"面板：列出该页面所有变体 + 当前预览上下文下命中哪一个 + 未命中的原因（哪一条条件断了）。这个面板成本不高，但能让运营自己排错，省掉大量沟通。

### 3.6 缓存策略（条件化最大的坑，必须先设计）

条件化 = 缓存键分裂。三层处理：

1. **应用层**：页面缓存键 = `hash(site_id + path + lang + country + deviceClass + bucket)`；维度最多 4 个，禁止把 `utm_*` 加入缓存键（加入会让缓存命中率归零）——**utm 只做落地页内的一等条件，不参与页面级缓存**。实现方式：带 utm 的请求走 `Cache-Control: private, max-age=0`（这类是广告落地页，回源成本可接受），无 utm 的主流量走边缘缓存。
2. **Cloudflare**：对主流量页面设置 `Vary` 感知（CF 不原生支持 `Vary: User-Agent`，用 **Cache Rules + 自定义 Cache Key**：包含 `CF-IPCountry`、`Accept-Language`、device class 由 Worker 或 Transform Rule 归一化成一个 header）。若不想上 Worker，就用短 TTL（60–300s）+ `stale-while-revalidate`。
3. **静态资源**：继续用 `Str::asset()` 的 `filemtime` 版本号（已有，别动）。

> 明确取舍：**变体维度越多，边缘命中率越低**。产品上限制"每个站点最多 N 个变体、条件字段最多 4 个"，比技术上做花活更有效。

### 3.7 SEO 与隐私

- 不同变体差异大时，在 `<head>` 输出 `rel=canonical` 指向主版本；`locale` 不同则输出 `hreflang`；
- 条件涉及地区/设备 → 隐私政策里必须写明"用于适配内容与语言"，并保留 opt-out（`?__ctx=reset` 清 cookie）；
- 统计口径：`hit_count` 只做聚合计数，不落 IP / 不落完整 UA。

---

## 4. 方案 B：Streaming SSR 分析（结论：暂不引入）

### 4.1 技术上要改什么

现有：`ob_start()` → `include view` → `ob_get_clean()` → `Res::html()` 一次写回。  
流式需要：`Res::streamStart()`（先发 headers + `Transfer-Encoding: chunked`）→ 分段 `ob_flush()+flush()` → 每段独立 `<head>/<body>` 一定先出。

改动面不大（半个渲染层），但**配套的坑全在渲染层之外**。

### 4.2 硬阻塞（按严重度排序）

| # | 阻塞点 | 影响 |
|---|---|---|
| 1 | **Cloudflare 会缓冲 chunked 响应**（除非开 Argo/关掉相关优化），国内 CDN 同理 | 首字节优势被吃掉，等于白做 |
| 2 | **nginx `gzip on` 会缓冲整个响应**再压缩；PHP-FPM `fastcgi_buffering` 默认开；`output_buffering` 默认 4096 | 三处都要关，关 gzip 直接损失传输体积（比 TTFB 收益大得多） |
| 3 | **状态码后置不可逆**：一旦 flush 出 `<head>`，后面出错无法改 500，只能在页面里塞错误提示 | 错误处理复杂度上升，可用性下降 |
| 4 | **SEO 零收益**：爬虫拿完整 HTML，流式对收录无影响 | 无收益项 |
| 5 | **缓存变难**：分段输出无法整页缓存 | 与 §3.6 策略冲突 |
| 6 | **当前页面体量太小**：模板 4KB、SQLite 本地查询毫秒级 | 收益≈0 |

### 4.3 真实收益场景（判断标准）

只有当满足任一条时才值得：

- 页面里存在 **>300ms 的外部阻塞调用**（第三方 API、对象存储图片处理、AI 生成摘要）；
- 列表单页渲染 **>1000 条**且渲染本身耗时可测（CPU 不是 IO）；
- 需要"边生成边给用户看"的产品体验（如 AI 写作流式输出——这个场景反而是必需的）。

结论：**当前渔夫建站一个都不满足**。当出现慢区块时，优先用 §5 的局部异步，而不是整页流式。

### 4.4 如果将来一定要做，最小代价形态

不做"整页流式"，做**骨架 + 分区**：

1. 首屏 shell（head + header + 主内容）同步输出并 `flush()`；
2. 慢区块（推荐位、统计、评论）输出占位 `<div data-slot="related">` 附 `hx-get` / `fetch`；
3. 服务端提供 `?partial=related` 只渲染该区块的接口。

> 这条路 `Admin::wantsPartial()` 已经有"片段渲染"的先例（上一轮 entry-edit-page 就实现了 `X-Partial` / `partial=1`），复用它比新造流式管道省 80% 成本。

---

## 5. 合规定向内容分发（geo-fencing / 年龄门 / 内容分级）

> **本节 v2 修订说明**：v1 把"身份判定 + cloaking"整块划为禁区，这个结论过粗。重新拆分后，附件里那一堆"身份与地区"逻辑，实际混合了三件性质完全不同的事，工程上必须分开对待。

### 5.1 把三件事拆开

| # | 能力 | 性质 | v2 结论 |
|---|---|---|---|
| A | **合规定向**：按国家/州/城市决定"是否展示、如何展示、是否要过年龄门" | 这是**法律合规义务本身**，不是规避手段。荷兰的成人内容若向中国大陆无差别投放，才是违法 | ✅ **必须做，且做深**（本方案重点） |
| B | **按 UA 分流**：爬虫/预渲染/监控看到结构不同，用于 SEO 与防护 | 中性技术能力，业界标配（Prerender、Cloudflare Bot Management） | ✅ 做，但**用途受控**（见 5.5） |
| C | **按身份藏真东西**：审核看 A、真人看 B，用 UA 特征让审核抓不到真实内容 | 对抗性行为，且**技术上基本无效**（见 5.5.2） | ⚠️ 能力可留（技术上它就是"UA 条件"），但产品定位为"SEO/防护工具"，不提供"审核模式"开关，不给预设、不给文档、不给模板 |

这个拆分对老板的诉求是有利的：**老板举的两个例子（美国大麻、荷兰色情）真正需要的是 A，不是 C**。A 做扎实，这类客户才留得住；C 做再多，客户该被 Google Ads 封还是会被封。

### 5.2 地理限制（geo-fencing）—— 这是刚需，必须做深

现有地形判断只有 `CF-IPCountry`（国家级），对本场景**完全不够**：美国大麻的合法性是**州级**的（CO/WA/CA 合法，ID/UT 全面禁止），国家级判定等于什么都没判。

#### 5.2.1 数据源选型

| 方案 | 粒度 | 成本 | 结论 |
|---|---|---|---|
| Cloudflare `CF-IPCountry` | 国家 | 免费，零成本 | 保留作为**兜底第 2 级** |
| **MaxMind GeoLite2 City** | 国家/省州/城市/经纬度 | 免费（需注册取 license key，许可要求每月更新） | ✅ **主选**，`mmdb` 本地查询，单次 <1ms，无网络依赖 |
| MaxMind GeoIP2 City（商业版） | 同上级 + 更准 | 按量付费 | 商用规模化后升级 |
| IP2Location LITE | 国家/省/城市 | 免费 | 备选（亚洲覆盖略优于 GeoLite） |

PHP 接入：`composer require geoip2/geoip2`，用 `Reader` 直接读 mmdb；**不要**每次请求调 API（延迟 + 可用性风险）。

```php
// app/Support/Geo.php
final class Geo
{
    private static ?\GeoIp2\Database\Reader $reader = null;

    public static function locate(?string $ip): array
    {
        // 1) 私有/回环 IP 直接放弃地理判定
        if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return ['country' => null, 'region' => null, 'city' => null, 'source' => 'none'];
        }
        // 2) CDN 头（快，但只到国家级）
        $cf = $_SERVER['HTTP_CF_IPCOUNTRY'] ?? null;
        // 3) 本地 mmdb（精确到省市）
        try {
            self::$reader ??= new \GeoIp2\Database\Reader(base_path('storage/geo/GeoLite2-City.mmdb'));
            $r = self::$reader->city($ip);
            return [
                'country' => $r->country->isoCode,          // 'US'
                'region'  => $r->mostSpecificSubdivision->isoCode, // 'CA'
                'city'    => $r->city->name,
                'source'  => 'geolite2',
            ];
        } catch (\Throwable $e) {
            return ['country' => $cf, 'region' => null, 'city' => null, 'source' => 'cf_fallback'];
        }
    }
}
```

#### 5.2.2 数据模型：独立的 `geo_rules` 表，不塞进条件表达式

关键判断：**合规规则不能写成可自由编辑的表达式**，必须结构化，因为要能审计、能被非技术人员核对、能在法务质询时导出。

```sql
CREATE TABLE geo_rules (
  id            INTEGER PRIMARY KEY,
  site_id       INTEGER NOT NULL,
  entry_id      INTEGER NULL,          -- NULL = 站点级默认策略
  rating        TEXT NOT NULL,         -- adult | cannabis | gambling | general
  country       TEXT NOT NULL,         -- ISO-3166-1 alpha-2
  region        TEXT NULL,             -- ISO-3166-2 细分（US-CA / CA-ON），NULL = 全国
  policy        TEXT NOT NULL,         -- allow | block | age_gate | notice
  notice_html   TEXT NULL,             -- policy=notice 时展示的声明页内容
  legal_note    TEXT NULL,             -- 法务依据备注，如「CA Business & Professions Code §26140」
  updated_by    INTEGER NOT NULL,
  updated_at    TEXT NOT NULL
);
CREATE UNIQUE INDEX ux_geo_rules ON geo_rules(site_id, entry_id, country, IFNULL(region,''), rating);
```

四种 policy 的语义：

- `allow` —— 正常渲染真实内容；
- `block` —— 返回 **451 Unavailable For Legal Reasons**（不是 404！451 是合规分发的正确状态码，Google 认可且不会惩罚站点质量）；
- `age_gate` —— 渲染年龄门，通过后放行；
- `notice` —— 展示法定声明页（常见于"本内容不向 XX 地区居民提供" + 退出链接），页面可见、可索引，**正是"我没有偷偷分发"的证据**。

#### 5.2.3 判定顺序（不可调换）

```
1. 命中 entry 级 geo_rules？
2. 否则命中 site 级 geo_rules？
3. 否则按 rating 的默认矩阵（见下表）
4. 若 country 判定为 null（IP 查不到/私有网段/Tor 出口）
   → 按 rating 的最严格策略处理（adult/cannabis/gambling 一律 block 或 age_gate）
```

**第 4 条是这类站点的合规底线**：查不到位置时放行，等于对全球开放。GeoIP 天然有 2~5% 查不到率，这段必须保守。

评级默认矩阵（可被租户在允许范围内覆盖）：

| rating | 默认 | 说明 |
|---|---|---|
| `general` | 全球 allow | 常规内容 |
| `adult` | 白名单制：仅租户勾选的国家/州 allow，其余 age_gate + notice | 荷兰、德国、美国部分州可 allow |
| `cannabis` | 州级白名单（US 仅 CO/WA/CA/OR/NV/AZ/NY 等已立法州），其余 block | **必须州级**，国家级判定无意义 |
| `gambling` | 白名单制 | 各地牌照差异极大，默认全 block |

### 5.3 年龄门（age gate）

合规要求的是"**合理努力**确认年龄"，不是一个"我已满 18"的勾选框（英国 OSA、美国部分州、德国 JMStV 都认为单一声明不足）。

做成三层可插拔，由 `rating` 与目标地区决定用哪层：

| 层级 | 手段 | 适用 | 实现 |
|---|---|---|---|
| L1 声明式 | "我已满法定年龄" + 出生日期输入（不存） | 要求较低的地区 | 纯前端 + 服务端校验日期算术，cookie 记 30 天 |
| L2 卡片验证 | $0 预授权信用卡验龄（行业通用做法） | 美国多数州、成人内容主流 | 接 Stripe/Adyen，**不落卡号**，只存 `verified_at` |
| L3 证件验证 | Yoti / Jumio / Veratad 等年龄验证服务 | 强制实名验龄的辖区 | 第三方托管，本站只收回调布尔值 |

工程要点：

- 抽象接口 `AgeVerifier::verify(Context $ctx): bool`，默认实现 L1，L2/L3 走 provider 配置；
- **绝不存储**身份证件、出生日期原文、卡号；只存 `sessions.age_verified = 1` + `verified_at` + 验证方式枚举；
- 门未通过时**不渲染真实内容**（不能"内容在 HTML 里、只用 CSS 盖住"，这是最常见的翻车点）；
- 通过后写签名 cookie（HMAC + 站点密钥 + 30 天过期），避免每次请求重验。

### 5.4 内容分级 + 部署模式：这才是"开发者无关"的正确实现方式

老板说的"用户自己部署、与开发者无关"，方向对，但**在当前的 SaaS 共享形态下这句话不成立**：

- 渔夫建站是**多租户 SaaS**：同一批 IP、同一个域名后缀体系、同一个云账号/备案主体、同一个支付账户；
- 广告平台（Google/Meta）、支付通道（Stripe/PayPal）、域名注册商在追责时看的是**服务提供方**，不是"哪个租户点了什么按钮"；
- 已有大量先例：cloaking 类工具/SaaS 被判"提供规避手段"，处罚是**域名级封禁 + 广告账户永久关停 + 支付通道冻结**，且往往连坐同主体其他域名。

所以要让这句话真正成立，必须做**架构上的责任隔离**，不是靠一句免责声明：

| 模式 | 形态 | 允许的 rating | 责任主体 |
|---|---|---|---|
| **SaaS 共享** | 现有形态，`*.elstella.net` 子域或平台托管域名 | 仅 `general` | 平台 |
| **租户自带域名 + 独立 CDN 账户** | CNAME 到租户自己的 Cloudflare 账户，平台只出软件 | 可开 `adult`/`cannabis`（需签补充协议） | 租户为主，平台为软件提供方 |
| **独立部署（私有化）** | 租户自己的服务器 + 自己的域名 + 自己的法律实体，平台只发 License | 全开 | 租户完全自负 |

**这是本方案最核心的一条建议**：老板举的两类客户（大麻、成人），正确做法不是"在共享平台上给他们开个 cloaking 开关"，而是**引导他们走第 2/3 种模式**。理由很实际——

- 这类客户本身就必须有独立域名（共享子域被 Google 判为低质站群的先例极多）；
- 一旦出事，平台不被连坐，生意能继续做；
- 反而**能卖出更高客单价**（License / 私有化部署比 SaaS 订阅值钱），商业上更划算。

技术护栏（硬编码，不是靠自觉）：

```php
// 创建/切换站点评级时的强制校验
if ($site->rating !== 'general' && config('app.deployment_mode') === 'saas_shared') {
    throw new ValidationException(
        '该内容分级仅支持自带域名或独立部署模式，请联系商务开通。'
    );
}
```

配 `deployment_mode` 环境变量三档：`saas_shared` / `tenant_domain` / `self_hosted`。一份代码，三种售卖形态。

### 5.5 bot 识别：能做，但要说清它救不了什么

#### 5.5.1 正当用途（做）

| 用途 | 说明 |
|---|---|
| SEO 预渲染 | 给无 JS 爬虫输出完整 HTML（其实渔夫建站是 SSR，本来就不需要） |
| 正确状态码 | 给爬虫返回准确的 200/404/410/451，避免软 404 拖累收录 |
| 恶意爬虫限流 | 采集器、扫描器按 UA/IP 限速 |
| 统计去噪 | 埋点数据剔除 bot |

技术实现（正向验证，别只做 UA 正则）：

```php
// 1) UA 粗筛 → 2) 反向 DNS 验证归属 → 3) forward-confirm 确认
// Googlebot 官方验证法：gethostbyaddr($ip) 得到 *.googlebot.com
// → 再 gethostbyname(该域名) 必须回到原 IP
```

只做 UA 正则等于没有识别——UA 是可以随便改的字符串。

#### 5.5.2 局限（必须让老板知道，这关系到真金白银）

| 问题 | 现实 |
|---|---|
| UA 可伪造 | 换个 UA 字符串 30 秒的事 |
| Googlebot 会渲染 JS | 现代爬虫执行 JS，只靠"给爬虫一块空 div"过不了 |
| 人工审核走真实浏览器 | Meta/Google 的审核员用普通 Chrome、住宅 IP、正常时区，与真人**无法区分** |
| 多维度识别 | 平台侧会核对 UA/ASN/时区/语言/字体指纹/canvas 一致性，单维度伪装极易被标红 |
| **处罚升级** | 关键点：一旦被判定 cloaking，性质从"内容违规"（可申诉、可整改）升级为"**故意规避审核**"，通常是**不可逆封禁**。老实做地区限制反而能保留申诉通道 |

**一句话结论**：UA 分流是防护与 SEO 工具，不是合规工具。真合规靠 5.2 的地理限制 + 5.3 的年龄门 + 5.4 的部署隔离，这三样才是能拿出来给平台/法务看的东西。

所以产品的定位就清楚了：**给能力、不给预设**。`is_bot` 现在连条件字段都不是了——它只落进 `response_events` 供统计剔除与流量排查，后台只显示"谁在抓、抓了多少"，不出现"审核模式""隐藏真实内容"这类命名与模板，也不提供按机器身份切换内容的路径。

### 5.6 审计与可证明性（低成本、高价值）

这类站点最需要的是"**能证明我做了合理努力**"的证据链。监管/广告平台质询时，一份 90 天的决策日志比任何免责声明都有用。

```sql
CREATE TABLE compliance_log (
  id          INTEGER PRIMARY KEY,
  ts          TEXT NOT NULL,           -- ISO8601
  site_id     INTEGER NOT NULL,
  path        TEXT NOT NULL,
  ip_hash     TEXT,                    -- HMAC-SHA256(ip, site_salt)，不存明文 IP
  country     TEXT, region TEXT, city TEXT,
  rating      TEXT NOT NULL,
  decision    TEXT NOT NULL,           -- allow | block_451 | age_gate_shown | age_gate_pass | notice
  rule_id     INTEGER,                 -- 命中的 geo_rules.id，可追溯
  ua_class    TEXT                     -- human | search_bot | other_bot（只用于统计）
);
```

要点：

- IP 只存**加盐哈希**（GDPR 友好，且能反查同一访客的重复决策）；
- 保留 90 天，按天分区/归档，SQLite 下按月分表 `compliance_log_202612`；
- 后台给租户一个"合规报表"页：按国家/地区的拦截量、年龄门通过率、451 次数 —— 这本身是一个**付费卖点**，不是纯成本；
- 定期导出 PDF 存档，这才是"合理努力"的书面证据。

### 5.7 附件机制逐条对照（v2 更新）

| 附件机制 | v2 结论 | 说明 |
|---|---|---|
| 后台配置下发下载链接（含无配置时禁用态） | ✅ 直接做 | 等价于"字段 + 空值兜底变体"，`payload` 支持 `disabled` 态 |
| 设备 / 语言 分流 | ✅ 做（核心场景） | §3 的 L2 变体，「Android→APK、iOS→App Store、PC→二维码」 |
| **地区分流** | ✅ **做深，超出附件水平** | 附件只到国家级；本方案做到**州/省级 + 结构化规则 + 四种 policy + 451 状态码** |
| 来源归因（utm / referrer / clickid 透传） | ✅ 做，但**不进页面缓存键** | 见 §3.6 |
| 时间与配额 | ✅ 做 | `time between` + 变体启停 |
| catch-all 回退 + 多语言模板 | ✅ 已有基础 | `url_pattern` + `entries.locale` |
| 点击埋点 / 302 中转 | ✅ 做 | 只做合规跳转（防 referrer 泄露 + 计数），不做隐藏分发 |
| **年龄门** | ✅ **新增，附件里没有** | 这类内容真正的合规缺口，比 cloaking 重要 10 倍 |
| **内容分级 + 部署模式隔离** | ✅ **新增，本方案核心** | 让"用户自己部署、开发者无责"这句话在架构上成立 |
| **审计日志 + 合规报表** | ✅ **新增** | 证据链，也是付费功能 |
| 访问者身份判定 / cloaking | ⚠️ 能力保留，定位为 SEO/防护工具 | 不做预设模板、不做"审核模式"命名、文档只述正当用途；实际效果有限，见 5.5.2 |

---

## 6. 三方案对比

| 维度 | A. 条件变体（推荐） | B. 整页 Streaming SSR | C. 客户端局部加载 |
|---|---|---|---|
| 解决"按情况显示不同内容" | ✅ 直接解决 | ❌ 不解决（流式与条件无关） | ⚠️ 只能解决局部 |
| 首屏 TTFB | 现状已足够（几十 ms） | 略好，但被 CDN/gzip 吃掉 | 主内容不受影响 |
| SEO | ✅ 完整 HTML | ✅ 完整 HTML（无额外收益） | ⚠️ 局部内容不入 HTML，需 SSR 兜底 |
| 缓存友好度 | ⚠️ 需设计缓存键（可控） | ❌ 基本放弃整页缓存 | ✅ 主页面可缓存 |
| 改动面 | 新增 3 个类 + 渲染钩子 + 后台 1 页 | 渲染层重构 + nginx/FPM/CDN 配置 + 错误处理重写 | 小 |
| 运维风险 | 低 | 中高（配置联动多，出错难回滚） | 低 |
| 估算工作量 | **4–6 人日**（含后台与预览） | 8–12 人日（含环境调试） | 2–3 人日 |

---

## 7. 分阶段落地建议（v2）

| 阶段 | 内容 | 出口标准 |
|---|---|---|
| **P0** 合规底座 | `ContentRating` 字段（site/entry）+ `deployment_mode` 三档 + 分级与部署模式硬校验 + `geo_rules` 表 + `Geo` 类 + 451/age_gate/notice 四种渲染分支 | 建站时选非 `general` 分级、在 `saas_shared` 模式被硬拦截；手工插一条 `cannabis + US-CA` 允许规则可验证放行、`US-UT` 返回 451 |
| **P1** 条件引擎内核 | `Context` / `Conditions` / `Variants` + `migrations/003` + 渲染钩子 | 用 CLI 脚本对固定上下文断言 resolve 结果；线上页面不变（无变体时 100% 回退原内容） |
| **P1.5** 年龄门 | `AgeVerifier` 接口 + L1 声明式 + 签名 cookie；L2/L3 预留 provider 槽位 | 未通过时 HTML 里不含任何真实内容（`grep` 断言）；30 天内不重复弹门 |
| **P2** 后台编辑 | 变体 CRUD + 条件构建器 + `?__ctx=` 预览沙箱 + 条件体检面板 + 合规规则编辑器（下拉选国家/州，不写表达式） | 运营可独立配置「Android/iOS 下载按钮」与地区策略，不找开发 |
| **P3** 缓存与观测 | 缓存键策略（含 `rating=general` 才可公开缓存）+ CF Cache Rules + `X-Variant` 调试头 + 命中统计页 + `compliance_log` + 合规报表页 | 主流量边缘命中率 >80%；合规报表可导出 PDF |
| **P4** 可选增强 | 集合级/站点级变体、`hreflang` 自动化、A/B 分桶报表、L2/L3 验龄接入 | 按真实需求触发，不预做 |

**执行顺序说明**：P0 必须在 P1 之前做——先有"哪些内容、在哪个部署模式下能得到什么策略"这个骨架，条件引擎才有地方挂载。若老板只想要最快见效，「Android 看 APK、iOS 看 App Store」这类常规变体仍是 P1 的 4–6 人日；P0 额外约 3–4 人日，但它决定了限制性内容这条业务线能不能碰。

**不建议做**：整页 Streaming SSR、边缘计算（CF Worker 里跑变体决策）——P3 之后再评估，当前属于过度设计。

---

## 8. 风险清单（v2）

| 风险 | 等级 | 缓解 |
|---|---|---|
| 缓存碎片化导致回源飙升 | 中 | 维度上限 4、条件字段不进缓存键（utm）、短 TTL + swr |
| 变体互相覆盖产生"玄学页面" | 中 | priority 明确 + 条件体检面板 + `X-Variant` 头 |
| 运营配错导致线上内容错乱 | 中 | 变体默认 `draft`，需显式 `active`；发布前预览必看 |
| **GeoIP 数据陈旧导致把合法州判成非法州** | **高** | mmdb 每月自动更新 + 更新失败告警 + 后台显示库的构建日期；判定为 null 时走最严格策略 |
| **非 general 分级内容出现在共享 SaaS 域名/主体下** | **高** | `deployment_mode` 硬校验（§5.4）+ 建站强制选分级 + 上线前扫描存量站点评级 |
| **广告/支付通道因租户站点被连带限制** | **高** | 限制性内容只走「自带域名」或「独立部署」，支付主体与平台分离；合同明确责任转移 |
| **年龄门做成"内容在 HTML 里只用 CSS 遮挡"** | **高** | 门未通过时服务端不渲染内容体（CI 加断言用例） |
| 采集设备/地区引发隐私争议 | 中 | IP 只存加盐哈希；隐私政策披露；合规日志 90 天自动清理 |
| 平台被判"提供规避手段" | **高** | 不给"审核模式"预设与模板；不主动宣传 UA 分流；保留决策日志作为合规证据 |
| SQLite 并发（含合规日志写入） | 中 | 变体读取只读加索引；`compliance_log` 按月分表 + 批量插入，别单条 UPDATE |

---

## 9. 一句话总结（v2）

**「按情况显示不同内容」不是传输层问题，是内容模型问题。**  
把条件变体做成内容资源的一等公民（表 + 条件 DSL + 渲染期 resolve + 后台可视化编辑），4–6 人日能拿到 90% 的实用价值；Streaming SSR 在当前这个"小页面 + 本地数据库 + CDN 在前"的架构里，投入产出比是负的，只在出现慢外部数据源或超长列表时，以"骨架 + 局部异步"的形态局部引入。

限制性内容（美国大麻、荷兰成人）这条业务线**能做，而且值得做**，但真正的抓手是**地理细分 + 年龄门 + 部署模式隔离 + 决策审计**这四件套，不是 cloaking。cloaking 是"藏起来",geo-fencing 是"合规地分开"——前者被抓到是不可逆封禁，后者是行业标准做法且能被审核方接受。老板要的"用户自己部署、开发者无责"，靠的不是免责声明，是 §5.4 那三档部署模式把责任主体真的切分开。

*（内容由AI生成，仅供参考）*
