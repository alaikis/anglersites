# Brainstorm Summary — entry-edit-page

已确认方案（用户上一轮"按建议实施"即为确认）：

- 路由不变，控制器内按 `X-Partial` / `?partial=1` 分流：默认整页，显式局部才返片段。
- `views/pages/entry_edit.php` 承载页面级编排（面包屑、状态、右栏字段结构与版本信息）；`partial/entry_form.php` 用 `$form_id` + `$partial` 承载字段表单本身，两种底栏。
- 保存成功 303 回编辑页带 `ok`；409 失败按渲染形态返回。
- 列表页「新建内容」与标题走整页，新增「预览」入口留抽屉；片段内提供「打开完整编辑页」。
- 不引入前端构建，样式沿用现有 `.card` / `.page-head` / `.field`，新增 `.entry-edit-grid`。

关键取舍：

- 不新增路由，避免双地址与书签分叉。
- 片段形态保留 `drawer-form` 这个 id，是为了不动 `admin_shell` 里 `form="drawer-form"` 的保存按钮关联。
- 字段结构编辑器在整页模式放右栏、在片段模式内联，同一份 partial 复用。

测试策略：

- 新增 `tests/entry_page_test.php`：整页/片段/新建页/鉴权/列表入口/409 六个断言组，沙箱 `php -S` 起服务用 PHP 原生请求验证。
- 回归 `tests/e2e.php` 全量，断言数不下降。

Spec Patch：新增 delta spec `openspec/changes/entry-edit-page/specs/entry-edit-page/spec.md`（3 条 Requirement / 6 个 Scenario）。
