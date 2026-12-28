# Design (High-Level): fix-new-site-entry

## Context

```
用户（已有站点）点击「＋ 新建站点」
        │  GET /onboarding   (views/admin_shell.php:66)
        ▼
AuthPages::onboarding()
        │
        ├─ Membership::sitesOf($user) 非空 ──► 302 /admin/s/<first-slug>   ← 现状：直接弹回
        │
        └─ 否则渲染 views/onboarding.php（建站表单）
                 │ POST /onboarding (CSRF + site_name)
                 ▼
           Sites::create(ownerId, name)
                 │
                 ▼
           302 /admin/s/<new-slug>
```

根因：`AuthPages::onboarding()` 第 108-111 行的早退判断把 `/onboarding` 当成「仅首站引导」页，而已登录用户已有站点时不再渲染表单。

## Approach Selection

| 方案 | 做法 | 结论 |
|---|---|---|
| A. 放开现有 onboarding 页 | 删除早退重定向；视图微调文案+返回后台链接 | **选用**：最小改动，复用现成表单/CSRF/建站逻辑，与 PHP 多页架构一致 |
| B. 后台加新建站点弹窗 | 新增 API + JS 弹窗 | 不选：改动面大，超出 bug 修复范围，且 CMS 后台无现成弹窗体系 |
| C. 新增 /admin/sites/new 路由 | 复制 onboarding 表单 | 不选：与 `/onboarding` 重复，维护两份 |

## Architecture Decisions

- **AD-1**：`/onboarding` 作为唯一新建站点入口，登录用户（无论是否已有站点）都可访问并渲染建站表单。
- **AD-2**：只删除「已有站点 302 回首个站点」早退逻辑；未登录仍由 `Auth::requireUser()` 处理，`POST` 的 CSRF/空名校验、`Sites::create()` 调用与成功跳转保持不变。
- **AD-3**：`views/onboarding.php` 仅做文案与返回入口的最小适配（如标题「新建站点」、增加返回当前后台链接），不改表单字段与提交目标。

## Data Flow

1. `GET /onboarding`（已登录）→ `AuthPages::onboarding()` → 直接渲染 `views/onboarding.php` 表单（携带 CSRF）。
2. `POST /onboarding` → 校验 CSRF、站点名非空 → `Sites::create($userId, $name)`（slug 去重、写 `site_members` owner、seed 默认集合）→ 302 `/admin/s/<slug>`。
3. 新建站点出现在 `admin_shell.php` 的站点切换菜单（`Membership::sitesOf()` 按 `created_at` 列出）。

## Risks / Notes

- 已删除站点的用户（`sitesOf` 为空）与已有站点用户都将进入表单，原有「无站点自动跳 onboarding」流程（`Admin.php:383`）保持不变。
- 无数据库结构变更。
