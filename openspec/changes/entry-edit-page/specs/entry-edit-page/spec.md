# entry-edit-page delta spec

## ADDED Requirements

### Requirement: 条目编辑拥有独立整页形态

系统 SHALL 在 `/admin/s/{site}/entries/new` 与 `/admin/s/{site}/entries/{id}` 上默认返回带后台外壳的完整页面；只有显式声明局部请求（请求头 `X-Partial: 1` 或查询参数 `?partial=1`）时才返回表单片段。

#### Scenario: 浏览器直接访问编辑地址

- **WHEN** 已登录用户在不带局部请求头的情况下 GET `/admin/s/{site}/entries/{id}`
- **THEN** 响应是完整 HTML 文档，包含后台侧栏与 `<form id="entry-form">`
- **AND** 响应不包含 `<form id="drawer-form">`

#### Scenario: 抽屉请求片段

- **WHEN** 请求同地址且带 `X-Partial: 1`
- **THEN** 响应是表单片段，包含 `<form id="drawer-form">`
- **AND** 响应不包含 `<!DOCTYPE`

#### Scenario: 未登录访问被拦截

- **WHEN** 匿名用户 GET 编辑地址
- **THEN** 请求被重定向到登录页，不返回任何条目内容

### Requirement: 保存后回到编辑页

系统 SHALL 在条目创建或更新成功后以 303 重定向回该条目的编辑页并携带结果提示；校验失败时保留用户输入并按当前渲染形态返回错误。

#### Scenario: 更新成功

- **WHEN** 用户提交合法表单到 `/admin/s/{site}/entries/{id}`
- **THEN** 返回 303，`Location` 指向该条目的编辑页且带 `ok` 提示

#### Scenario: 更新失败在整页模式

- **WHEN** 用户在整页模式提交缺必填字段的表单
- **THEN** 返回 409，且响应仍是完整页面（含后台外壳与 `id="entry-form"`）

### Requirement: 列表页主操作指向整页，抽屉降级为快速预览

系统 SHALL 让内容列表页的「新建内容」与条目标题链接走整页跳转，并保留一个显式的快速预览入口继续使用抽屉。

#### Scenario: 列表页入口形态

- **WHEN** 用户打开 `/admin/s/{site}/entries?collection={slug}`
- **THEN** 「新建内容」与条目标题链接不带 `data-drawer` 属性
- **AND** 页面存在携带 `data-drawer` 的快速预览入口
