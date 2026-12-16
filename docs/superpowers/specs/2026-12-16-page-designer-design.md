---
impetus_change: page-designer
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-16-page-designer
status: final
---

# Design Doc: 整页可视化设计器（page-designer）

## 意图

让用户在画布上拖拽 section/容器、调全局样式、管 header/footer，所见即所得出活。不局限于条目正文（entries._blocks），而是**整页**设计。

## 目标

1. 站点级整页设计：`page_designs` 表，一个站可多份设计
2. 后台设计器画布：三栏（组件库 / section 嵌套画布 / 属性面板），复用 blocks.js 沉浸机制
3. section > columns > blocks 三层嵌套：section 全宽容器，columns 12 栅格分栏，blocks 复用 16 组件
4. 全局样式面板：绑 Templates 12 SLOTS，改整页 token
5. 前台 `/design/{slug}` 路由渲染（noindex 可配）
6. 不影响现有 `entries._blocks` / `portableText` / 模板骨架 / 16 组件

## 非目标

- 不做 AI 自动生成整页设计（AI 另开变更）
- 不做多法域/多语言整页版本（i18n 另开）
- 不做移动端独立设计（响应式靠 CSS 媒体查询 + 现有 device preview）
- 不做拖拽 section 间 blocks 自动对齐参考线（8-unit snap 已够用）

## 数据模型

### page_designs 表（migrations/28_page_designs.sql）

```sql
CREATE TABLE IF NOT EXISTS page_designs (
  id            TEXT PRIMARY KEY,          -- pd_ + 12 hex
  site_id       TEXT NOT NULL,
  slug          TEXT NOT NULL,            -- URL 段 /design/{slug}
  name          TEXT DEFAULT '',          -- 设计名称
  blocks_json   TEXT NOT NULL DEFAULT '{}', -- section/columns/blocks 文档
  settings_json TEXT NOT NULL DEFAULT '{}', -- {noindex, tokens, width, gap}
  status        TEXT NOT NULL DEFAULT 'draft', -- draft/published/trashed
  _rev          INTEGER NOT NULL DEFAULT 1, -- CAS
  created_at    TEXT NOT NULL,
  updated_at    TEXT NOT NULL,
  deleted_at    TEXT
);
CREATE INDEX IF NOT EXISTS ix_page_designs_site ON page_designs(site_id);
CREATE UNIQUE INDEX IF NOT EXISTS ux_page_designs_slug ON page_designs(site_id, slug) WHERE deleted_at IS NULL;
```

### blocks_json 结构（三层）

```json
{
  "sections": [
    {
      "id": "sec_a1b2c3d4e5f6",
      "settings": { "bg": "#f5f5f5", "padding": "60 0", "max_width": 1200, "gap": 16 },
      "columns": [
        { "id": "col_a1b2", "width": 1, "blocks": [
          { "id": "blk_a1b2", "type": "hero", "data": {"title": "..."}, "style": {}, "layout": {} }
        ]}
      ]
    }
  ]
}
```

- section：全宽容器，`settings` 可设 `bg`/`padding`/`max_width`/`gap`
- column：`width` 1-4（按 12 栅格：1=3/12, 2=6/12, 3=9/12, 4=12/12）
- blocks：复用 16 组件 + `style`/`layout`（同 entries._blocks）

兼容：`sections` 为 null/空 → 渲染空页。旧数据无 section → 自动包一层单 section + 单 column。

## 渲染管线

```
PageDesign::render(doc, siteId)
  → 遍历 sections
    → 每 section: <section class="pd-section" style="bg/padding/max-width">
      → 遍历 columns
        → 每 column: <div class="pd-col pd-col--{width}">
          → 遍历 blocks
            → Blocks::renderBlock(block)（复用 16 组件 + 自由画布 + 变体）
```

- 自由画布：section 内任一 block `layout.mode === 'free'` → section 容器 `position:relative` + 计算 min-height（复用 `Blocks::freeDocHeight`）
- 窄屏：纯 CSS `@media(max-width:640px)` 强制 column 堆叠 + free blocks 回 static（复用现有 app.css 规则）

## 全局样式

`settings_json.tokens` 存 12 SLOTS 值，渲染时生成 `:root{--t-*}` CSS（复用 `Templates::css` 的 token→CSS 逻辑）。设计器「外观」tab 直接改 token → 写 `settings_json.tokens` → 预览即时刷新。

## 后台设计器

`/admin/s/{site}/page-designs/{id}/edit` → `views/pages/page_design_edit.php`

三栏画布（复用 `entry_blocks.php` 布局）：
- 左：组件库（`Blocks::grouped()` 16 组件 + `section`/`column` 结构组件）
- 中：section > columns > blocks 嵌套画布（沉浸模式：缩放/平移/全屏）
- 右：属性面板（选中 section → 改 settings；选中 column → 改 width；选中 block → 改 fields/style/layout；「外观」tab → 12 token）

`public/assets/page_design.js`（~600 行，基于 blocks.js 扩展）：
- section 拖拽重排（HTML5 DnD）
- column 内 blocks 拖拽（复用 blocks.js）
- 新增 section/column 按钮
- 自由画布 + 缩放/平移（复用 blocks.js 沉浸机制）
- 全屏模式（复用 blocks.js）

## 前台路由

`PublicSite::render` 加 `/design/{slug}` 分支：
- 按 Host 定位站点 → 取 `page_designs` 中 `status='published'` + `slug` 匹配
- 无匹配 → 404
- `noindex` 门控（`settings_json.noindex` 或 全局）
- body 走 `PageDesign::render` 输出
- 走 `Views::render('site', ...)` 组装（header/footer/SEO 同现有前台）

`public/index.php` 保留词加 `/design`。

## 测试策略

`tests/page_design_test.php`（~15 项）：
1. CRUD + CAS + 软删
2. section/columns 嵌套渲染（3 层）
3. 单 section 单 column 兼容（旧数据）
4. 空 sections 渲染空页
5. 前台 `/design/{slug}` 路由（200 / 404）
6. noindex 门控
7. 16 组件在 section 内渲染
8. 自由画布 section 内生效
9. 窄屏 column 堆叠（CSS 媒体查询）

回归：`migrate_test` / `layout_test` / `i18n_test` / `menus_test`

## 风险

- `page_design.js` 复用 blocks.js 时需隔离作用域（IIFE），避免全局变量冲突
- section 嵌套 DOM 较深，渲染性能（block max 300/section × section max 100 = 30000 节点上限，实际远低于）
- 全局样式改 token 即时刷新需 debounce（复用 template_edit.php 的 iframe reload 机制）
