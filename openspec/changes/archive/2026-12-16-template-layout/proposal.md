# Proposal: template-layout

## Problem

Mercari 着陆页场景需「页面级 layout」：hero 分栏 / 特性网格 / CTA 区块编排。当前块只能纵向堆叠（除 free 画布），**无页面骨架预设**——模板层（`Templates`）只管观感 token（主色/字体/卡片），不管内容区分栏。

## Goals

1. 模板层加 **layout 预设**：`hero-split`（双栏 hero）/ `feature-grid`（特性卡网格）/ `cta-band`（通栏 CTA）/ `default`（纵向堆叠，兼容）
2. 条目 `data` 可选 `layout` 键指定页面骨架；`Render` 按预设套分栏结构
3. 块仍可自由组合进各栏（块 layout free 画布已支持坐标）
4. 兼容：条目无 `layout` 键 → 走原纵向堆叠（零回归）

## Non-Goals

- 不做可视化拖拽画布（块 free 画布已有，页面 layout 是预设选择非自由拖拽）
- 不改模板 token 机制（观感不变，layout 只管结构）

## Scope

- 迁移 `24_template_layout.sql`：`templates` 表加 `layout` 列（TEXT，默认 'default'）
- `Templates` 类：`layoutPresets()` 返回预设清单 + `create/update` 接受 `layout` 参数
- `Render.php`：渲染条目时按 `data.layout`（或模板 layout）套骨架（分栏 HTML 结构）
- `views/pages/entry_blocks.php`：布局选择器（预设 radio）
- 测试 `tests/layout_test.php`：预设套骨架 + 兼容（无 layout 键）

## Success

- 建 Mercari 着陆页：选 `hero-split` 预设 → 左文案右图分栏，特性区 `feature-grid`，底部 `cta-band`
- 条目无 layout 键 → 原纵向堆叠（回归零影响）
