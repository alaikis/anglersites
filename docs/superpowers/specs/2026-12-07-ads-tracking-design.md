---
impetus_change: ads-tracking
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-08-ads-tracking
status: final
---

# Design Doc: ads-tracking

## 意图
整合 Google Ads + Meta(Facebook) 广告投放与跟踪进 CMS，合规优先（未同意不加载跟踪），打通与广告平台互动（客户端像素 + 服务端 CAPI/MP 转化回传 + event_id 去重）。

## 关键决策（已定）
- **D1 配置**：站点 settings 新增 `ads_*` 键（总开关/同意门控/Meta Pixel/CAPI 令牌/GA4 ID+secret/Google Ads ID+标签），后台「广告投放」区块填写，令牌回显打码。
- **D2 同意门控**：`views/site.php` 输出 `_consent.php` 同意条（当前语言）；像素/gtag 由内联 loader 门控加载，未同意仅注册 `window.AdsQ` 队列，同意后回放；同意存 cookie `ads_consent`（180d/Lax）。
- **D3 双通道去重**：`window.Ads.track(name,params)` 生成 `event_id`，客户端像素 + `sendBeacon /ads/collect` 双写；服务端转发 CAPI/MP 用同一 `event_id` 去重。
- **D4 服务端转发**：`/ads/collect` → `Ads::record` 落 `ads_events`(pending) → inline 尽力转发（短超时）→ 失败 cron `bin/ads-forward.php --retry`。
- **D5 PII**：Meta CAPI `user_data` 的 email/phone 归一后 SHA-256，不明文传输。

## 组件
`migrations/019_ads_events.sql` · `app/Ads.php`（config/isEnabled/consentRequired/record/forward/hashUser/newEventId，transport 可注入）· `Admin::settingsSave` 白名单 + `views/pages/settings.php` 广告区块 · `views/_ads_head.php` + `_consent.php` + `site.php` 门控注入 · `public/index.php` `/ads/collect` · `bin/ads-forward.php` · `tests/ads_test.php`。

## 测试
`tests/ads_test.php`（DB 直连 + 注入假 transport，不真联网）：总开关关不加载、同意门控、record 落库、CAPI/MP 载荷（event_id 一致、user_data sha256、test_event_code）、去重、哈希归一、令牌打码。

## 风险
令牌泄露（打码+不入日志）· 转发阻塞（短超时+cron 重试）· 未同意加载（loader 严格门控+测试）。
