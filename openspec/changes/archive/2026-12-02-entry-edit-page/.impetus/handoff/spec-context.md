# Impetus Spec Projection

- Change: entry-edit-page
- Phase: design
- Mode: beta
- Context hash: bc2236a96e84543851e120fb52be2f2b0595da8cb1e9e0a2f02b35adddc858fa

Generated-by: impetus-handoff.sh

OpenSpec delta specs remain canonical. This file is a deterministic full-text projection for lower-token Build handoff; regenerate it when source artifacts change.

## openspec/changes/entry-edit-page/proposal.md

- Role: proposal
- Source: openspec/changes/entry-edit-page/proposal.md
- Lines: 1-54
- SHA256: b774236e5900e5a2997173df09a6dcb9073fc6bacbec94cae2e2f4225870b03e

```md
# Proposal — entry-edit-page

## Why

后台的内容新建与编辑当前只有抽屉一种形态：`views/pages/entries.php` 的「新建内容」和标题链接都带 `data-drawer`，`public/assets/admin.js` 拦截后 fetch 片段填进 `#drawer`。这带来三个实际问题：

1. **抽屉不稳**：抽屉打开时锁 `documentElement` 滚动，内部又要承载区块编辑器（textarea 自增高）、富文本、字段结构编辑器和版本信息卡片，长表单在小屏上滚动区域互相打架，保存栏和浮层偶发错位。
2. **上下文丢失**：`entryStore` / `entryUpdate` 成功后统一跳回列表页，编辑到一半想看刚保存的结果必须再点回条目，链路重复。
3. **URL 不可直达**：直接访问 `/admin/s/{site}/entries/{id}` 只返回裸片段（`partial => true`），没有后台外壳，刷新即散架，也没法把某个条目的编辑地址发给别人。

用户结论：新建/编辑应该是独立页面，抽屉降级为快速预览。

同时本轮交付需要一条可重复的发布链路：`sites.elstella.net` 演示站要能通过 Jenkins 一键发布，便于每次改动都能上线验证。

## What Changes

**A. 内容编辑独立页（主改动）**

- 新增 `views/pages/entry_edit.php`：页面头（面包屑、状态徽标、返回列表、查看线上）+ 表单主体 + 右侧信息列（字段结构、版本信息、快捷操作）。
- `Admin::entryNew()` / `Admin::entryEdit()` 改为**默认渲染整页**（`Views::admin('entry_edit', ...)`）；只有显式局部请求（请求头 `X-Partial: 1` 或查询参数 `?partial=1`）才返回原来片段。
- 列表页 `views/pages/entries.php`：主编辑链路（新建按钮、条目标题）去掉 `data-drawer`，走整页跳转；另加轻量「快速预览」入口继续用抽屉。
- `views/partial/entry_form.php`：表单 id 从固定的 `drawer-form` 改为按上下文生成，保存栏只在片段模式出现；字段结构/版本信息在整页模式下由页面承载，避免重复渲染。
- 保存成功后 303 回到编辑页（带 `ok` 提示），不再直接回列表；校验失败（409）按当前渲染模式返回整页或片段。
- 抽屉保留为快速预览形态：只读展示 + 跳转「完整编辑页」。

**B. 演示站发布链路（交付要求）**

- 新建 Jenkins job `sites_elstella_net`：SCM 为 `git@github.com:alaikis/anglersites.git`、分支 `*/main`、凭据 `github-alaikis`，同步到 `consumer.gusty.top:/www/wwwroot/sites.elstella.net/app/`。
- 发布保留线上 `.env`、`data/`、`backups/`，发布前整目录备份，发布后执行迁移、权限修正、`php -l`、`nginx -t` 与 HTTP 探活。
- 完成一次真实发布并在演示站验证编辑页改造结果。

## Capabilities

### New

- `admin.entry-edit-page`：条目的新建与编辑拥有独立整页形态，URL 可直达、可刷新、可分享；片段形态作为兼容层保留给抽屉。

### Modified

- `admin.entries-list`：列表页主操作指向整页编辑，抽屉降级为快速预览。
- `deploy.demo-site`：演示站发布从手工脚本转为 Jenkins job。

## Non-goals

- 不改内容模型（collections）与字段类型的表结构，不动 `migrations/`。
- 不改 API `/api/v1/entries` 的行为与鉴权。
- 不重做媒体库、模板编辑器、MCP 端点。
- 不引入前端框架或构建链，仍然是服务端渲染 + 原生 JS。

## Impact

- 代码：`app/Controllers/Admin.php`、`views/pages/entries.php`、`views/pages/entry_edit.php`（新增）、`views/partial/entry_form.php`、`public/assets/app.css`（少量样式）、`tests/`（新增专项用例）。
- 兼容性：`/admin/s/{site}/entries/{id}` 的响应从片段变为整页，只影响抽屉内部 fetch（已用 `X-Partial` 显式声明）。API、MCP 不受影响。
- 运维：Jenkins 新增一个 job，首次构建会覆盖演示站程序目录（备份在先，不动 `.env`/`data/`）。
```

## openspec/changes/entry-edit-page/design.md

- Role: open-design-notes
- Source: openspec/changes/entry-edit-page/design.md
- Lines: 1-71
- SHA256: 7bc3bb33d530229a570fb0b1285f7df9810140b89289ea8b4a24da06af2117e2

```md
# Design — entry-edit-page

## 现状锚点

| 位置 | 现状 |
|---|---|
| `public/index.php` L91-94 | `GET/POST /admin/s/{site}/entries/new`、`GET/POST /admin/s/{site}/entries/{id}` 已存在，路由无需改动 |
| `app/Controllers/Admin.php` L278-313 | `entryNew` / `entryEdit` 直接 `Views::render('partial/entry_form', [... 'partial' => true])` |
| `app/Controllers/Admin.php` L343-396 | `entryStore` / `entryUpdate` 失败时渲染片段 409，成功 `self::go(... '/entries?collection=...')` |
| `app/Views.php` | `render()` 渲片段；`admin($page, $pageData, $ctx, $title)` 渲 `admin_shell` + `pages/<page>` |
| `views/admin_shell.php` | 外壳含 `#drawer` / `#backdrop` / `#drawer-bar` |
| `public/assets/admin.js` L18-46 | `openDrawer` 带 `X-Partial: 1` fetch，把返回片段塞 `#drawer-body`，并把保存栏按钮 `form` 关联到 `#drawer-form` |
| `views/partial/entry_form.php` | `<form id="drawer-form">`；`$partial` 为真出 `.save-bar`，为假出「保存/返回列表」行 |

## 关键决策

### D1 渲染分流放在控制器，不放路由

不新增路由。`entryNew` / `entryEdit` 内部判断请求类型：

```
$partial = Req::header('X-Partial') === '1' || Req::query('partial') === '1';
```

- 真 → 返回 `partial/entry_form`（含保存栏），供抽屉 fetch。
- 假 → `Views::admin('entry_edit', $data, $c, $title)` 返回整页。

理由：URL 保持唯一，整页与片段不会出现两道地址；浏览器直接访问、刷新、分享都是整页；抽屉只要按既有约定带 `X-Partial: 1` 就还是片段，`admin.js` 无需改协议。

### D2 页面与表单的分工

- `views/pages/entry_edit.php` 负责页面级编排：面包屑头、状态徽标、「返回列表」「查看线上」、错误提示、右侧信息列（字段结构编辑、版本信息）。
- `views/partial/entry_form.php` 只负责字段表单本身，通过 `$form_id` 与 `$partial` 两个变量区分形态：
  - 整页：`$form_id = 'entry-form'`，底部是「保存 / 保存并发布 / 返回列表」操作行，不渲染字段结构与版本信息（整页由右栏承载）。
  - 片段：`$form_id = 'drawer-form'`，底部是 `.save-bar`，并内联字段结构与版本信息（抽屉只有一个容器，塞不进右栏）。

这保证「同一份表单定义、两种外壳」，不复制字段渲染逻辑。

### D3 保存后回编辑页

`entryStore` 成功后 303 到 `/admin/s/{site}/entries/{newId}`，`entryUpdate` 成功后 303 回当前条目页，带 `ok` 提示（复用 `self::go()` 的 `ok` 参数）。失败 409 时：整页请求渲染整页 + 错误块，片段请求维持原片段行为。

回编辑页而不是列表的理由：编辑者保存后通常还要继续改或看状态，跳列表等于强制多一次点击；发布/下线等轻操作仍回列表。

### D4 抽屉降级为快速预览

保留抽屉能力（`admin.js` 不动），但列表页只在一个新增的「预览」按钮上挂 `data-drawer`，主标题和「新建内容」走整页。抽屉片段内提供「打开完整编辑页」链接，把重活引导到整页。

### D5 不做前端构建

样式沿用 `public/assets/app.css` 既有变量与 `.card` / `.page-head` / `.field` 类，新增少量 `.entry-edit-grid` 布局规则。不引入打包器，避免给演示站部署加依赖。

## 测试策略

- 新增 `tests/entry_page_test.php`（专项，可直接运行）：启动 `php -S 127.0.0.1:8099 -t public public/index.php` 沙箱，用 curl 等价请求断言：
  1. `GET /admin/s/{site}/entries/{id}`（无局部头）返回整页，含 `<!DOCTYPE`/`admin_shell` 特征与 `id="entry-form"`，不含 `id="drawer-form"`。
  2. `GET` 同 URL 带 `X-Partial: 1` 返回片段：含 `id="drawer-form"`，不含 `<!DOCTYPE`。
  3. `GET /admin/s/{site}/entries/new?collection=posts` 同上两条。
  4. 未登录请求被重定向到登录页（回归鉴权）。
  5. 列表页 `/entries?collection=posts` 主链接不含 `data-drawer`，且存在快速预览入口。
  6. 保存失败（缺必填字段）在整页模式返回 409 且仍是整页。
- 回归：`tests/e2e.php` 全量跑一遍，断言数不下降。

## 风险与缓解

| 风险 | 缓解 |
|---|---|
| 抽屉内提交仍依赖 `#drawer-form` 与保存栏 `form=` 关联 | 片段模式固定 `$form_id = 'drawer-form'`，与 `admin_shell` 里 `form="drawer-form"` 保持一致 |
| 整页渲染漏传 `types`，字段结构编辑器空 | `entry_edit` 与片段统一传 `types => Collections::FIELD_TYPES` |
| 首次发布覆盖演示站 | 发布前整目录备份，排除 `.env` / `data/` / `backups/`，发布后 `php bin/migrate.php` + `php -l` + `nginx -t` + 探活 |
| 线上 PHP 版本差异 | 全量 `php -l` 扫 `app/`、`views/`、`public/`，语法错误在发布阶段即拦下 |
```

## openspec/changes/entry-edit-page/tasks.md

- Role: tasks
- Source: openspec/changes/entry-edit-page/tasks.md
- Lines: 1-33
- SHA256: 3d338feafe2afe2546db7128cf58cb4d6921257309f260b605c025c0a94435c9

```md
# Tasks — entry-edit-page

## 1. 独立编辑页

- [ ] 1.1 新增 `views/pages/entry_edit.php`：页面头（面包屑 / 标题 / 状态徽标 / 返回列表 / 查看线上）+ 左主体 + 右信息列（字段结构、版本信息）
- [ ] 1.2 改造 `views/partial/entry_form.php`：引入 `$form_id`，整页与片段两种底栏；整页模式不渲染字段结构与版本信息
- [ ] 1.3 `app/Controllers/Admin.php`：`entryNew` / `entryEdit` 按 `X-Partial` 或 `?partial=1` 分流，默认整页
- [ ] 1.4 `app/Controllers/Admin.php`：`entryStore` / `entryUpdate` 成功后 303 回编辑页；409 失败按渲染模式返回

## 2. 列表页与抽屉降级

- [ ] 2.1 `views/pages/entries.php`：「新建内容」与标题链接去掉 `data-drawer`，走整页
- [ ] 2.2 `views/pages/entries.php`：新增「预览」入口使用 `data-drawer`，承载快速预览
- [ ] 2.3 `views/partial/entry_form.php`：片段模式提供「打开完整编辑页」链接
- [ ] 2.4 `public/assets/app.css`：新增 `.entry-edit-grid` 等少量布局样式

## 3. 测试

- [ ] 3.1 新增 `tests/entry_page_test.php`（沙箱 + 断言：整页 / 片段 / 新建页 / 鉴权 / 列表入口 / 409 整页）
- [ ] 3.2 跑 `tests/entry_page_test.php` 全绿
- [ ] 3.3 跑 `tests/e2e.php` 基线回归，断言数不下降

## 4. 演示站发布链路

- [ ] 4.1 整理 `scripts/` 下的发布脚本与 Jenkins 说明文档，保证 Jenkins 侧可直接调用
- [ ] 4.2 新建 Jenkins job `sites_elstella_net`（SCM: `git@github.com:alaikis/anglersites.git` / `*/main` / `github-alaikis`）
- [ ] 4.3 触发一次构建，备份 → 同步 → 迁移 → 权限 → `php -l` → `nginx -t` → 探活
- [ ] 4.4 演示站验证：编辑页整页可访问、抽屉片段仍可用、列表入口正确

## 5. 交付

- [ ] 5.1 提交（中文 + 类型前缀）并推送 `main`
- [ ] 5.2 产出交接说明：改动点、测试结果、发布方式与回滚方式
```

## openspec/changes/entry-edit-page/specs/entry-edit-page/spec.md

- Role: delta-spec
- Source: openspec/changes/entry-edit-page/specs/entry-edit-page/spec.md
- Lines: 1-48
- SHA256: 03c0ddf742c89d51ca85dcff0ca9483c60efe23ba3df4759271c1bc3099ab01e

```md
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
```

