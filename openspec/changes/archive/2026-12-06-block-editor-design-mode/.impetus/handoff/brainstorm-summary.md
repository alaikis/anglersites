---
impetus_change: block-editor-design-mode
role: technical-design
canonical_spec: openspec
---

# 技术设计：块编辑器沉浸画布 + Wix 式 Design 模式

（见 canonical spec 与 proposal/design；本文为实现设计要点。）

- 块 `style` 可选：`Blocks::cleanStyle` 白名单 + `styleToCss`；
- `renderDocument` 用 `blk-wrap` 包裹应用；
- 画布 `.blk-node-visual` 即时应用；右栏「内容/设计」；
- 沉浸 `body.blk-immersive` + 站点页头/页脚注入；
- 测试 `blocks_design_test`。
