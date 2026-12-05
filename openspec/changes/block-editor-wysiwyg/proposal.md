# 提案：块编辑器升级为可视化画布（WP/Wix 式）+ 内联组件分身 + AI 协助

## 背景

现状（代码核查）：
- 块编辑器是**后台表单式三栏**：左组件库 / 中块卡片（行内字段）/ 右属性栏；编辑与前台预览分离，**没有**在真实外观上做可视编辑与浮层工具栏。
- 块渲染有服务端能力：`Blocks::renderBlock()/renderDocument()`（出真实 HTML）、`Blocks::documentOf()/saveDocument()`（读写）、`Blocks::applyVariant()`（分身）。
- 「组件分身」是**能用的表单**（新建/启停/删除 + 条件 + 替换 payload），但被大量说明性文案与空态提示包围，位于页底。
- AI 已有：`entryBlocksAi`(整页大纲)、`blockAiRewrite`(块改写)、`blockAiApply`，但隐藏/受限。

## 目标

1. **可视化编辑画布（Elementor/Wix 式）**：编辑区以**真实块渲染**呈现（复用 `Blocks::renderBlock`），块悬浮即显**浮动工具条**（上/下移、克隆、删除、分身、AI）；属性面板浮动/停靠；提供**整页预览**（复用 `/preview` iframe，在真实主题下查看）。块仍为流式栈（拖拽排序），不做自由绝对定位。
2. **组件分身 → 真实内联面板**：选中块后就地打开面板——条件构建器（访客维度）+ 替换内容 + **命中预览**，直接增改/启停/删除；**移除说明性文案与空态提示**，改为可用 UI。
3. **AI 协助（四件套）**：① 生成块（提示词→服务端渲染预览→插入）② 改写选中块（已有，提升可见性）③ 建议分身（AI 生成条件+替换文案，一键应用）④ 整页大纲（已有，提升可见性）。统一入口（选中块浮动工具条的 AI、顶部 AI 面板）。

## 非目标

- 不做自由画布/绝对定位（保持流式块栈 + 拖拽排序）。
- 不做 iframe 内直接编辑真实站点（用服务端渲染画布 + 预览 iframe）。
- 不改块数据结构与 variants 存储语义；不重写前台渲染引擎。

## 方案要点

- 画布：`.blk-canvas` 内每块用 `Blocks::renderBlock($block,$ctx)` 渲染真实 HTML（外层包裹可选中容器 `data-ref`），hover/选中显示浮动工具条；新增块经组件库插入并服务端渲染。
- 属性面板：浮动/停靠（右栏或浮层），点选块加载其字段（沿用 `partial/block_field` 名称 `blocks[uid][data][key]` 保证提交完整）。
- 整页预览：`<iframe src="/preview/{slug}/{entryPath}?sign=...">` 复用签名预览，真实主题下查看；画布与 iframe 可切换。
- 内联分身面板：选中块 → 面板展示该块 variants（来自注入 JSON）+ 新建/启停/删除（复用 `POST /blocks/variants/*`）+ 命中（复用只读 `GET /blocks/variants/preview`）；去说明文案。
- AI：新增/复用端点——生成块（`POST .../blocks/ai/generate` 返回渲染 HTML+块数据）、建议分身（`POST .../blocks/variants/ai-suggest` 返回条件+payload）、改写（已有 `blockAiRewrite`）、大纲（已有 `entryOutline`）；前端在浮动工具条/面板接入。

## 影响

- **视图/前端**：`entry_blocks.php` 重构为画布 + 浮动工具条 + 浮动属性/分身面板；`blocks.js`/`app.css` 大改；新增 AI/分身面板交互。
- **控制器/路由**：新增 AI 生成块、AI 建议分身等端点（复用 AI 服务 `Ai`）。
- **安全**：块 HTML 由服务端 `renderBlock` 出（已净化）；AI 返回内容经 `Blocks::cleanPayload`/`Render::sanitizeHtml`；CSRF 沿用。
- **数据**：无 schema 变更（复用 blocks 文档与 variants）。

## 验收

- 画布内块以真实外观显示；hover/选中出现浮动工具条；可新增/拖拽排序/克隆/删除，保存后前台一致。
- 选中块可就地配置分身（条件+替换+命中预览），无说明性文案；命中前台按条件替换。
- 整页预览 iframe 在真实主题下展示当前草稿/线上。
- AI：生成块可预览并插入；改写选中块生效；建议分身可一键采用；整页大纲可用。
- 全量测试通过，现有能力不回归。
