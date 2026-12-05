---
impetus_change: block-editor-design-mode
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-06-block-editor-design-mode
status: final
---

# 技术设计：块编辑器沉浸画布 + Wix 式 Design 模式

> canonical spec = `openspec/changes/block-editor-design-mode/specs/block-editor-design/spec.md`。

## 意图

块编辑器进入即**沉浸**（隐藏后台 chrome，画布外包站点页头/页脚/主题框架）；右栏「内容/设计」标签，**设计面板逐块设样式**并即时生效；块 `style` 可选存储、前台一致。

## 约束

- 无 DB schema 变更（style 存块文档 JSON）；样式值白名单（`#hex`、数值范围、枚举），防 CSS 注入。
- 保持流式块栈（非自由画布）；仅块级样式（非子元素）。

## 1. Blocks 样式模型
- `normalize`：保留 `style`（`cleanStyle`）。
- `cleanStyle($in)`：`bg/color` `#rgb|#rrggbb`；`font_size` 12–72、`line_height` 1.0–2.5、`padding/margin` 0–120、`radius` 0–48、`max_width` 320–1400；`font_family` sans|serif|mono；`align` left|center|right。非法丢弃。
- `styleToCss($style)`：输出 `background-color/color/font-size/line-height/padding/margin/border-radius/max-width/text-align/font-family`（受控键、数值 px、枚举映射）。
- `renderDocument`：每块 `<div class="blk-wrap" data-blkref="{$id}" style="{styleToCss}">` + renderBlock + `</div>`；空 style 空串。

## 2. 编辑器画布即时
- `.blk-node-visual` 的 style 绑定块的 `styleToCss`；块卡加隐藏输入 `blocks[uid][style][key]`（从 style 值）。右栏设计控件改动 → 更新隐藏输入 + 立即把对应 CSS 应用到该 `.blk-node-visual`。
- 保存沿用 `entryBlocksSave`（normalizeDocument 保留 style）。

## 3. 右栏「内容 / 设计」标签
- 内容：现有字段镜像。设计：样式面板（背景色/文字色/字号/字体/行高/内边距/外边距/圆角/最大宽度/对齐）。控件 name 对齐 `blocks[uid][style][key]`。

## 4. 沉浸画布
- 块编辑页渲染：`body` 加 `blk-immersive`（CSS 隐藏 `.sidebar`/`.topbar`，`.main` 全宽）；画布上方注入站点页头（品牌 + `Render::menu`），下方注入页脚（`footer_text` token）；样式取自 `Templates::active()` tokens/CSS。
- 离开页面自然恢复。

## 5. 安全
- `cleanStyle`/`styleToCss` 仅受控键与校验值；不拼接用户任意 CSS。

## 测试
- `tests/blocks_design_test.php`：cleanStyle 白名单、styleToCss 无注入、normalizeDocument 保留/reject、renderDocument 包裹+样式、视图/前端源码断言（immersive class、内容/设计标签、设计控件、styleToCss）。
- 回归：blocks_wysiwyg / blocks_editor / preview / access。

## 权衡
- 包裹层注入样式（不改每个 renderBlock 分支）统一低风险。
- 沉浸用 CSS class + 注入站点头/脚（不改后台外壳结构）。
