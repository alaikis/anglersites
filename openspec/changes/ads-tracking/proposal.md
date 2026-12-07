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
