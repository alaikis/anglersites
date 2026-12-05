# Impetus Design Handoff

- Change: block-editor-design-mode
- Phase: design
- Mode: compact
- Context hash: 3debfa16711e6f4628d99c2828dffdf64018fcd3c0ce3f449f9f6c8ea29d7b8e

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/block-editor-design-mode/proposal.md

- Source: openspec/changes/block-editor-design-mode/proposal.md
- Lines: 1-42
- SHA256: a19ea6769667710812364a65cf1139d1ee7cde4af9702b9b95e54772ec44a9a7

```md
# 提案：块编辑器沉浸画布 + Wix 式 Design 模式（逐块设计）

## 背景

现状（代码核查）：
- 块编辑器套在**后台外壳**（顶栏+左导航），画布只渲染块本身（`Blocks::renderBlock`），**不显示站点页头/页脚/主题框架**；整页 layout 仅在预览 iframe 可见。
- **无独立 Design 模式**：样式分两层——全局主题令牌（`Templates::SLOTS`）+ 少量按块字段（align/size/style/背景图），无"选中块→统一设计面板"。
- `Blocks::normalize` 仅保留 `id/type/data(/note)`，会**丢弃**自定义 `style`；`Blocks::renderDocument` 是前台块渲染入口，可用于包裹层注入样式。

## 目标

1. **沉浸画布**：进入块编辑时隐藏后台侧栏/顶栏，画布外围渲染**站点页头/页脚/主题框架**（用站点 `Templates::active()` 的 tokens/CSS），块在真实页面框架内编辑。
2. **Wix 式 Design 模式**：右侧面板提供**「内容 / 设计」切换**；「设计」标签逐块设置：背景色、文字色、字号、字体、行高、内边距、外边距、圆角、最大宽度、对齐。改动**即时应用到画布**，保存后**前台生效**。
3. **按块样式存储**：块新增可选 `style` 对象（`Blocks::normalize` 保留并净化）；`Blocks::renderDocument` 为每块包裹应用样式；前台渲染一致。

## 非目标

- 不做自由画布/绝对定位拖拽到任意坐标（保持流式块栈 + 拖拽排序）。
- 不做块内**子元素**级细粒度样式（仅块级整体样式）。
- 不改块数据结构核心（`style` 为可选附加键）；不动前台渲染引擎架构。

## 方案要点

- **存储**：`Blocks::normalize` 增加 `'style' => Self::cleanStyle($raw['style'] ?? [])`（白名单键 + 值校验：颜色/尺寸/枚举），无则空。
- **前台**：`Blocks::renderDocument` 对每块输出包裹 `<div class="blk-wrap" data-blkref style="…">…</div>`，样式由 `styleToCss($block['style'])` 生成（背景/颜色/字号/字体/行高/内边距/外边距/圆角/最大宽度/文本对齐）。
- **编辑画布**：`.blk-node`/`.blk-node-visual` 应用同一 `styleToCss` → 即时可见；右栏「设计」面板修改即写入块隐藏输入 `blocks[uid][style][key]` 并更新包裹层 style（无需重渲染）。
- **沉浸**：块编辑页加 `body.blk-immersive`（CSS 隐藏 `.sidebar/.topbar`、`.main` 全宽）；画布上方渲染站点页头（品牌+菜单）与页脚（用 tokens），形成"站点框架 + 块画布"。
- **右栏标签**：内容（现有字段镜像）/ 设计（样式面板）；窄屏抽屉。

## 影响

- **视图/前端**：`entry_blocks.php`（沉浸框架 + 右栏标签 + 设计面板 + node 包裹样式）、`blocks.js`（设计面板生成/同步、标签切换、沉浸切换）、`app.css`。
- **Blocks**：`normalize` 保留 style、新增 `cleanStyle`/`styleToCss`、`renderDocument` 包裹。
- **数据**：块 `style` 为可选附加键；无 DB schema 变更（存于块文档 JSON）。
- **安全**：style 值白名单/枚举校验（防 CSS 注入）；颜色用 `#hex` 正则；尺寸限范围。

## 验收

- 进入块编辑为沉浸模式：后台侧栏隐藏，画布外围显示站点页头/页脚；离开恢复后台外壳。
- 选中块→「设计」标签可调 背景/文字色/字号/字体/行高/内边距/外边距/圆角/最大宽度/对齐，画布即时变化，保存后前台一致。
- 复杂块/普通块样式互不影响；清空样式恢复默认。
- 全量测试通过，现有块渲染/预览/分身/AI 不回归。
```

## openspec/changes/block-editor-design-mode/design.md

- Source: openspec/changes/block-editor-design-mode/design.md
- Lines: 1-57
- SHA256: bfe8de88e4ff9df3b57a7e2093a22c02b9840489b133c835a2687cb28c9d7119

```md
# 设计：块编辑器沉浸画布 + Wix 式 Design 模式

## 总体

在现有块编辑器（真实渲染画布 + 右栏）上：① 进入即沉浸（隐藏后台 chrome，画布外包站点页头/页脚/主题框架）；② 右栏加「内容/设计」标签，设计面板逐块设置样式并即时生效；③ 块 `style` 可选存储、`renderDocument` 包裹应用、前台一致。

## 1. 块样式模型（Blocks）

- `Blocks::normalize`：`$block['style'] = self::cleanStyle($raw['style'] ?? [])`（空则不写或写空对象）。
- `cleanStyle(array $in): array` 白名单：
  - `bg`,`color`：`#rgb/#rrggbb`（正则）。
  - `font_size`（12–72px）、`line_height`（1.0–2.5）、`padding`/`margin`（0–120px）、`radius`（0–48px）、`max_width`（320–1400px）。
  - `font_family`：`sans|serif|mono`；`align`：`left|center|right`。
- `styleToCss(array $style): string`：拼 `background-color/color/font-size/line-height/padding/margin/border-radius/max-width/text-align/font-family`（仅安全键、数值带 px、枚举映射），返回内联 CSS 串（已净）。
- `renderDocument`：每块输出包裹 `<div class="blk-wrap" data-blkref="id" style="{styleToCss}">` + renderBlock + `</div>`；无 style 时 style 为空。

## 2. 编辑器画布即时应用

- 每块 `.blk-node`（或 `.blk-node-visual`）`style` 绑定 `styleToCss(block.style)`；块卡内新增隐藏输入 `blocks[uid][style][key]`（值来自 style）。
- 右栏「设计」面板控件改变 → 更新隐藏输入 + 立即把对应 CSS 应用到该 `.blk-node-visual`（无需服务端重渲染）。
- 保存：沿用 `entryBlocksSave`（`Blocks::normalizeDocument` 保留 style）。

## 3. 右栏「内容/设计」标签

- 标签切换：内容（现有字段镜像）/ 设计（样式面板）。
- 设计面板字段：背景色、文字色、字号、字体、行高、内边距、外边距、圆角、最大宽度、对齐。控件与 `style[key]` 命名对齐。
- 清空=用默认。

## 4. 沉浸画布

- 块编辑页渲染时：`body` 加 `blk-immersive`（CSS：隐藏 `.sidebar`、`.topbar`；`.main` 全宽 padding 调整）；画布上方注入**站点页头**（品牌+菜单，取 `Templates::tokens` 与 `Render::menu`），下方注入**页脚**（footer_text token）。
- 退出（切到其它后台页）自然移除。
- 预览 iframe 仍保留（整页真实主题）。

## 5. 安全/约束

- 样式值白名单校验（颜色正则、数值范围、枚举），防 CSS 注入；`styleToCss` 只输出受控键。
- 无 DB schema 变更（style 存块文档 JSON）；体积上限沿用 `MAX_BYTES`。

## 数据流

右栏设计改动 → 隐藏输入 `blocks[uid][style][*]` + 即时 CSS → 保存 normalizeDocument（保留/净化 style）→ 前台 renderDocument 包裹应用。

## 测试

- `tests/blocks_design_test.php`：
  - `cleanStyle` 白名单（非法颜色/越界数值被拒/裁剪）；`styleToCss` 输出受控、无注入。
  - `normalizeDocument` 保留 style、丢弃非法。
  - `renderDocument` 输出含 `blk-wrap` + 应用样式（样例）。
  - 前端/视图源码断言：沉浸 body class、右栏内容/设计标签、设计面板控件、`styleToCss`、`data-immersive`。
- 回归：blocks_wysiwyg / blocks_editor / preview / access。

## 权衡

- 包裹层注入样式（而非改每个 renderBlock 分支）：统一、风险低。
- 沉浸用 CSS class 隐藏后台 chrome + 注入站点页头/页脚：不改后台外壳结构。
- 仅块级样式（非子元素）：契合现有块结构与预算。
```

## openspec/changes/block-editor-design-mode/tasks.md

- Source: openspec/changes/block-editor-design-mode/tasks.md
- Lines: 1-34
- SHA256: 106d9534b6e6496482024885fc7e67d2fdae8713a799d2b17834d98f71cd235d

```md
# 任务：块编辑器沉浸画布 + Wix 式 Design 模式

> 每任务验收后勾选并补证据。优先样式模型与前台一致，再做画布即时与沉浸。

## S. 样式模型

- [ ] **S1 块 style 存储与净化**
  - `Blocks::normalize` 保留 `style`；新增 `cleanStyle`（白名单：bg/color `#hex`、font_size/line_height/padding/margin/radius/max_width 范围、font_family/align 枚举）；`styleToCss` 输出受控内联样式。
  - 验收：`blocks_design_test` 断言非法被拒/裁剪、styleToCss 无注入。

- [ ] **S2 前台包裹应用**
  - `renderDocument` 每块包裹 `<div class="blk-wrap" data-blkref style="...">`。无 style 输出空。
  - 验收：渲染含 blk-wrap 且应用样例样式；回归前台不破。

## C. 编辑器画布即时

- [ ] **C1 画布节点样式 + 隐藏输入**
  - `.blk-node-visual` 绑定 `styleToCss(block.style)`；块卡加隐藏 `blocks[uid][style][key]`。
  - 验收：保存带 style 的块，前台一致。

- [ ] **C2 右栏「内容/设计」标签 + 设计面板**
  - 右栏标签切换；设计面板控件（背景/文字色/字号/字体/行高/内边距/外边距/圆角/最大宽度/对齐）→ 改隐藏输入 + 即时应用 CSS。
  - 验收：改样式画布即时变化；切块加载对应值；清空恢复默认。

## M. 沉浸画布

- [ ] **M1 沉浸 body + 站点框架**
  - 块编辑页 body 加 `blk-immersive`（隐藏 sidebar/topbar、main 全宽）；画布上注入站点页头（品牌+菜单）、下注入页脚（footer token）。
  - 验收：进入为沉浸，离开恢复；页头/页脚按站点 tokens 呈现。

## T. 测试与回归

- [ ] **T1 `tests/blocks_design_test.php`**：cleanStyle/styleToCss/normalizeDocument 保留/ renderDocument 包裹 / 视图-前端源码断言（沉浸 class、标签、设计控件、styleToCss）。
- [ ] **T2 回归**：blocks_wysiwyg/blocks_editor/preview/access 全绿；`php -l`/`node --check`。
```

## openspec/changes/block-editor-design-mode/specs/block-editor-design/spec.md

- Source: openspec/changes/block-editor-design-mode/specs/block-editor-design/spec.md
- Lines: 1-40
- SHA256: 5c5567db1e03ad38edc00064aa7aec6f2449b9d5ba15cf257cff0c0bd43181ee

```md
# block-editor-design delta spec

## ADDED Requirements

### Requirement: 块支持逐块设计样式
块编辑器 SHALL 允许为每个块设置设计样式（背景色、文字色、字号、字体、行高、内边距、外边距、圆角、最大宽度、对齐）；样式 MUST 经白名单校验存储于块（`style`），非法值 MUST 被拒绝/裁剪。块样式 MUST 在前台渲染时生效。

#### Scenario: 设置并前台生效
- **WHEN** 为某块设置背景色/字号/内边距等并保存
- **THEN** 该块前台渲染应用该样式
- **AND** 其它块不受影响

#### Scenario: 非法样式被拒
- **WHEN** 提交非法颜色或越界数值
- **THEN** 该值被拒绝或裁剪为安全范围内

### Requirement: 右栏内容/设计模式
块编辑器右栏 SHALL 提供「内容 / 设计」切换；「设计」标签 SHALL 展示选中块的样式控件，修改 MUST 即时反映到画布并随保存持久化。

#### Scenario: 即时预览
- **WHEN** 在设计标签修改某块样式
- **THEN** 画布中该块即时变化（无需重新加载）

### Requirement: 沉浸式编辑画布
块编辑器 SHALL 在沉浸模式下隐藏后台侧栏与顶栏，并在画布外围显示站点页头/页脚（基于站点主题），使块在真实页面框架内编辑；离开编辑页 MUST 恢复后台外壳。

#### Scenario: 进入沉浸
- **WHEN** 打开某条目的块编辑
- **THEN** 后台侧栏/顶栏隐藏，画布外围显示站点页头/页脚

#### Scenario: 离开恢复
- **WHEN** 离开块编辑页
- **THEN** 后台外壳恢复

### Requirement: 样式安全
样式值 MUST 经白名单校验并以受控字段输出，MUST NOT 允许注入任意 CSS。

#### Scenario: 防注入
- **WHEN** 样式值包含脚本/任意 CSS 片段
- **THEN** 被过滤，仅受控键与安全值输出
```

