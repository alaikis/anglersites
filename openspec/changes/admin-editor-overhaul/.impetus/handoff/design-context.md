# Impetus Design Handoff

- Change: admin-editor-overhaul
- Phase: design
- Mode: compact
- Context hash: 78221289d008047a7d94d391e3e22f9358f44960562b9aff69d52520b4e20092

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/admin-editor-overhaul/proposal.md

- Source: openspec/changes/admin-editor-overhaul/proposal.md
- Lines: 1-50
- SHA256: 0ef94d6b4af402226325da0a1faecf8857b02a9f4a5c12c152bf1c82038d1320

```md
# 提案：后台与编辑器交互升级（块编辑器 Elementor 式 + 内容模型创建详情 + 后台细节 + 默认主题）

## 背景

anglercms 后台当前与目标体验有差距（代码核查结论）：
- **块编辑器**（`entry_blocks.php`）：左组件库 + 中间画布两栏；块属性**行内编辑**；排序只有 **↑/↓ 按钮，无拖拽**；块级分身集中在**页面底部表格**配置，画布内**无即时配置/预览**。
- **内容模型**（`collections.php`/`collection_edit.php`）：默认是集合列表 ✓；**编辑**进详情页 ✓；但**创建是列表页底部内联表单**，非独立"创建详情页"。
- **默认主题**：`Templates::active()` 已在内置默认回退（未配置返回 builtin default），`PublicSite::build` 使用之；但需**审计是否有写死渲染**并打磨默认主题，确保"未配置即默认主题、不写死"。
- **后台细节**：空态、操作反馈、列表/表单一致性、可读性有优化空间。

## 目标

1. **A 块编辑器交互升级**：块支持**拖拽排序**；每块**右侧属性面板**（点选块→右侧编辑其字段）；块级分身（影分身）**在画布内就地快速配置与预览**（无需跳到底部表格）。
2. **B 内容模型创建详情页**：新增"新建模型"进入**独立创建详情页**（表单与编辑页一致），提交后进入该模型详情。
3. **D 后台细节优化**：统一空态/成功失败反馈/危险操作确认；关键列表与表单的响应式与可读性优化；导航一致性。
4. **E 默认主题**：审计并消除前台/后台的写死渲染路径，统一走主题（`Templates::active()` 默认回退）；无配置时使用内置默认主题；后台提供"主题"入口展示当前/默认。

## 非目标

- 不引入前端框架/构建链（沿用原生 JS + 服务端渲染片段）；拖拽用原生 HTML5 DnD。
- 不做"多套主题市场/主题商店"；只做默认主题与回退机制、去写死。
- 不改块的数据结构语义（仍以块 ref + conditions 为核心）。
- 不重写整套后台视觉设计，仅在现有 `.card/.btn/.field` 体系上打磨。

## 方案要点

- **A**：`entry_blocks.php` 改为三栏（左组件库 / 中画布 / 右属性栏）；`blocks.js` 增加 HTML5 拖拽排序（拖拽手柄、放置指示）、点选块→右栏渲染该块字段（复用 `partial/block_field`）、右栏内置"该块分身"编辑区（复用现有 blockVariant save/toggle/delete 端点 + 画布内预览命中状态调用 `diagnose` 片段）。保留底部"组件分身"表格作为总览。
- **B**：新增 `GET /collections/new` → `collection_new.php`（复用 field_editor）；`POST /collections` 后跳详情页 `GET /collections/{id}`。
- **D**：抽取通用空态组件、flash 反馈、危险操作确认；列表/表单样式统一。
- **E**：`Templates::active()` 回退已存在，重点做**写死审计**（前台 build/视图是否有绕过主题的分支）+ 默认主题打磨 + 后台"外观/主题"入口（显示当前生效=内置默认与否）。

## 影响

- **路由**：新增 1 条 GET `/admin/s/{site}/collections/new`，必要 1 条块分身取数只读端点（画布内预览）。
- **视图**：`entry_blocks.php` 布局重构、`collections.php` 拆分创建、后台细节样式。
- **前端资源**：`blocks.js` 增拖拽/右栏逻辑；`app.css` 样式补充。
- **数据**：无 schema 变更（B 仅改交互；A 复用现有 variants 表）。
- **安全**：沿用 CSRF；不新增审核规避入口；输出 `Str::h()`。

## 验收

- 块可拖拽排序并正确保存顺序；点块右侧显示可编辑属性；块分身可在画布内增改/停用并即时看到命中预览。
- 新建模型走独立创建详情页，创建后进入详情；列表默认仍为模型列表。
- 后台空态/反馈/确认统一，列表表单在窄屏可用。
- 未配置主题时前台使用内置默认主题渲染，无写死页；后台可见"默认主题/当前主题"。

## 风险

- 块编辑器 2→3 栏重构 + 拖拽涉及较多前端交互，回归面大（保存顺序、CSRF、块 ref 稳定性）。
- "去写死"审计需逐页确认，避免误改现网渲染。
```

## openspec/changes/admin-editor-overhaul/design.md

- Source: openspec/changes/admin-editor-overhaul/design.md
- Lines: 1-51
- SHA256: cba760568781ea04834b135454e6ea4fb25718a54c0e78bc7700a832211b75d0

```md
# 设计：后台与编辑器交互升级

## 总体

四条相对独立的子线：A 块编辑器（三栏 + 拖拽 + 画布内分身）、B 内容模型创建详情页、D 后台细节优化、E 默认主题去写死。落在同一变更，任务分组执行；A 最重、优先做；B/D/E 为局部改动。

## A. 块编辑器（`views/pages/entry_blocks.php` + `public/assets/blocks.js` + `app.css`）

- **三栏布局**：左 `blk-picker`（组件库，保持不变）/ 中 `blk-canvas`（块列表）/ 右 `blk-props`（属性栏，新增）。窄屏时右栏折叠为抽屉。
- **拖拽排序**：原生 HTML5 DnD。每个 `.blk-item` 加拖拽手柄 `data-drag`；`dragstart/dragover/drop` 重排 DOM；保存时沿用现有 `blocks[uid][id/type/data]` 表单序列化（DOM 顺序即提交顺序），无需改后端保存逻辑。保留 ↑/↓ 按钮为无障碍兜底。
- **点选块→右栏属性**：点击块卡 header 选中（`.is-selected`），右栏克隆/渲染该块的 `partial/block_field` 字段（按 `data-uid` 关联），输入即同步回块内隐藏输入（或右栏直接用同名 `blocks[uid][data][key]` 输入，提交即生效）。
- **画布内块分身**：右栏加"分身"区——列出该块 ref 的 variants（`varByRef`），提供新建/启停/删除（复用现有 `POST /blocks/variants/save|{id}/toggle|{id}/delete`）；命中预览调用只读诊断（复用 `Preview::diagnose` 片段或新增只读 `GET /blocks/variants/preview?ref=`）。底部"组件分身"总表保留为全站总览。

## B. 内容模型创建详情页（`collections.php` / new `collection_new.php` / `Admin::collectionNew`）

- 新增 `GET /admin/s/{site}/collections/new` → 渲染 `collection_new.php`（复用 `partial/field_editor`）。
- 列表页"新建集合"按钮改为跳转该页；移除列表页内联创建表单。
- `POST /collections` 成功后 `redirect /collections/{id}`（详情）。
- 与 `collection_edit.php` 共享字段编辑器与校验。

## D. 后台细节优化（`views/**` + `app.css` + 少量 JS）

- 统一**空态**组件（`partial/empty`）、**flash 反馈**（成功/失败提示条）、**危险操作二次确认**（沿用/统一 `onsubmit confirm`）。
- 列表/表单：窄屏响应式、操作列对齐、按钮层级一致；导航当前项高亮。
- 仅在现有设计体系内打磨，不重做视觉。

## E. 默认主题去写死（`Templates.php` / `PublicSite.php` / views）

- `Templates::active()` 已有内置默认回退；审计 `PublicSite::build` 与前台视图是否存在**绕过主题**的写死渲染分支，改为统一经主题 token/body 渲染。
- 后台补"外观/主题"入口：显示当前生效主题（内置默认 / 具体模板），未配置时明示"使用默认主题"。
- 不做主题市场；仅确保"未配置=默认主题、不写死"。

## 数据流

- A：画布 DOM 顺序 → 表单序列化 → `entryBlocksSave`（不变）；右栏分身 → 现有 variants 端点；预览 → 只读诊断。
- B：GET new 渲染表单 → POST 创建 → redirect 详情。
- D/E：视图层改动，无新数据流。

## 测试策略

- A：`tests/blocks_editor_test.php` 断言保存顺序按 DOM 顺序、右栏字段命名与 block_field 一致、块分身端点复用；拖拽脚本存在性/关键事件绑定（静态断言）。
- B：`tests/collections_flow_test.php` 断言 GET new 200、POST 创建后详情可达、列表默认模型列表。
- D：视图渲染冒烟（关键页 200、含空态/反馈容器）。
- E：`tests/theme_default_test.php` 断言 `Templates::active()` 未配置返回 builtin 默认、`PublicSite::build` 使用 active；去写死审计清单。
- 回归：现有 preview/access/variant 等。

## 权衡

- 拖拽用原生 DnD（零依赖）而非引入 sortable 库；代价是少量交互细节手写。
- 块分身"画布内"复用现有端点 + 只读预览，避免重复实现写逻辑；底部总表保留兼容。
- E 以"审计+打磨默认主题"落地，不追求多主题体系。
```

## openspec/changes/admin-editor-overhaul/tasks.md

- Source: openspec/changes/admin-editor-overhaul/tasks.md
- Lines: 1-56
- SHA256: d1a665fc52dbf698192de46e70397f26edaebf0032ed911ec4b1d42f9aa6606f

```md
# 任务：后台与编辑器交互升级

> 分组 A/B/D/E。A 最重优先；每个任务验收后勾选并补证据。

## A. 块编辑器交互升级

- [ ] **A1 三栏布局重构**
  - `entry_blocks.php` 改为 左组件库 / 中画布 / 右属性栏（`blk-props`）；窄屏右栏折叠。
  - 验收：页面渲染三栏；窄屏可用。

- [ ] **A2 拖拽排序（原生 HTML5 DnD）**
  - `blocks.js` 加拖拽手柄与 dragstart/dragover/drop 重排；保留 ↑/↓ 兜底；保存按 DOM 顺序序列化。
  - 验收：拖动后保存顺序与 DOM 一致（`blocks_editor_test` 断言）。

- [ ] **A3 点选块 → 右侧属性栏编辑**
  - 点击块选中，右栏渲染其字段（复用 `partial/block_field`，命名 `blocks[uid][data][key]`），编辑即时同步。
  - 验收：右栏字段名与提交结构一致；改动保存生效。

- [ ] **A4 画布内块分身配置 + 预览**
  - 右栏"分身"区：列出该块 ref 的 variants，新建/启停/删除（复用现有端点）+ 命中预览（只读诊断/`GET /blocks/variants/preview`）。
  - 底部总表保留。
  - 验收：画布内可增改停用分身；预览显示命中状态；底部总表仍工作。

- [ ] **A5 块编辑器测试**
  - `tests/blocks_editor_test.php`：保存顺序、右栏字段命名、分身端点复用、预览端点只读。

## B. 内容模型创建详情页

- [ ] **B1 新增创建详情页**
  - 新增 `GET /collections/new` + `collection_new.php`（复用 field_editor）；列表"新建"跳转；移除列表内联创建；POST 后跳详情。
  - 验收：`collections_flow_test` 断言 GET new 200、创建后详情可达、列表默认模型列表。

## D. 后台细节优化

- [ ] **D1 空态/反馈/确认统一**
  - 抽取 `partial/empty`；统一 flash 反馈条；危险操作确认一致。
  - 验收：关键页含空态/反馈容器；冒烟 200。

- [ ] **D2 列表/表单响应式与可读性**
  - 操作列对齐、按钮层级、窄屏适配、导航当前项高亮。
  - 验收：窄屏可用；视觉一致。

## E. 默认主题去写死

- [ ] **E1 去写死审计**
  - 审计 `PublicSite::build` 与前台视图，消除绕过主题的写死渲染。
  - 验收：前台渲染统一经 `Templates::active()`；审计清单记录。

- [ ] **E2 后台主题入口 + 默认回退明示**
  - 后台"外观/主题"显示当前生效（内置默认/具体模板），未配置明示默认。
  - 验收：`theme_default_test` 断言 active() 未配置返回 builtin；后台入口可见。

## F. 回归

- [ ] **F1 全量回归**
  - 现有测试 + 新增 A5/B1/E2 测试全绿。
```

## openspec/changes/admin-editor-overhaul/specs/admin-editor/spec.md

- Source: openspec/changes/admin-editor-overhaul/specs/admin-editor/spec.md
- Lines: 1-69
- SHA256: ee17a2ff3a1100109537c937279dc9ade7981af704cb99c02dba623221315b0c

```md
# admin-editor delta spec

## ADDED Requirements

### Requirement: 块编辑器支持拖拽排序
块编辑器 SHALL 允许通过拖拽重排块，保存后块的顺序 MUST 与拖拽后的可见顺序一致；必须保留键盘可达的上移/下移兜底。

#### Scenario: 拖拽改变块顺序并保存
- **WHEN** 拖动一个块到另一位置并保存
- **THEN** 保存后的块顺序等于拖拽后的顺序
- **AND** 各块数据（id/type/data）仍完整无丢失

#### Scenario: 键盘兜底可用
- **WHEN** 用户不使用拖拽而点上移/下移按钮
- **THEN** 块顺序同样改变并可保存

### Requirement: 块属性在右侧面板编辑
块编辑器 SHALL 在右侧面板展示并编辑当前选中块的属性；右栏编辑 MUST 与块自身输入同步，保存时 MST 提交全部块（不只选中块）。

#### Scenario: 选中块在右栏编辑并保存
- **WHEN** 点选某块并在右栏修改其字段后保存
- **THEN** 该块字段更新生效
- **AND** 其他未选中块的数据同样被完整提交

### Requirement: 画布内块分身配置与命中预览
块编辑器 SHALL 允许在右侧面板就地配置该块的分身（新建/启停/删除），并展示该块分身在此基础上模拟条件下的命中状态；预览 MUST 为只读，不写统计、不改变线上判定。

#### Scenario: 右栏新建/停用块分身
- **WHEN** 在某块右栏新增或停用其分身
- **THEN** 该操作复用现有块分身端点并生效
- **AND** 画布内可见该块的分身命中状态

#### Scenario: 命中预览只读
- **WHEN** 查看某块分身的命中状态
- **THEN** 仅读取诊断信息，不写入访问统计、不产生审计写操作

### Requirement: 内容模型创建使用独立详情页
内容模型列表页 SHALL 默认展示模型列表；点击"新建模型" MUST 进入独立的创建详情页，创建成功后 MUST 进入该模型详情页。

#### Scenario: 新建模型进入创建详情页
- **WHEN** 在内容模型页点击新建并填写
- **THEN** 进入独立的创建详情页表单（字段编辑器与编辑页一致）
- **AND** 创建成功后跳转到该模型详情页

#### Scenario: 列表默认为模型列表
- **WHEN** 打开内容模型页
- **THEN** 默认展示现有模型列表

### Requirement: 后台交互细节一致
后台 SHALL 统一空状态、成功/失败反馈与危险操作确认，并使关键列表/表单在窄屏可用。

#### Scenario: 空列表显示统一空态
- **WHEN** 某列表无数据
- **THEN** 展示统一的空态（标题/说明/可选操作）

#### Scenario: 危险操作需确认
- **WHEN** 执行删除等破坏性操作
- **THEN** 先弹出确认，确认后才执行

### Requirement: 默认主题回退与去写死
前台渲染 SHALL 统一经站点生效主题；站点未配置主题时 MUST 使用内置默认主题渲染，不得走写死页面；后台 SHALL 明示当前生效主题（内置默认或具体模板）。

#### Scenario: 未配置主题使用默认主题
- **WHEN** 站点未配置任何主题/模板
- **THEN** 前台使用内置默认主题渲染页面

#### Scenario: 后台明示当前主题
- **WHEN** 管理员打开外观/主题入口
- **THEN** 显示当前生效主题（内置默认或具体模板名）
```

