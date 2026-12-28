# Impetus Spec Projection

- Change: fix-new-site-entry
- Phase: design
- Mode: beta
- Context hash: bca4c798042b52eb42e2cc1105e4dd28b836067c128e5a34808096e2a9f870d8

Generated-by: impetus-handoff.sh

OpenSpec delta specs remain canonical. This file is a deterministic full-text projection for lower-token Build handoff; regenerate it when source artifacts change.

## openspec/changes/fix-new-site-entry/proposal.md

- Role: proposal
- Source: openspec/changes/fix-new-site-entry/proposal.md
- Lines: 1-41
- SHA256: 871b1151d0c94fb10f31c7aaed278d1023bc764669a3982ebed8dd5b6e2185db

```md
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
```

## openspec/changes/fix-new-site-entry/design.md

- Role: open-design-notes
- Source: openspec/changes/fix-new-site-entry/design.md
- Lines: 1-47
- SHA256: ad0177a0fd47df824a1406dea4414f7b9de655c45d9c811a3eb9bdefe7a260b3

```md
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
```

## openspec/changes/fix-new-site-entry/tasks.md

- Role: tasks
- Source: openspec/changes/fix-new-site-entry/tasks.md
- Lines: 1-15
- SHA256: 43d4d8a3a4092de96ac00dc38228483e41206f49d75741aa996a247dadaeb0a4

```md
# Tasks: fix-new-site-entry

## 1. 修复新建站点入口

- [ ] 1.1 移除 `AuthPages::onboarding()` 中「已有站点即重定向回首个站点」的早退逻辑（`app/Controllers/AuthPages.php:108-111`），保持未登录跳转与 POST 创建/跳转行为不变
- [ ] 1.2 适配 `views/onboarding.php` 文案与返回入口（标题/副文案覆盖「再建新站」场景，增加返回后台链接），保持表单字段、CSRF 与 POST `/onboarding` 目标不变

## 2. 测试

- [ ] 2.1 新增 onboarding 回归测试：已有站点的登录用户 `GET /onboarding` 返回建站表单（不再 302 到首个站点）；`POST /onboarding` 创建新站点并 302 到新站后台；未登录访问 `/onboarding` 仍跳登录
- [ ] 2.2 运行相关测试（onboarding 回归 + 现有 auth/admin 测试）并确认通过

## 3. 验证收尾

- [ ] 3.1 按 verify 阶段要求记录验证证据并更新 VERSION（第三位小版本 +1）
```

## openspec/changes/fix-new-site-entry/specs/site-onboarding/spec.md

- Role: delta-spec
- Source: openspec/changes/fix-new-site-entry/specs/site-onboarding/spec.md
- Lines: 1-32
- SHA256: 2f6ba339aa21cb531947b98b868d538ff41fea041eb99e7a377b1ceb5c32e52f

```md
## ADDED Requirements

### Requirement: ONBOARD-1 已有站点用户可使用新建站点入口

已登录用户（无论是否已有站点）访问 `GET /onboarding` SHALL 返回 HTTP 200 并渲染新建站点表单（含 `name="site_name"` 输入与 `action="/onboarding"`），MUST NOT 被重定向回已有站点。提交 `POST /onboarding` SHALL 校验 CSRF 与站点名非空，调用 `Sites::create()` 创建新站点并 302 到 `/admin/s/<新站 slug>`。未登录访问 `/onboarding` SHALL 跳转登录页。

#### Scenario: 已有站点用户打开新建站点页
- **GIVEN** 已登录用户且账号下已有至少一个站点
- **WHEN** 访问 `GET /onboarding`
- **THEN** 返回 200 并渲染包含 `site_name` 输入与 `action="/onboarding"` 的建站表单
- **AND** 响应 MUST NOT 为 302 跳转到 `/admin/s/<已有站点 slug>`

#### Scenario: 已有站点用户提交新建站点
- **GIVEN** 已登录且已有站点的用户，打开 `/onboarding` 并获得有效 CSRF
- **WHEN** 提交 `site_name=第二站` 到 `POST /onboarding`
- **THEN** 创建新站点（原站点保留）并 302 跳转到 `/admin/s/<新站 slug>`
- **AND** 新站点出现在站点切换菜单中

#### Scenario: 未登录访问被拦截
- **WHEN** 未登录访问 `GET /onboarding`
- **THEN** 302 跳转到登录页

#### Scenario: 无站点用户首次建站不受影响
- **GIVEN** 已登录用户且账号下没有任何站点
- **WHEN** 访问 `GET /onboarding`
- **THEN** 返回 200 并渲染建站表单
- **AND** 页面不显示「返回后台」链接

#### Scenario: 站点名为空不创建站点
- **GIVEN** 已登录用户打开 `/onboarding` 并获得有效 CSRF
- **WHEN** 提交空白 `site_name` 到 `POST /onboarding`
- **THEN** 302 回 `/onboarding?err=...` 且不创建新站点
```

