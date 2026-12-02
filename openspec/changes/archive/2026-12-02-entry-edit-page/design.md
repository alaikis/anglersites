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
