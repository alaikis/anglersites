---
impetus_change: admin-editor-overhaul
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-05-admin-editor-overhaul
status: final
---

# 技术设计：后台与编辑器交互升级

> canonical spec = `openspec/changes/admin-editor-overhaul/specs/admin-editor/spec.md`。

## 意图

把块编辑器升级为 Elementor 式（三栏 + 拖拽 + 右栏属性 + 画布内分身配置/命中预览）；内容模型"新建"走独立创建详情页；后台空态/反馈/确认统一；Emphasize 默认主题：去写死、未配置回退内置默认。

## 约束

- 原生 JS + 服务端渲染，不引前端框架/构建链；拖拽用 HTML5 DnD。
- 不加 schema；复用现有 variants 端点与 `partial/block_field`、`partial/field_editor`。
- CSRF 沿用；输出 `Str::h()`；无审核规避入口。

## A. 块编辑器（`entry_blocks.php` + `blocks.js` + `app.css`）

- 布局 `.blk-editor` 三栏：左 `blk-picker`（不变）/ 中 `blk-canvas` / 右 `aside.blk-props`。
- **提交完整性**：每个 `.blk-item` 的字段输入保留在卡内（可折叠/隐藏），命名 `blocks[uid][data][key]`（现状不变）→ 保存序列化完整。
- **拖拽**：`.blk-item` 加拖拽手柄 `data-drag`；`dragstart/dragover/drop` 重排 DOM；DOM 顺序即提交顺序。保留 ↑/↓。
- **右栏属性**：点击块 header 选中（`.is-selected`）；`blocks.js` 读取该块卡内的 `input/textarea/select`，在右栏渲染镜像控件（同 name），输入时写回卡内同名输入（不改变提交结构）。窄屏右栏为抽屉。
- **画布内分身**：右栏"分身"区列出该块 `data-ref` 的 variants（来自 `varByRef` 注入 JSON）；新建/启停/删除调用现有 `POST /blocks/variants/save|{id}/toggle|{id}/delete`；命中状态通过只读 `GET /admin/s/{site}/blocks/variants/preview?ref=`（新端点，只读、走当前模拟 ctx 的 `Conditions::matches` + `Preview::diagnose` 片段）展示"命中哪个/未命中"。底部"组件分身"表保留。

## B. 内容模型创建详情页

- 新路由 `GET /admin/s/{site}/collections/new` → `collection_new.php`（复用 `partial/field_editor`，字段与校验同编辑页）。
- `collections.php` 移除底部内联创建表单，改为"新建模型"按钮跳该页。
- `Admin::collectionCreate` 成功后 `redirect /collections/{id}`。

## D. 后台细节优化

- `partial/empty`：统一空态（标题/说明/可选 CTA）。
- flash 反馈：会话级一次性提示条（成功/失败），在布局渲染。
- 危险操作：统一 `data-confirm` 或 `onsubmit confirm`。
- 列表/表单：操作列对齐、按钮层级、窄屏响应式、导航当前项高亮（CSS/局部视图）。

## E. 默认主题去写死

- 审计 `PublicSite::build`（`:178` 已 `Templates::active()`）与前台视图，确认无绕过主题的写死分支；发现即改为经主题 token/body。
- 后台"外观/主题"只读入口：显示 `Templates::active()` 结果（builtin 默认 vs 具体模板 key/name）。
- 不做多主题管理。

## 数据流

- A 保存：DOM 顺序 + 卡内隐藏输入 → `entryBlocksSave`（不变）。
- A 分身：右栏 → 现有 variants 端点；命中预览 → 只读端点。
- B：GET new → POST → redirect 详情。
- D/E：视图/CSS 层。

## 测试策略

- `tests/blocks_editor_test.php`：保存顺序按 DOM；右栏字段名=`blocks[uid][data][*]`；`/blocks/variants/preview` 只读（无写、无统计）。
- `tests/collections_flow_test.php`：GET `/collections/new` 200；创建后详情可达；列表默认模型列表。
- `tests/theme_default_test.php`：`Templates::active()` 未配置返回 builtin 默认（id 空、key=default）。
- 回归现有 preview/access/variant。

## 权衡

- 右栏镜像同步（A）而非搬移输入：保证提交完整，代价是少量 JS 同步逻辑。
- 画布内分身用"配置+命中状态"而非真渲染：零渲染引擎改动，满足"可视区快速配置与预判"。
- E 只读入口 + 去写死审计，不扩多主题。
