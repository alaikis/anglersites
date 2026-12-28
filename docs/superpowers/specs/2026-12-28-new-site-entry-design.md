---
impetus_change: fix-new-site-entry
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-28-fix-new-site-entry
status: final
---

# Design: fix-new-site-entry

## Intent

修复 CMS 后台「＋ 新建站点」入口对已有站点用户失效的问题：用户点击站点切换菜单里的「＋ 新建站点」（`views/admin_shell.php:66` → `/onboarding`）后，`AuthPages::onboarding()` 发现其已有站点就直接 302 回第一个站点，页面转圈回到原处，既没有建站表单也进不了新建站点页面。

多站点是本产品的既有能力（`views/onboarding.php` 文案「一个账号可以管理多个站点」；`Sites::create()` 同一 owner 可建多站并写 `site_members.owner`），该早退逻辑与其矛盾。

## Goals

- 已有站点的登录用户访问 `GET /onboarding` 返回 200 并渲染建站表单（不再 302 回已有站点）。
- `POST /onboarding` 保持现有行为：校验 CSRF 与站点名非空 → `Sites::create()` → 302 `/admin/s/<新站 slug>`；新站出现在站点切换菜单。
- 未登录访问 `/onboarding` 仍跳转登录页；无站点用户首次建站流程不变。

## Non-Goals

- 不改 `Sites::create()` 的 slug 去重、默认集合 seed、`site_members` 写入。
- 不改 MCP `site_create`、`POST /api/v1/sites` 或 API 层。
- 不改侧边栏站点切换菜单结构与其他后台页面。
- 不引入 JS 弹窗 / SPA 表单；沿用 `/onboarding` 独立页面作为新建站点入口。

## Constraints

- 保留 `/onboarding` 路由（公开路径、`public/index.php` 路由表、`I18n.php` 保留字不依赖，但链接与文档引用 `/onboarding`）。
- 不改数据库结构。
- `POST /onboarding` 的 CSRF、`site_name` 字段名、`action` 与跳转目标保持兼容。

## Approaches Considered

| 方案 | 做法 | 结论 |
|---|---|---|
| A. 放开现有 onboarding 页 | 删除早退重定向；视图小改文案 + 返回后台链接 | **选用**：改动最小，复用现成表单/CSRF/建站逻辑，符合 CMS 多页 PHP 架构 |
| B. 后台加新建站点弹窗 | 新增 API + JS 弹窗 | 不选：CMS 后台无弹窗体系，改动面大，超出 bug 修复范围 |
| C. 新增 `/admin/sites/new` 路由 | 复制 onboarding 表单 | 不选：与 `/onboarding` 重复，长期维护两份 |

## Design

### 1. `app/Controllers/AuthPages.php::onboarding()`

- 删除第 108-111 行的早退重定向（`$sites = Membership::sitesOf(...); if ($sites) { Res::redirect(...); }`）。
- `$user = Auth::requireUser();` 保持不变。
- 先取 `$sites = Membership::sitesOf((string) $user['id']);`，当非空时向视图传 `back`（首个站点后台地址 `/admin/s/<slug>`），否则 `back` 为 `null`。
- `POST` 分支不变：`Auth::assertCsrf()` → 提交 `site_name` 空则 `302 /onboarding?err=站点名不能为空` → `Sites::create($user['id'], $name)` → `302 /admin/s/<slug>`。
- 渲染 `views/onboarding` 时新增 `back` 变量。

### 2. `views/onboarding.php`

- `<title>` 改为「新建站点 · 渔夫建站」。
- 副文案改为「一个账号可以管理多个站点，给新站点起个名字就能开始。」；`h1` 保持「给你的站点起个名字」。
- 当 `$back` 非空时，在 `.auth-foot` 中（退出登录之外）渲染「← 返回后台」链接指向 `$back`；`$back` 为空时不渲染。
- 表单字段 `site_name`、隐藏 `_csrf`、`action="/onboarding"` 保持不变。

### 3. Tests

- 新增 `tests/onboarding_test.php`（HTTP 集成，沿用 `tests/admin_test.php` 的 curl helper + `ok()` 断言 + 非零失败退出码）：
  - 未登录 `GET /onboarding` → 302 到登录页。
  - 登录一个**已有站点**的用户 → `GET /onboarding` 返回 200，HTML 含 `action="/onboarding"` 与 `name="site_name"`，不是 302 到 `/admin/s/...`。
  - 该用户 `POST /onboarding`（带有效 CSRF，`site_name=第二站`）→ 302 到新站后台 `/admin/s/<新站 slug>`，原站点仍在，新站出现在站点切换菜单。
  - 新建的无站点用户在 `/onboarding` 页面不出现「返回后台」链接。
- `scripts/verify.sh` 追加 `-- 专项：onboarding_test --` 一行。

## Files Touched

- `app/Controllers/AuthPages.php`
- `views/onboarding.php`
- `tests/onboarding_test.php`（新增）
- `scripts/verify.sh`
- `VERSION`（第三位小版本 +1，verify/收尾阶段）

## Risks / Rollback

- 低风险：仅去掉一个早退分支与视图文案/链接。
- 回滚：还原 `AuthPages::onboarding()` 的早退分支即可回到旧行为；无数据迁移。

## Left to Builder

- 具体视图 HTML/样式位置可沿用现有 `.auth-foot` 样式。
- 测试账号准备方式（可用现有注册/登录流程或测试辅助函数）以实现时现有测试约定为准。
