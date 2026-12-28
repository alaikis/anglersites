# Proposal: fix-new-site-entry

## Why

已有至少一个站点的登录用户点击侧边栏「＋ 新建站点」（`views/admin_shell.php:66` → `/onboarding`）后，`AuthPages::onboarding()` 在 `Membership::sitesOf()` 非空时直接 302 回第一个站点（`app/Controllers/AuthPages.php:108-111`），页面转一圈回到原站点：既没有新建弹窗，也进不了新建站点页面。

多站点本是产品能力：`views/onboarding.php` 文案写明「一个账号可以管理多个站点」，`Sites::create()`（`app/Repo.php:13-39`）也会为同一 owner 写入 `site_members(role=owner)`。当前早退重定向与该能力矛盾，导致「＋ 新建站点」入口对老用户完全失效。

## What Changes

- 移除 `AuthPages::onboarding()` 中「已有站点即重定向回首个站点」的早退逻辑：登录用户始终可访问 `GET /onboarding` 并看到建站表单
- `POST /onboarding` 行为保持不变：校验 CSRF 与站点名后 `Sites::create()`，重定向到新站点后台 `/admin/s/<slug>`
- `views/onboarding.php` 适配「已有站点再建新站」：标题/副文案不再只强调「第一个站点」，增加返回后台的链接
- 不新增弹窗类交互：沿用独立页面 `/onboarding` 作为新建站点入口

## Capabilities

### New Capabilities
- `site-onboarding`: 已登录用户（含已有站点）访问 `/onboarding` 新建站点的入口与页面行为

### Modified Capabilities
- （无）

## Impact

- `app/Controllers/AuthPages.php`（onboarding 早退逻辑）
- `views/onboarding.php`（文案与返回入口）
- `tests/`（新增 onboarding 回归测试）

## Non-Goals

- 不改 `Sites::create()` 的 slug 生成、默认集合 seed、成员写入逻辑
- 不改 MCP `site_create` 或 `POST /api/v1/sites`
- 不重构侧边栏站点切换菜单或其他后台页面
- 不引入前端 SPA/弹窗组件

## Success

- 已有站点的登录用户点击「＋ 新建站点」看到建站表单，不再被弹回原站点
- 提交后成功创建新站点并跳转到新站点后台，新站点出现在站点切换菜单
- 无站点用户的首次建站流程、未登录访问 `/onboarding` 的跳转行为保持不变
