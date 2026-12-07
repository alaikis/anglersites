# Impetus Spec Projection

- Change: ads-tracking
- Phase: design
- Mode: beta
- Context hash: 4d3155ae4bf3de91d8503b7d802ade90eeb40f759881af3340e1d3ef518eefc4

Generated-by: impetus-handoff.sh

OpenSpec delta specs remain canonical. This file is a deterministic full-text projection for lower-token Build handoff; regenerate it when source artifacts change.

## openspec/changes/ads-tracking/proposal.md

- Role: proposal
- Source: openspec/changes/ads-tracking/proposal.md
- Lines: 1-41
- SHA256: 38f140948e86d8af8e2ac19536c94e268a9766bc1f090e8fdfb3ba3fa202e218

```md
# Proposal: ads-tracking

## Problem

Mercari 下载着陆页要承接 Google Ads / Meta(Facebook) 广告投放，但当前 CMS：
- 无广告跟踪配置入口（Pixel ID / GA4 / Google Ads 转化 / CAPI 令牌无处可填）；
- 前台不加载任何广告跟踪脚本，也无法按**同意**门控（合规要求「未同意前不加载非必要跟踪」）；
- 无服务端事件转发（Meta Conversions API / GA4 Measurement Protocol），仅有客户端像素会因 iOS/广告拦截器丢单；
- 无与广告平台交互的通道（转化回传、事件去重）。

## Goals

把 Google Ads + Meta 广告投放与跟踪做成 CMS 一等能力（合规优先）：

1. **站点级广告配置**：Meta Pixel ID、Meta Conversions API 令牌、GA4 Measurement ID、Google Ads 转化 ID/标签、总开关、是否要求同意、CAPI 开关 —— 后台「广告投放」可填。
2. **同意门控加载**：默认要求同意；前台内置同意条，未同意**不加载**任何像素/gtag；同意后加载 Meta Pixel + gtag 并回放队列事件。
3. **客户端 + 服务端双通道**：客户端像素即时上报；服务端经 Meta Conversions API（CAPI）+ GA4 Measurement Protocol 转发，`event_id` 去重防重复计费。
4. **转化事件 API**：前台/落地页可调 `window.Ads.track(name, params)` 触发转化（如 app_download / purchase），并 POST 到第一方收集端点持久化 + 转发。

## Non-Goals

- 不做广告投放管理/竞价（只做跟踪与转化回传）。
- v1 服务端只接 Meta CAPI + GA4 MP；Google Ads 服务端转化上传（需 OAuth）留 v2，Google Ads 转化走客户端 gtag。
- 不引入第三方同意管理平台（CMP）；内置轻量同意条。

## Scope

- `migrations/019_ads_events.sql`：`ads_events` 表（事件持久化 + 转发状态）。
- `app/Ads.php`：配置读取、同意门控、事件持久化、Meta CAPI / GA4 MP 转发、用户数据哈希、事件去重。
- `app/Controllers/Admin.php` + `views/pages/settings.php`：广告投放配置区块 + settingsSave 白名单扩展。
- `views/site.php` + `views/_ads_head.php` + `views/_consent.php`：同意门控的像素/gtag 加载 + 同意条。
- `public/index.php`：`POST /ads/collect` 第一方收集端点。
- `bin/ads-forward.php`：失败重试转发（cron）。
- `tests/ads_test.php`：配置门控、同意门控、事件持久化、CAPI/GA4 载荷构造、event_id 去重、哈希归一。

## Success

- 后台填入 Meta Pixel ID + CAPI 令牌 + GA4 ID 后，前台同意后加载像素并上报 PageView；
- `Ads.track('app_download')` 同时触发客户端像素与第一方端点，服务端转发 Meta CAPI 且带相同 `event_id`（去重）；
- 未开启 `ads_tracking_enabled` 或未同意时不加载任何跟踪脚本；
- 构建 `php -l` + `scripts/verify.sh 8100` 通过。
```

## openspec/changes/ads-tracking/design.md

- Role: open-design-notes
- Source: openspec/changes/ads-tracking/design.md
- Lines: 1-44
- SHA256: 3cd120861cfe16464ae868aa0ead69a1a73b08eda5cb9114fd3e561bf70a1d47

```md
# Design: ads-tracking（技术设计）

## 意图
把 Google Ads + Meta 广告投放与跟踪整合进 CMS，合规优先（未同意不加载跟踪），并打通与广告平台的互动（客户端像素 + 服务端 CAPI/MP 转化回传 + event_id 去重）。

## 关键决策

**D1 配置存站点设置**（复用 Settings KV）：新增键
- `ads_tracking_enabled`(flag，总开关，默认关)
- `ads_require_consent`(flag，默认开——未同意不加载)
- `ads_meta_pixel_id`、`ads_meta_capi_token`(敏感)、`ads_meta_capi_enabled`(flag)、`ads_meta_test_event_code`
- `ads_ga4_id`(G-…)、`ads_ga4_api_secret`(敏感)
- `ads_google_ads_id`(AW-…)、`ads_google_ads_label`

**D2 同意门控**：`views/site.php` 在 `</body>` 前输出 `_consent.php` 同意条（当前语言文案）。像素/gtag 由一段内联 loader 加载，仅当「总开关开 且（不要求同意 或 已同意）」才注入；否则只注册 `window.AdsQ` 队列，同意后再回放。同意状态存第一方 cookie `ads_consent`（`max-age=180d`, `SameSite=Lax`）。

**D3 双通道 + 去重**：客户端 `window.Ads.track(name, params)` 生成 `event_id = <name>-<shortuuid>`，同时 (a) 走像素 `fbq('track', …, {event_id})` / `gtag('event', …)`；(b) `navigator.sendBeacon` POST 到第一方 `/ads/collect`。服务端 `Ads::forward*` 用**同一 event_id** 上报 CAPI/MP，平台侧据此去重。

**D4 服务端转发**：`/ads/collect` → `Ads::record()` 落 `ads_events`(status=pending) → 尽力 inline 转发（短超时）→ 失败标 failed，由 `bin/ads-forward.php --retry` 重试。
- Meta CAPI：`POST https://graph.facebook.com/v19.0/{pixel_id}/events?access_token=…`，body `{data:[{event_name,event_time,event_id,action_source:"website",user_data:{…sha256},custom_data:{…}}], test_event_code?}`。
- GA4 MP：`POST https://www.google-analytics.com/mp/collect?measurement_id=…&api_secret=…`，body `{client_id,event_id,events:[{name,params}]}`。

**D5 敏感数据处理**：Meta CAPI 要求 user_data 哈希（email/phone 归一小写去空格后 SHA-256）。令牌/secret 存 settings，后台回显打码，不进日志/审计明文。

## 数据流
落地页 → 同意条（同意）→ loader 注入像素/gtag + PageView → 用户触发转化 → `Ads.track` → 像素 + `/ads/collect`(sendBeacon) → `Ads::record` 落库 → inline/cron 转发 CAPI/MP（同 event_id 去重）。

## 组件改动
- `migrations/019_ads_events.sql`：`ads_events` 表。
- `app/Ads.php`：`config()`/`isEnabled()`/`consentRequired()`、`record()`、`forward()`(CAPI+MP)、`hashUser()`、`newEventId()`。
- `app/Controllers/Admin.php`：`settingsSave` 白名单加 ads_*；令牌回显打码。
- `views/pages/settings.php`：新增「广告投放」区块。
- `views/site.php`/`views/_ads_head.php`/`views/_consent.php`：门控加载 + 同意条。
- `public/index.php`：`POST /ads/collect` 路由。
- `bin/ads-forward.php`：失败重试。
- `tests/ads_test.php`。

## 测试策略
`tests/ads_test.php`（DB 直连，仿 seo_test）：配置读取/总开关关→不加载、同意门控、`record` 落库、CAPI/MP 载荷构造正确（event_id 一致、user_data sha256）、去重、哈希归一、令牌打码。网络转发用可注入 transport（测试注入假 transport，不真联网）。

## 风险
- 令牌泄露 → 后台打码 + 不入日志 + 不进 git。
- 转发阻塞请求 → inline 短超时 + 失败落库由 cron 重试。
- 同意未落地就加载 → loader 严格门控 + 测试覆盖「未同意不注入」。
```

## openspec/changes/ads-tracking/tasks.md

- Role: tasks
- Source: openspec/changes/ads-tracking/tasks.md
- Lines: 1-24
- SHA256: da2c4c55065b52caa9380472991410582426e57b15ce3b270d39592909b04f81

```md
# Tasks: ads-tracking

## Open / 设计
- [x] 1.1 proposal/design 骨架
- [x] 1.2 delta spec（`specs/ads-tracking/spec.md`）

## 数据 / 后端
- [ ] 2.1 `migrations/019_ads_events.sql`：`ads_events` 表（site_id/platform/event_name/event_id/payload_json/user_json/status/response_code/created_at/sent_at）
- [ ] 2.2 `app/Ads.php`：`config()`/`isEnabled()`/`consentRequired()`/`record()`/`forward()`(CAPI+MP，可注入 transport)/`hashUser()`/`newEventId()`
- [ ] 2.3 `public/index.php`：`POST /ads/collect` 第一方收集端点（门控：总开关开才收）
- [ ] 2.4 `bin/ads-forward.php`：failed 事件重试转发

## 前台 / 合规
- [ ] 3.1 `views/_ads_head.php`：同意门控 loader（Meta Pixel + gtag + PageView + `window.Ads.track` 队列回放）
- [ ] 3.2 `views/_consent.php`：同意条（当前语言）+ 写 `ads_consent` cookie
- [ ] 3.3 `views/site.php`：按门控注入 `_ads_head.php` + `_consent.php`

## 后台
- [ ] 4.1 `settingsSave` 白名单加 ads_*（令牌/secret 存 settings）
- [ ] 4.2 `views/pages/settings.php`：新增「广告投放」区块（令牌回显打码）

## 测试与验证
- [ ] 5.1 `tests/ads_test.php`：配置门控/同意门控/record 落库/CAPI+MP 载荷（event_id 一致、sha256 user_data）/去重/哈希归一/令牌打码/未启用不加载
- [ ] 5.2 `php -l` + `scripts/verify.sh 8100` 通过
```

## openspec/changes/ads-tracking/specs/ads-tracking/spec.md

- Role: delta-spec
- Source: openspec/changes/ads-tracking/specs/ads-tracking/spec.md
- Lines: 1-57
- SHA256: ee0ac9401adc289da01494f2df11d9b084377c4cc28d0932d318eba19551c9ee

```md
## ADDED Requirements

### Requirement: Site Ad Tracking Config

站点 SHALL 支持广告投放跟踪配置：Meta Pixel ID、Meta Conversions API 令牌、GA4 Measurement ID、Google Ads 转化 ID/标签，以及总开关 `ads_tracking_enabled`（默认关）、同意门控 `ads_require_consent`（默认开）、CAPI 开关。配置存站点 settings，后台「广告投放」区块可填；令牌/secret 后台回显 SHALL 打码且不进日志明文。

#### Scenario: 未开启总开关则不加载跟踪
- **WHEN** `ads_tracking_enabled` 关闭
- **THEN** 前台不注入任何像素/gtag/收集脚本

### Requirement: Consent-Gated Loading

当 `ads_require_consent` 开启时，像素/gtag SHALL 仅在访客同意后加载；未同意前 SHALL NOT 加载任何非必要第三方跟踪脚本。同意状态存第一方 cookie `ads_consent`。前台 SHALL 内置同意条（当前语言文案），同意后回放已排队事件。

#### Scenario: 未同意不加载
- **WHEN** `ads_require_consent` 开启且访客未同意
- **THEN** 不注入 Meta Pixel / gtag，仅注册事件队列

#### Scenario: 同意后加载并回放
- **WHEN** 访客点击同意
- **THEN** 写 `ads_consent` cookie，加载像素/gtag，并回放队列中的 PageView/转化事件

### Requirement: Conversion Event Dual-Channel

`window.Ads.track(name, params)` SHALL 生成唯一 `event_id` 并同时：(a) 客户端像素上报（Meta `fbq` 带 `event_id`、Google `gtag`）；(b) `sendBeacon` POST 到第一方 `/ads/collect`。服务端 SHALL 以同一 `event_id` 转发到 Meta CAPI / GA4 MP，平台侧据此去重。

#### Scenario: 转化双通道去重
- **WHEN** 调用 `Ads.track('app_download', {...})`
- **THEN** 客户端像素与服务端 CAPI/MP 携带相同 `event_id`，平台据 event_id 去重

### Requirement: First-Party Collection Endpoint

`POST /ads/collect` SHALL 接收转化事件并持久化到 `ads_events`（status=pending），仅当站点 `ads_tracking_enabled` 开启时接收；随后尽力转发到 Meta CAPI / GA4 MP，失败标 failed 并可由 `bin/ads-forward.php --retry` 重试。

#### Scenario: 未启用则拒收
- **WHEN** 站点 `ads_tracking_enabled` 关闭
- **THEN** `/ads/collect` 不持久化、不转发

#### Scenario: 持久化并转发
- **WHEN** 收到合法转化事件且站点已启用
- **THEN** 落 `ads_events` 并转发 CAPI/MP；失败标 failed 可重试

### Requirement: Server-Side Forwarding Payload

Meta CAPI 转发 SHALL POST 到 `graph.facebook.com/v19.0/{pixel_id}/events`，body 含 `event_name`/`event_id`/`action_source:"website"`/`user_data`（email/phone 归一后 SHA-256）/`custom_data`，可选 `test_event_code`。GA4 MP SHALL POST 到 `google-analytics.com/mp/collect`，body 含 `client_id`/`event_id`/`events`。

#### Scenario: CAPI 载荷正确
- **WHEN** 转发一条 Meta 事件
- **THEN** body 含 event_id、action_source=website、user_data 为 SHA-256 哈希、可选 test_event_code

### Requirement: User Data Hashing

转发前 SHALL 对 email（转小写去空格）、phone（去非数字，带国家码）做 SHA-256 哈希后放入 `user_data`，不得明文传输 PII。

#### Scenario: email 归一哈希
- **WHEN** user_data 含 `Email: User@Example.COM `
- **THEN** 哈希输入为 `user@example.com`，输出为其 SHA-256 十六进制
```

