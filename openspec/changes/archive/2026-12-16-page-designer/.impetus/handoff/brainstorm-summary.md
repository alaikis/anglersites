# Brainstorm Summary: page-designer

确认日期：2026-12-16

## 方案

**Approach B：独立 page_designs 表 + 复用 Blocks 渲染**

- `page_designs` 表（站点级，`site_id`/`slug`/`blocks_json`/`settings_json`/`status`/`_rev`/`deleted_at`）
- `blocks_json` 存 section > columns > blocks 三层嵌套
- 渲染复用 `Blocks::renderBlock`（16 组件 + 自由画布 + 变体），section/columns 只是 CSS 包装层
- 设计器 JS 基于 `blocks.js` 扩展（拖放/缩放/平移/全屏继承，新增 section 嵌套 + columns 栅格拖拽）
- 前台 `/design/{slug}` 独立路由，不影响现有 `/post`/`/` 和 `entries._blocks`
- 全局样式面板绑 `Templates::SLOTS` 12 token，存 `settings_json.tokens`

## 关键取舍

1. **不扩 entries._blocks**：整页设计是站点级文档（一个站多份），条目级 `_blocks` 数据模型不匹配
2. **section/columns 存 blocks_json 而非独立表**：整页设计是单份文档，不需要独立 FK
3. **复用 Blocks::renderBlock**：不重写 16 组件渲染，section/columns 只是包装层
4. **设计器画布复用 blocks.js**：拖放/缩放/平移/全屏 全部继承，只新增 section 嵌套 + column 栅格

## 测试策略

`tests/page_design_test.php` ~15 项：CRUD + CAS + 嵌套渲染（3 层）+ 单 section 兼容 + 空 sections + 路由 + noindex + 16 组件 + 自由画布

## Spec Patches

无（纯新增能力，不改现有 spec 的 REQUIREMENT）
