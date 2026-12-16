# Impetus Spec Projection

- Change: page-designer
- Phase: design
- Mode: beta
- Context hash: bc1edcb6fbe39d44b5b4587c0aacf20dea52563c2b367bc8f3abe7cbc66353d6

Generated-by: impetus-handoff.sh

OpenSpec delta specs remain canonical. This file is a deterministic full-text projection for lower-token Build handoff; regenerate it when source artifacts change.

## openspec/changes/page-designer/proposal.md

- Role: proposal
- Source: openspec/changes/page-designer/proposal.md
- Lines: 1-34
- SHA256: e9101576226af64756100c19fa0380c9c3a3080882aa92d382dc1397deb4f0f2

```md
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
```

## openspec/changes/page-designer/design.md

- Role: open-design-notes
- Source: openspec/changes/page-designer/design.md
- Lines: 1-108
- SHA256: 9c3862e25738405072510522674ddb8562a819d7bbdff545148cd5fc72789045

```md
# Design: page-designer

## 架构

```
┌─────────────────────────────────────────────────────────┐
│  后台 设计器画布（page_design_edit.php + page_design.js） │
│  ┌──────────┐  ┌──────────────────────┐  ┌──────────┐ │
│  │ 组件库    │  │  整页画布（沉浸模式）  │  │ 属性面板  │ │
│  │ (拖入)    │  │  section > cols > bl │  │ (选中块)  │ │
│  └──────────┘  └──────────────────────┘  └──────────┘ │
└─────────────────────────────────────────────────────────┘
                     │ save (CAS _rev)
                     ▼
┌─────────────────────────────────────────────────────────┐
│  page_designs 表                                         │
│  id / site_id / slug / blocks_json / settings_json      │
│  / status / _rev / created_at / updated_at              │
└─────────────────────────────────────────────────────────┘
                     │ render
                     ▼
┌─────────────────────────────────────────────────────────┐
│  PageDesign::render → Blocks::renderDocument            │
│  section/columns 嵌套 + 16 组件 + 自由画布 + 变体       │
└─────────────────────────────────────────────────────────┘
                     │
                     ▼
┌─────────────────────────────────────────────────────────┐
│  前台 /design/{slug} → PublicSite → views/site.php      │
└─────────────────────────────────────────────────────────┘
```

## 数据模型

`page_designs` 表（`migrations/28_page_designs.sql`）：

| 列 | 类型 | 说明 |
|---|---|---|
| id | TEXT PK | `pd_` + 12 hex |
| site_id | TEXT FK | 所属站点 |
| slug | TEXT | URL 段（`/design/{slug}`） |
| blocks_json | TEXT | 整页 block 文档（section/columns/blocks 嵌套 JSON） |
| settings_json | TEXT | 整页设置（noindex/width/gap/margins） |
| status | TEXT | `draft` / `published` / `trashed` |
| _rev | INTEGER | CAS 乐观锁 |
| created_at | TEXT | |
| updated_at | TEXT | |
| deleted_at | TEXT | 软删 |

索引：`ix_page_designs_site(site_id)` / `ux_page_designs_slug(site_id, slug) WHERE deleted_at IS NULL`

## block 文档结构（section/columns/blocks 三层）

```json
{
  "sections": [
    {
      "id": "sec_xxx",
      "type": "section",
      "settings": { "bg": "#f5f5f5", "padding": "60 0", "max_width": 1200 },
      "columns": [
        {
          "id": "col_xxx",
          "width": 1,
          "blocks": [
            { "id": "blk_xxx", "type": "hero", "data": {...}, "style": {...}, "layout": {...} }
          ]
        }
      ]
    }
  ]
}
```

- **section**：全宽容器，可设 `bg` / `padding` / `max_width` / `gap`
- **columns**：section 内分栏（`width` 1-4，按 12 栅格分配），column 内放 blocks
- **blocks**：现有 16 种组件，`style`/`layout` 同 entries._blocks

兼容：`sections` 为 null/空 → 渲染空页面（不报错）。旧数据无 section 概念时，自动包一层单 section + 单 column。

## 设计决策

1. **复用 Blocks::renderDocument**：section/columns 只是包装层，block 渲染完全复用现有 16 组件 + 自由画布 + 变体系统，不重写渲染
2. **section/columns 存 `blocks_json` 而非独立表**：整页设计是站点级文档（单份），不是可复用条目，不需要独立 FK 表
3. **设计器画布复用 blocks.js 沉浸机制**：拖放/缩放/平移/自由定位/全屏 全部复用，新增 section 嵌套层级 + columns 栅格拖拽
4. **全局样式面板绑 Templates SLOTS**：设计器右侧「外观」tab 直接改 12 token，存 `settings_json` 的 `tokens` 字段，渲染时生成 `:root{--t-*}` CSS
5. **不改 entries._blocks**：page-designer 是平行能力，条目正文仍走现有块编辑器

## 前端

- `page_design_edit.php`：三栏画布（左组件库 / 中画布 / 右属性面板），复用 `entry_blocks.php` 的布局
- 画布：`.pd-canvas` 沉浸视口 → `.pd-surface`（transform scale）→ section > columns > blocks 嵌套 DOM
- section 拖拽：HTML5 DnD 重排 section，column 内 blocks 拖拽同 blocks.js
- 组件库：复用 `Blocks::grouped()` 16 组件 + 新增 `section` / `column` 两个结构组件
- 属性面板：选中 section → 改 section 设置；选中 column → 改 width；选中 block → 改 fields/style/layout（复用 blocks.js `renderProps`）
- 全局样式 tab：12 token 控件（color/range/choice）→ 写 `settings_json.tokens`

## 测试

- `tests/page_design_test.php`：
  - CRUD + CAS + 软删
  - section/columns 嵌套渲染（3 层结构）
  - 单 section 单 column 兼容（旧数据）
  - 空 sections 渲染空页
  - 前台 `/design/{slug}` 路由
  - noindex 门控
  - 16 组件在 section 内渲染
  - 自由画布 section 内生效
```

## openspec/changes/page-designer/tasks.md

- Role: tasks
- Source: openspec/changes/page-designer/tasks.md
- Lines: 1-32
- SHA256: 50643b97e8859d204f0f08ace50f7477ba925c0d14d57fa6743c1e47d48ea115

```md
# Tasks: page-designer

## 迁移
- [ ] `migrations/28_page_designs.sql`：`page_designs` 表（id/site_id/slug/blocks_json/settings_json/status/_rev/created_at/updated_at/deleted_at）+ 索引

## PageDesign 类
- [ ] `app/PageDesign.php`：`PageDesign::listOf/create/update/delete/get`（软删 + CAS _rev）
- [ ] `PageDesign::normalizeDoc`：sections/columns/blocks 三层结构校验（section max 100，column 1-4，block max 300/section）
- [ ] `PageDesign::render`：遍历 sections → columns → blocks，复用 `Blocks::renderBlock` + 16 组件 + 自由画布
- [ ] `PageDesign::renderSection/renderColumn`：section 全宽容器 + columns 栅格（width 按 12 栅格分配 %）
- [ ] 兼容：`sections` 为 null → 包一层单 section + 单 column；空 → 渲染空页不报错

## 后台
- [ ] `Admin::pageDesigns`：列表页 + CRUD 路由（`/admin/s/{site}/page-designs`）
- [ ] `views/pages/page_designs.php`：列表 + 新建/删除/启停
- [ ] `Admin::pageDesignEdit`：`/admin/s/{site}/page-designs/{id}/edit` → `page_design_edit.php`
- [ ] `views/pages/page_design_edit.php`：三栏画布（组件库 + section 嵌套画布 + 属性面板）
- [ ] `public/assets/page_design.js`：section/columns 拖拽重排 + blocks 复用 blocks.js 沉浸机制

## 前台
- [ ] `PublicSite::render` 加 `/design/{slug}` 路由（按 Host 定位站点，取 published 设计）
- [ ] `public/index.php` 保留词加 `/design`
- [ ] 渲染走 `Views::render('site', ...)` + `PageDesign::render` 输出 body
- [ ] noindex 门控（`settings_json.noindex` 可配）

## 全局样式
- [ ] 设计器右侧「外观」tab：12 Templates SLOTS 控件 → 写 `settings_json.tokens`
- [ ] `PageDesign::render` 生成 `:root{--t-*}` CSS（复用 `Templates::css`）

## 测试
- [ ] `tests/page_design_test.php`：CRUD + CAS + 嵌套渲染 + 兼容 + 路由 + noindex + 自由画布（~15 项）
- [ ] 回归 `migrate_test` / `layout_test` / `i18n_test`
```

