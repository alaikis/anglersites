# 多账户广告投放 + 完整同意 + 增强日志 + Google Ads 服务端转发 实施计划

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement task-by-task.

**Goal:** 让同一站点在同一广告平台（Meta / GA4 / Google Ads）上同时投放多个广告账户，提供完整同意状态机，增强广告/响应事件日志（log 标签、referer、快照关联），并补齐 Google Ads 服务端转发器。

**Architecture:** 在现有 `Ads` / `AdsMeta` / `ResponsePool` / `Analytics` 服务层上扩展，不推翻。新增 `site_ad_accounts` 多账户表 + `consent_log` 同意审计表 + `ads_events`/`response_events` 增强列；`Ads::collect` 逐账户 fan-out 并复用同一 `event_id` 去重；新增 `Consent` 服务承载完整状态机；快照关联复用 `element_revisions`（页面）与 `media_assets`（素材版本）。

**Tech Stack:** PHP 8（SQLite），现有 `Db`/`Settings`/`Audit`，前端 `_ads_head.php`/`_consent.php`，MCP 控制器。

**Spec:** 用户确认：(1) Meta+GA4 多账户；(2) 完整同意状态机；(3) 当前是否深度整合（已答）；(4) 落地方案；(5) 统计默认 log 标签 + 快照标记并关联快照（页面快照 + 素材快照两者）+ 显示 referer；(6) Google Ads 也补服务端转发器。

## Global Constraints
- 全部改动站点隔离（`site_id`）。
- 同意状态机默认保持整包同意（MVP 粒度），但状态完整：none/granted/denied/withdrawn/expired + `consent_log` 审计 + 服务端门禁。
- 快照关联：页面快照 = `element_revisions.id`；素材快照 = `media_assets.id`（或其版本）。事件行须标明 `is_snapshot` 并写 `snapshot_id` + `snapshot_type`。
- 事件默认带 `log_tag`（可配置默认值）与 `referer`。
- Google Ads 服务端转发走 `ads/` conversion API（或官方 MP 等价端点），无 token 时安全跳过。
- 不部署、不 push；本地交付 + 测试。

## Review Focus
- 多账户 fan-out 下同一 `event_id` 必须跨账户去重，避免重复计费。
- 同意服务端门禁不能误伤已同意的正常流量；拒绝/撤回/过期要真正阻止记录与转发。
- 快照关联不能破坏既有 `ads_events`/`response_events` 写入路径（新列可空、向后兼容）。
- 迁移必须幂等（`ALTER TABLE ADD COLUMN` 加 IF NOT EXISTS 语义 + 新表 IF NOT EXISTS）。
- Google Ads 无凭据时整条 fan-out 安全跳过，不 500。

---

### Task 1：迁移（新表 + 新列）
**Files:**
- Create: `migrations/31_multi_account_ads.sql`

**Interfaces:**
- Produces: `site_ad_accounts`、`consent_log` 两张表；`ads_events` 新列 `account_id/log_tag/referer/is_snapshot/snapshot_id/snapshot_type`；`response_events` 新列 `log_tag/referer/is_snapshot/snapshot_id/snapshot_type`。

- [ ] Step 1: 建 `site_ad_accounts`（site_id, platform, label, pixel_id, capi_token, ga4_id, ga4_api_secret, google_ads_id, google_ads_label, enabled, dedup_key, created_at, updated_at；UNIQUE(site_id, platform, dedup_key)）。
- [ ] Step 2: 建 `consent_log`（site_id, visitor_hash, decision, decision_at, granted_at, withdrawn_at, expires_at, version, ip_hash）。
- [ ] Step 3: `ads_events` / `response_events` 加新列（幂等）。
- [ ] Step 4: 跑 `php bin/migrate.php`，确认列/表存在。

### Task 2：Ads 多账户 + Google Ads 服务端转发
**Files:**
- Modify: `app/Ads.php`
- Test: `tests/ads_test.php`（扩展）

**Interfaces:**
- Consumes: `site_ad_accounts`。
- Produces: `Ads::accounts($siteId, ?string $platform)`；`Ads::collect` 逐账户 fan-out（同 `event_id`）；`Ads::forward` 支持 `google_ads` 分支；`record()` 写 `account_id/log_tag/referer`。

- [ ] Step 1: 写 RED 测试：多账户 fan-out 产生 N 行 `ads_events`（各带 account_id），同 event_id。
- [ ] Step 2: 写 RED 测试：Google Ads 有 google_ads_id+label 时 `forward` 发真实请求；无凭据安全跳过。
- [ ] Step 3: 实现 `Ads::accounts` + `collect` fan-out + `google_ads` forward。
- [ ] Step 4: 跑测试 GREEN，跑既有 ads_test 回归。

### Task 3：Consent 完整状态机
**Files:**
- Create: `app/Consent.php`
- Modify: `app/Ads.php`（collect 门禁调用 Consent）
- Create: `tests/consent_test.php`

**Interfaces:**
- Produces: `Consent::state($siteId,$visitor)`（none/granted/denied/withdrawn/expired）、`Consent::record(...)`（写 consent_log + 状态机）、`Consent::canTrack($siteId,$visitor)`（服务端门禁）。

- [ ] Step 1: RED：state 转移 none→granted→withdrawn→expired；denied 不可跟踪；过期回 none。
- [ ] Step 2: 实现 Consent + consent_log + Ads::collect 服务端门禁。
- [ ] Step 3: GREEN + 回归。

### Task 4：快照关联 + referer + log_tag 落库
**Files:**
- Modify: `app/Ads.php`（record 写 referer/log_tag/snapshot*）
- Modify: `app/ResponsePool.php`（recordEvent 写 referer/log_tag/snapshot*）
- Test: `tests/ads_test.php` / `tests/response_test.php` 扩展

**Interfaces:**
- Produces: 事件行 `is_snapshot`/`snapshot_id`/`snapshot_type`（`page`=element_revisions.id / `asset`=media_assets.id）；`referer`；`log_tag`。

- [ ] Step 1: RED：事件落库带 referer + 默认 log_tag；传入 snapshot 时 is_snapshot=1 且关联 id/type。
- [ ] Step 2: 实现（收集当前页面 element_revisions 最新 + 相关 media_assets 版本；referer 取 HTTP_REFERER）。
- [ ] Step 3: GREEN + 回归。

### Task 5：前端多账户像素 + 完整同意
**Files:**
- Modify: `views/_ads_head.php`, `views/_consent.php`, `views/site.php`

**Interfaces:**
- Consumes: 多账户 accounts（服务端下发 `ads_accounts` 结构）；Consent 状态机。
- Produces: 循环 `fbq('init')`/`gtag('config')` 各账户；同意授予/拒绝/撤回/过期重弹。

- [ ] Step 1: 服务端下发 accounts 数组 + consent state。
- [ ] Step 2: 前端循环初始化各账户像素；同意 UI 完整状态机（含撤回入口）。
- [ ] Step 3: 源码级断言测试。

### Task 6：后台广告账户列表 + 事件日志增强
**Files:**
- Modify: `views/pages/settings.php`（广告账户 `data-table` + 增删改 Dialog）
- Modify: 事件日志视图（显示 log_tag / referer / 快照标记+关联）

**Interfaces:**
- 表单化决策：账户增删改走 Dialog，选项来自后端。

- [ ] Step 1: 后台广告账户 CRUD（调新端点）。
- [ ] Step 2: 事件日志页展示 log_tag/referer/快照关联。

### Task 7：MCP 面
**Files:**
- Modify: `app/Controllers/Mcp.php`

**Interfaces:**
- Produces: `ads_accounts_list/get/create/update/delete`、`ads_events_list`（带 referer/log_tag/快照筛选）、`consent_status`；`ads_config_set` 支持 accounts。

- [ ] Step 1: 工具定义 + dispatch。
- [ ] Step 2: 源码级测试。

### Task 8：交付验证
- [ ] 全量 `scripts/verify.sh`、`php -l` 全改文件、`node --check` 前端 JS；bump `VERSION`。
