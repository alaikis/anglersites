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
