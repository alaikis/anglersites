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
