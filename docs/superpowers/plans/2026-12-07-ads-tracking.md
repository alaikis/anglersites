---
change: ads-tracking
design-doc: docs/superpowers/specs/2026-12-07-ads-tracking-design.md
base-ref: 00fb734
archived-with: 2026-12-08-ads-tracking
---

# ads-tracking Implementation Plan

> **Impetus commit policy**: no per-task commits — one final build commit after Review Window.

**Goal:** 整合 Google Ads + Meta 广告投放与跟踪：站点级配置、同意门控加载、双通道转化（像素 + 服务端 CAPI/MP）+ event_id 去重 + PII 哈希。

**Architecture:** 配置存站点 Settings（`ads_*`）；`app/Ads.php` 负责门控/持久化/转发（transport 可注入便于测试）；前台 `_ads_head.php` 同意门控加载像素/gtag + `_consent.php` 同意条；`/ads/collect` 第一方收集落 `ads_events` 并转发；失败 cron 重试。

**Spec:** `openspec/changes/ads-tracking/specs/ads-tracking/spec.md`

## Global Constraints
- 未开启 `ads_tracking_enabled` 不加载/不收集任何跟踪。
- `ads_require_consent` 开启时未同意不注入像素/gtag。
- 令牌/secret 不明文回显、不入日志；PII 哈希后传输。

## Tasks

### Task 1: 迁移 + Ads 类
- `migrations/019_ads_events.sql`（ads_events 表）；`app/Ads.php`（config/isEnabled/consentRequired/record/forward/hashUser/newEventId，transport 可注入）。
- Test: `tests/ads_test.php` 配置门控 + record 落库 + 转发载荷 + 哈希 + 去重。

### Task 2: 收集端点 + cron
- `public/index.php` `POST /ads/collect`；`bin/ads-forward.php --retry`。

### Task 3: 前台门控 + 同意条
- `views/_ads_head.php` + `_consent.php` + `views/site.php` 注入。

### Task 4: 后台配置
- `Admin::settingsSave` 白名单 + `views/pages/settings.php` 广告区块（令牌打码）。

### Task 5: 测试 + 全量验证
- `tests/ads_test.php` 全过 + `php -l` + `scripts/verify.sh 8100`。

**Final build commit** after Review Window.
