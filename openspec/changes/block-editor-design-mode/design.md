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
