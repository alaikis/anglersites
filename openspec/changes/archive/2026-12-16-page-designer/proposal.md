# Proposal: page-designer

## Why

现有块编辑器（blocks.js）只覆盖**条目正文**（`entries.data._blocks`），整页的 header/sidebar/footer 结构、全局区块（section）布局无法可视化编辑。用户要改整页布局只能改模板 `body` 骨架（`[[field:body]]` 标签）或写 HTML，门槛高、风险大。Elementor 风格的**整页设计器**让用户在画布上拖拽 section/容器、调全局样式、管 header/footer，所见即所得出活。

## What Changes

- 新增 `page_designs` 表：站点级整页设计（`site_id`/`slug`/`blocks_json`/`settings_json`/`status`），与现有 `entries._blocks` 平行，互不影响
- 新增 `PageDesign` 类（`app/PageDesign.php`）：CRUD + `render`（复用 `Blocks::renderDocument` + 16 组件）+ section 嵌套结构（section > columns > blocks）
- 新增后台 `/admin/s/{site}/page-designs` 管理页 + `/page-designs/{id}/edit` 设计器画布（复用 `blocks.js` 沉浸画布机制，扩展为整页 section/columns 层级）
- 前台 `PublicSite` 路由 `/design/{slug}`：渲染整页设计（noindex 可配，与现有 `/post`/`/` 并列）
- 全局样式面板：绑定 `Templates::SLOTS` 12 token，设计器右侧面板统一改整页主题
- 区块嵌套/分组：section 内可加 columns（多栏），column 内可加 blocks；支持嵌套 1 层
- 现有 `entries._blocks` 块编辑器**不变**，page-designer 是新增平行能力

## Capabilities

### New Capabilities
- `page-designer`: 整页可视化设计器——page_designs 表、PageDesign 类、后台设计器画布、section/columns 嵌套、前台渲染路由

### Modified Capabilities
（无——不改现有 spec 的 REQUIREMENT，纯新增）

## Impact

- `migrations/`：新 `28_page_designs.sql`（page_designs 表 + 索引）
- `app/PageDesign.php`：新类（~200 行）
- `app/Controllers/Admin.php`：新 handler（pageDesigns 列表/CRUD/edit）
- `app/Controllers/PublicSite.php`：新路由 `/design/{slug}`
- `views/pages/page_designs.php` + `views/pages/page_design_edit.php`：后台管理 + 设计器画布
- `public/assets/page_design.js`：设计器 JS（基于 blocks.js 扩展，~600 行）
- `public/index.php`：保留词加 `/design`
- 不影响现有 `entries._blocks` / `portableText` / 模板骨架 / 16 组件渲染
