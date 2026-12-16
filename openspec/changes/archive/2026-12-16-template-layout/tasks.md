# Tasks: template-layout

## 迁移
- [x] `migrations/24_template_layout.sql`：`templates` 表加 `layout` 列（default/hero-split/feature-grid/cta-band）

## 模板核心
- [x] `Templates::create/update` 接受 `layout` 参数
- [x] `Templates::normalizeLayout` + `Templates::layoutPresets` 辅助方法

## 渲染
- [x] `Render::applyLayout`：按条目 `data.layout`（或模板 `layout`）套分栏骨架
- [x] `default` 原样返回（兼容零回归）
- [x] hero-split / feature-grid / cta-band 分栏布局

## MCP
- [x] MCP `template_create/update` 加 `layout` 参数
- [x] `skills.md` 5.3 节文档

## 测试
- [x] `tests/layout_test.php`：layout 预设 / 渲染骨架 / default 兼容 / 非法值回落（12/12）
- [x] 回归 `migrate_test`（34/34）
