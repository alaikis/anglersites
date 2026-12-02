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
