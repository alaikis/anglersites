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
