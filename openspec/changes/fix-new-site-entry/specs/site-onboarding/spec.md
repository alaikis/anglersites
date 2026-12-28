## ADDED Requirements

### Requirement: ONBOARD-1 已有站点用户可使用新建站点入口

已登录用户（无论是否已有站点）访问 `GET /onboarding` SHALL 返回 HTTP 200 并渲染新建站点表单（含 `name="site_name"` 输入与 `action="/onboarding"`），MUST NOT 被重定向回已有站点。提交 `POST /onboarding` SHALL 校验 CSRF 与站点名非空，调用 `Sites::create()` 创建新站点并 302/303（PRG 重定向）到 `/admin/s/<新站 slug>`。未登录访问 `/onboarding` SHALL 跳转登录页。

#### Scenario: 已有站点用户打开新建站点页
- **GIVEN** 已登录用户且账号下已有至少一个站点
- **WHEN** 访问 `GET /onboarding`
- **THEN** 返回 200 并渲染包含 `site_name` 输入与 `action="/onboarding"` 的建站表单
- **AND** 响应 MUST NOT 为 302/303 跳转到 `/admin/s/<已有站点 slug>`

#### Scenario: 已有站点用户提交新建站点
- **GIVEN** 已登录且已有站点的用户，打开 `/onboarding` 并获得有效 CSRF
- **WHEN** 提交 `site_name=第二站` 到 `POST /onboarding`
- **THEN** 创建新站点（原站点保留）并 302/303 跳转到 `/admin/s/<新站 slug>`
- **AND** 新站点出现在站点切换菜单中

#### Scenario: 未登录访问被拦截
- **WHEN** 未登录访问 `GET /onboarding`
- **THEN** 302/303 跳转到登录页

#### Scenario: 无站点用户首次建站不受影响
- **GIVEN** 已登录用户且账号下没有任何站点
- **WHEN** 访问 `GET /onboarding`
- **THEN** 返回 200 并渲染建站表单
- **AND** 页面不显示「返回后台」链接

#### Scenario: 站点名为空不创建站点
- **GIVEN** 已登录用户打开 `/onboarding` 并获得有效 CSRF
- **WHEN** 提交空白 `site_name` 到 `POST /onboarding`
- **THEN** 302/303 回 `/onboarding?err=...` 且不创建新站点
