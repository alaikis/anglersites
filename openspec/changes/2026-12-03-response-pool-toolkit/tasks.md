---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_139405b3ee8111f1a20652540072b1e8
    ReservedCode1: 6Gb6FCzlH2n47KTO1njMRmH9EYj9t3xRqP5Yllts0P3pejmUY+PonfOtj+5oinzLyHCTqgZEk4FFJn0VogDR27kThigzIjnzpFsufnSW0H1XDLmHFkOWR4ALMYJiRQSjyxdfTbrQ/4xUoGUrOO8fN5e12JUoPwXUvRX/YzIDMZlLRz3aJZ0kXj0wGQU=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_139405b3ee8111f1a20652540072b1e8
    ReservedCode2: 6Gb6FCzlH2n47KTO1njMRmH9EYj9t3xRqP5Yllts0P3pejmUY+PonfOtj+5oinzLyHCTqgZEk4FFJn0VogDR27kThigzIjnzpFsufnSW0H1XDLmHFkOWR4ALMYJiRQSjyxdfTbrQ/4xUoGUrOO8fN5e12JUoPwXUvRX/YzIDMZlLRz3aJZ0kXj0wGQU=
---

# 任务清单：response-pool-toolkit

全部任务已完成并通过回归。

## A. 响应池：兜底 + 多组条件过滤池

- [x] `migrations/005_response_pool.sql`：`media_assets`、`media_mirrors`、`response_slots`、`responses`、`response_events` 及索引
- [x] `migrations/006_groups_taxonomy_routes.sql`：`responses.group_key`、`response_groups`
- [x] `ResponsePool::Asset`：`apk/image/video/file` 四类资产、镜像池、失败 3 次剔池与恢复、HMAC 签名地址
- [x] `ResponsePool::Response`：`download/html/image/video/redirect` 五类响应、载荷校验、条件校验
- [x] `ResponsePool::resolve`：组间优先级竞争 + 组内 bucket 稳定轮换 + 兜底回落
- [x] `ResponsePool::dispatch` / `download`：合规门禁先行、签名校验、302 落地
- [x] `bin/response.php`：asset/mirror/slot/add/list/on/off/rm/test/log

## B. 广告与审查场景的合规技术支持

- [x] 预览短签地址 `/rp/{ref}?e=&s=[&rid=]`（`previewUrl`，默认 1800s）
- [x] 一致性自查 `audit()`：缺兜底、组无候选、载荷与类型不匹配等告警
- [x] 审计流水 `response_events`：决策、来源、状态、设备、地区、IP 摘要
- [x] 三级状态开关（槽 / 组 / 条目）与 `paused`、`draft` 语义
- [x] 明确排除 cloaking：文档与后台说明页按「不识别审查方、不投喂两套内容」口径撰写

## C. 模板标签调用体系

- [x] `Shortcodes::catalog()` 暴露标签清单与说明
- [x] `[[slot:...]]`、`[[asset:...]]`、`[[asset:... img]]`、`[[route:...]]`、`[[term:...]]`、`[[term:... list=N]]`、`[[terms:...]]`
- [x] 后台 `/responses/docs` 速查页

## D. 分类法（类 WordPress）

- [x] `terms` / `entry_terms` 表与索引，`(site_id, taxonomy, slug)` 唯一
- [x] `Taxonomy`：`tree/listOf/get/remove/update/bySlug/entriesOf`
- [x] 前台归档 `/t/{taxonomy}/{slug}`（`PublicSite::render()` 内部分发）
- [x] 后台 `/taxonomy` 建、删、跳转归档

## E. slug 体系与路由匹配

- [x] `routes` 表与索引，`(site_id, slug)` 唯一
- [x] `Routes`：`create/update/get/bySlug/listOf/remove/matched/dispatch`，五种 `target_type`
- [x] 保留字拦截、与 `entries`/`collections` slug 冲突检测、目标存在性校验
- [x] 前台 `/go/{slug}`，命中 `hit_count` 累加
- [x] 后台 `/routes` 建、启停、删、打开目标

## F. 控制面与入口接线

- [x] `app/Controllers/Admin.php` 新增 20 个页面与写操作方法
- [x] `views/pages/responses.php`、`taxonomy.php`、`routes.php`、`response_docs.php`
- [x] `views/admin_shell.php` 导航新增三项
- [x] `public/index.php` 注册全部后台与前台路由；`/media/{id}/{suffix}` 支持 ETag / Range / 附件下载

## G. 测试与验证

- [x] `tests/response_test.php` 87 断言
- [x] `tests/admin_test.php` 32 断言（含 CSRF 隐藏域取令牌、`site_members` 造数）
- [x] `scripts/verify.sh` 纳入两个新测试
- [x] 全量回归：compliance 40 / variant 68 / entry_page 49 / response 87 / admin 32 / e2e 156，全部通过
- [x] 修复：`Admin::routeToggle()` 与 `Routes::STATUSES` 状态值不一致（`disabled` → `paused`）
*（内容由AI生成，仅供参考）*
