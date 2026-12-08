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
