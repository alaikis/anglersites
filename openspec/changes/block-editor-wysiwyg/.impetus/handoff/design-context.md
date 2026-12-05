# Impetus Design Handoff

- Change: block-editor-wysiwyg
- Phase: design
- Mode: compact
- Context hash: a3dfcd7f4a3c41f905ce52b78800ffc6aea729dcc023f08d0880cc8f86d70bdb

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/block-editor-wysiwyg/proposal.md

- Source: openspec/changes/block-editor-wysiwyg/proposal.md
- Lines: 1-44
- SHA256: 2cc50ce373c6a22c71e5b295fb221f56e9b2c19f5f64f41e7b9014e6849a1627

```md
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
```

## openspec/changes/block-editor-wysiwyg/design.md

- Source: openspec/changes/block-editor-wysiwyg/design.md
- Lines: 1-56
- SHA256: 17d73a2f47a6ef04fa226583d980f67f024d49736bb72265ce693f2b37bd319e

```md
# 设计：块编辑器可视化画布 + 内联分身 + AI

## 总体

把 `entry_blocks.php` 从“表单卡片列表”升级为“真实渲染画布 + 浮动工具条/属性面板 + 内联分身 + AI”，复用服务端渲染 `Blocks::renderBlock` 与既有 variants/AI 能力。保持块为流式栈（拖拽排序），不做自由绝对定位。

## 1. 画布（真实渲染）

- 每块容器：`<article class="blk-node" data-ref data-uid>` 内放 `Blocks::renderBlock($block, $ctx)` 的真实 HTML（服务端已净化）。
- hover/选中：浮层工具条（拖动排序、上/下移、克隆、删除、分身、AI），绝对定位于该块右上角（`position:absolute`，画布 `position:relative`）。
- 新增：左组件库点击 → 追加块 → 服务端渲染该块 HTML 插入画布。
- 提交：保留隐藏输入 `blocks[uid][id/type/data]`（每块内），DOM 顺序=提交顺序；属性面板编辑写回隐藏输入（沿用 `partial/block_field` 名称）。
- 与前端一致：画布用站点 `Templates::active()` 的 tokens/CSS 作为作用域样式，尽量接近真实外观；另提供“整页预览”切换。

## 2. 属性面板（浮动/停靠）

- 点选块：面板（右栏停靠或浮层）渲染该块字段（`partial/block_field`，同名输入）；实时写回块内隐藏输入。
- 收起/展开、窄屏抽屉。

## 3. 整页预览（iframe）

- 切换“编辑/预览”：`<iframe src="/preview/{slug}/{entryPath}">`（复用签名预览 `Preview::attach`），在真实主题下看草稿/线上；`entryPath` 由集合 url_pattern 推导。

## 4. 内联组件分身（去文案）

- 选中块 → 面板“分身”区：列出该块 variants（注入 JSON），提供新建/启停/删除（复用 `POST /blocks/variants/save|{id}/toggle|{id}/delete`）+ 命中状态（只读 `GET /blocks/variants/preview`）。
- 新建用内联表单（目标块预填当前 ref、名称、条件构建器、替换 payload），**移除**“这个页面还没有组件分身 / 先把块加到页面…”等说明性 `<p>`，改为可用控件与空态一行操作。

## 5. AI 协助（四件套）

- **生成块**：新端点 `POST /admin/s/{site}/entries/{id}/blocks/ai/generate`（body: prompt、type?）→ 调 `Ai` 生成块 payload → `Blocks::cleanPayload` → 返回 `{block, html}`（`renderBlock` 预览）→ 前端确认后插入。
- **改写选中块**：复用 `blockAiRewrite`（润色/扩写/精简/校对/语气/翻译），提到浮动工具条。
- **建议分身**：新端点 `POST /admin/s/{site}/blocks/variants/ai-suggest`（body: ref、目标/受众提示）→ 返回建议条件+替换文案 → 前端预填分身表单，一键保存（复用 `blockVariantSave`）。
- **整页大纲**：复用 `entryOutline`，入口放顶部 AI 面板。
- 统一 AI 入口：选中块工具条“AI”菜单 + 顶部“AI 面板”。

## 6. 约束

- 块 HTML 由 `Blocks::renderBlock` 服务端出（已净化）；AI 输出经 `Blocks::cleanPayload`/`Render::sanitizeHtml`；所有插值 `Str::h()`；CSRF 沿用。
- 无 schema 变更。

## 测试策略

- `tests/blocks_wysiwyg_test.php`：
  - 画布渲染：`Blocks::renderBlock` 对样例块输出含预期片段；块容器带 `data-ref`。
  - 保存顺序=DOM 顺序（沿用序列化）。
  - 内联分身端点复用 + 命中预览只读。
  - AI 生成块端点：mock `Ai` 返回 → 经 `cleanPayload` → 返回 html（不落库）。
  - AI 建议分身：返回结构含 conditions/payload。
- 回归：现有 blocks/collections/variant/preview/access。

## 权衡

- 选“服务端渲染画布”而非 iframe 内直接编辑：复用 `renderBlock`、避免 postMessage 复杂桥接；真实主题外观由“整页预览 iframe”补足。
- 保持流式块栈（非自由画布）：符合现有数据结构与排序语义，风险低。
- AI 端点统一走 `Ai`，前端只负责预览/确认/插入。
```

## openspec/changes/block-editor-wysiwyg/tasks.md

- Source: openspec/changes/block-editor-wysiwyg/tasks.md
- Lines: 1-51
- SHA256: 9e2d0a44e829c6ccd6a3275684d33c58bda1ee309cd7283cc3e57e970495ecbf

```md
# 任务：块编辑器可视化画布 + 内联分身 + AI

> 每任务验收后勾选并补证据。大改造，优先画布与提交正确性。

## C. 可视化画布

- [ ] **C1 真实渲染画布**
  - `.blk-canvas` 每块用 `Blocks::renderBlock($block,$ctx)` 渲染真实 HTML，外层 `article.blk-node[data-ref]`；新增块经组件库插入并服务端渲染；保留隐藏输入 `blocks[uid][...]`，DOM 顺序=提交顺序。
  - 验收：画布块外观接近前台；保存后前台一致；顺序正确。

- [ ] **C2 浮动块工具条**
  - hover/选中显示浮层工具条（拖动排序/上移/下移/克隆/删除/分身/AI）；`position:absolute` 定位。
  - 验收：工具条操作生效；拖动排序保存顺序正确。

- [ ] **C3 浮动/停靠属性面板**
  - 点选块→属性面板渲染其字段（`partial/block_field` 同名输入），实时写回块内隐藏输入；窄屏抽屉。
  - 验收：右栏/浮层编辑即时同步；提交完整。

- [ ] **C4 整页预览切换**
  - 编辑/预览切换：`iframe src=/preview/{slug}/{entryPath}`（签名预览）。
  - 验收：iframe 在真实主题下展示；切换不丢编辑内容。

## V. 内联组件分身（去文案）

- [ ] **V1 内联分身面板**
  - 选中块→分身面板：列出 variants、新建（目标块预填/名称/条件构建器/替换 payload）、启停、删除（复用现有端点）+ 命中（只读 preview）。
  - 移除说明性 `<p>` 与空态提示，改可用控件。
  - 验收：可就地增改/停用分身；命中状态正确；无冗余文案。

## A. AI 协助

- [ ] **A1 AI 生成块**
  - `POST .../entries/{id}/blocks/ai/generate`（prompt/type）→ `Ai`→`Blocks::cleanPayload`→ 返回 `{block, html}`；前端预览确认插入。
  - 验收：生成→预览→插入；输出净化；不落库直到保存。

- [ ] **A2 AI 改写选中块（提可见性）**
  - 复用 `blockAiRewrite`，入口置于浮动工具条。
  - 验收：选中块可触发改写并应用。

- [ ] **A3 AI 建议分身**
  - `POST .../blocks/variants/ai-suggest`（ref/受众提示）→ 返回 conditions+payload；前端预填分身表单，一键保存。
  - 验收：建议结构合法；一键采用。

- [ ] **A4 AI 整页大纲（提可见性）**
  - 复用 `entryOutline`，入口置于顶部 AI 面板。
  - 验收：可用。

## T. 测试与回归

- [ ] **T1 `tests/blocks_wysiwyg_test.php`**：画布 renderBlock、data-ref、保存顺序、分身端点复用、AI 生成/建议端点（mock Ai）。
- [ ] **T2 回归**：blocks/collections/variant/preview/access/seo 等全绿；`php -l`/`node --check`。
```

## openspec/changes/block-editor-wysiwyg/specs/block-editor-wysiwyg/spec.md

- Source: openspec/changes/block-editor-wysiwyg/specs/block-editor-wysiwyg/spec.md
- Lines: 1-56
- SHA256: 7e5d877e767ac250492e43b472b7b30a000f63bc844a4f302309ebdd21686253

```md
# block-editor-wysiwyg delta spec

## ADDED Requirements

### Requirement: 块编辑器以真实渲染画布呈现
块编辑器 SHALL 在编辑画布中以真实块外观呈现每个块（服务端 `renderBlock`），每个块容器 MUST 携带其块 ref（`data-ref`）；块的增删改排序 MUST 保存后与前台一致。

#### Scenario: 画布显示真实块
- **WHEN** 打开含块的条目块编辑
- **THEN** 每个块以真实渲染外观显示，容器带 `data-ref`
- **AND** 保存后前台顺序与外观与画布一致

#### Scenario: 拖动排序并保存
- **WHEN** 拖动块改变顺序并保存
- **THEN** 保存顺序等于拖拽后顺序，各块数据完整

### Requirement: 浮动工具条与属性面板
块编辑器 SHALL 在块 hover/选中时显示浮动工具条（排序/克隆/删除/分身/AI），并在属性面板编辑当前块字段；属性编辑 MUST 同步到提交数据。

#### Scenario: 选中块显示工具条
- **WHEN** 鼠标悬浮或选中某块
- **THEN** 出现浮动工具条，操作对该块生效

#### Scenario: 属性面板编辑同步
- **WHEN** 在属性面板修改字段
- **THEN** 该块提交数据同步更新，保存生效

### Requirement: 整页预览
块编辑器 SHALL 提供整页预览，在真实主题下展示当前内容（通过签名预览 iframe）。

#### Scenario: 切换到整页预览
- **WHEN** 点击预览
- **THEN** 在 iframe 中展示真实主题下的页面

### Requirement: 内联组件分身配置
块编辑器 SHALL 在选中块时就地配置其分身（条件 + 替换内容 + 命中预览），并 MUST NOT 以说明性文字/空态提示代替功能。

#### Scenario: 就地新建分身
- **WHEN** 选中块并新增分身（条件+替换）
- **THEN** 保存后按条件替换该块
- **AND** 面板显示命中预览，界面无冗余说明文案

### Requirement: AI 协助
块编辑器 SHALL 提供 AI：生成块、改写选中块、建议分身、整页大纲；AI 输出 MUST 经净化后使用。

#### Scenario: AI 生成块并插入
- **WHEN** 输入提示词生成块
- **THEN** 返回渲染预览，确认后插入画布（净化后）

#### Scenario: AI 建议分身
- **WHEN** 请求为某块建议分身
- **THEN** 返回合法的条件与替换内容，可一键采用

#### Scenario: AI 改写选中块
- **WHEN** 对选中块执行改写
- **THEN** 应用改写结果
```

