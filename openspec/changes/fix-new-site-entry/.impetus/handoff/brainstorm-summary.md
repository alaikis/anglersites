# Brainstorm Summary: fix-new-site-entry

- Status: confirmed by user (2026-12-28)
- Phase: design

## Problem (confirmed)

`AuthPages::onboarding()`（`app/Controllers/AuthPages.php:108-111`）在 `Membership::sitesOf()` 非空时直接 302 回第一个站点，导致已有站点的登录用户点击「＋ 新建站点」（`views/admin_shell.php:66` → `/onboarding`）只看到页面转圈回到原处，看不到建站表单。

## Confirmed Approach

1. `app/Controllers/AuthPages.php::onboarding()`
   - 删除「已有站点即 302 回首个站点」早退逻辑。
   - 保留 `Auth::requireUser()` 与 `POST` 分支（CSRF、空名校验、`Sites::create()`、302 `/admin/s/<slug>`）。
   - 查询 `$sites = Membership::sitesOf(...)`，将首个站点后台地址作为 `back_url` 传给视图（无站点时 `null`）。
2. `views/onboarding.php`
   - `<title>` 改为「新建站点 · 渔夫建站」。
   - 副文案适配「一个账号可以管理多个站点，给新站点起个名字就能开始。」。
   - `back_url` 非空时在 `.auth-foot` 显示「← 返回后台」链接。
   - 表单字段、CSRF、`action="/onboarding"` 不变。
3. Tests
   - 新增 `tests/onboarding_test.php`（HTTP 集成，内置服务器 + PHP curl，沿用现有测试风格）：
     - 已有站点的登录用户 `GET /onboarding` → 200 且包含建站表单，不是 302 到 `/admin/s/...`。
     - `POST /onboarding` → 创建新站点并 302 到 `/admin/s/<新站 slug>`，新站出现在站点切换菜单。
     - 未登录 `GET /onboarding` → 302 `/login`。
     - 无站点用户不显示「返回后台」链接。
   - `scripts/verify.sh` 增加该专项测试。

## Trade-offs / Risks

- 保留 `/onboarding` 路由名（零破坏兼容）。
- 无 DB 结构 / API 变更。
- 仅文案与视图增减，不影响其他页面。

## Testing Strategy

- HTTP 集成测试为主（黑盒覆盖入口与 POST 创建），沿用 `tests/*_test.php` 的 `ok()` 断言与退出码风格。
- 运行 `tests/onboarding_test.php` + 现有 `tests/admin_test.php`、`tests/e2e.php` 回归。

## Spec Patches (to write back to OpenSpec delta spec)

新增 capability delta spec `openspec/changes/fix-new-site-entry/specs/site-onboarding/spec.md`：

- Requirement `ONBOARD-1 已有站点用户可使用新建站点入口`：
  - 已登录用户（含已有站点）`GET /onboarding` MUST 渲染建站表单（200），不得重定向回已有站点。
  - `POST /onboarding` MUST 校验 CSRF 与站点名，调用 `Sites::create()` 并以 `302 /admin/s/<新站 slug>` 跳转。
  - 未登录访问 `/onboarding` MUST 跳转登录页。
  - 无站点用户的建站流程保持不变。
