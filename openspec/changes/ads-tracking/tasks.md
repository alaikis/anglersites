# Tasks: ads-tracking

## Open / 设计
- [x] 1.1 proposal/design 骨架
- [x] 1.2 delta spec（`specs/ads-tracking/spec.md`）

## 数据 / 后端
- [x] 2.1 `migrations/019_ads_events.sql`：`ads_events` 表
- [x] 2.2 `app/Ads.php`：config/isEnabled/consentRequired/record/forward(CAPI+MP，transport 可注入)/hashUser/newEventId
- [x] 2.3 `public/index.php`：`POST /ads/collect` 第一方收集端点（门控：总开关开才收）+ require Ads.php
- [x] 2.4 `bin/ads-forward.php`：failed 事件重试转发

## 前台 / 合规
- [x] 3.1 `views/_ads_head.php`：同意门控 loader（Meta Pixel + gtag + PageView + `window.Ads.track` 队列回放）
- [x] 3.2 `views/_consent.php`：同意条（当前语言）+ 写 `ads_consent` cookie
- [x] 3.3 `views/site.php`：按门控注入 `_ads_head.php` + `_consent.php` + `data-site-id`

## 后台
- [x] 4.1 `settingsSave` 加 `ads_form` 门控的 ads_* 白名单（避免基本设置复位 ads_*）
- [x] 4.2 `views/pages/settings.php`：新增「广告投放」区块（令牌/secret 用 password 打码）

## 测试与验证
- [x] 5.1 `tests/ads_test.php`：配置门控/同意门控/record 落库/CAPI+MP 载荷（event_id 一致、sha256 user_data、test_event_code）/去重/哈希归一/令牌打码/未启用不收集（28 断言全过）
- [x] 5.2 `php -l` + `scripts/verify.sh 8100` 通过（VERIFY PASSED，含 ads_test 28 项）
