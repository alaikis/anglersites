---
change: admin-editor-overhaul
design-doc: docs/superpowers/specs/2026-12-05-admin-editor-overhaul-design.md
base-ref: 3059747189fcc1c9a104f589d5c07f59b95e9866
archived-with: 2026-12-05-admin-editor-overhaul
---

# 后台与编辑器交互升级 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans. Steps use `- [ ]`.

**Goal:** 块编辑器升级为 Elementor 式（三栏+拖拽+右栏属性+画布内分身配置/命中预览）；内容模型新建走独立创建详情页；后台空态/反馈/确认统一；默认主题去写死 + 后台明示。

**Architecture:** 视图层重构（`entry_blocks.php`、`collections.php`+新 `collection_new.php`、`partial/empty`、主题入口），`blocks.js` 增拖拽与右栏同步，新增只读 `GET /blocks/variants/preview` 与 `GET /collections/new`；后端保存逻辑基本复用。

**Tech Stack:** PHP 8.3、原生 HTML/CSS/JS、SQLite、自研测试脚本。

**Spec:** `openspec/changes/admin-editor-overhaul/specs/admin-editor/spec.md`；设计 `docs/superpowers/specs/2026-12-05-admin-editor-overhaul-design.md`。

## Global Constraints

- 不引前端框架/构建链；拖拽用 HTML5 DnD。
- 无 schema 变更；复用现有 variants 端点、`partial/block_field`、`partial/field_editor`。
- 提交完整性：块字段输入保留在卡内（`blocks[uid][data][key]`），右栏镜像同步；DOM 顺序=提交顺序。
- CSRF 沿用；输出 `Str::h()`；命中预览只读、不写统计。

## Review Focus

- 拖拽后其余块数据丢失（应完整）→ A1/A2 测试。
- 右栏偏离选中块导致错改他块 → A3 测试。
- 命中预览写入统计/审计 → A4 测试（只读）。
- 创建详情页与编辑页字段/校验不一致 → B1。
- 未配置主题仍写死 → E1。

### Task A1：三栏布局 + 右栏容器
- Files: Modify `views/pages/entry_blocks.php`（`.blk-editor` 加 `aside.blk-props`）、`public/assets/app.css`。
- Steps: 加右栏 DOM（空容器 + 选中块信息位）；CSS 三栏 + 窄屏折叠；保留左库/中画布。
- 验收：页面含 `.blk-props`；三栏渲染；`php -l` 通过。

### Task A2：拖拽排序（HTML5 DnD）
- Files: Modify `public/assets/blocks.js`、`entry_blocks.php`（加 `data-drag` 手柄）。
- Steps: `dragstart/dragover/drop` 重排 `.blk-item`；放置指示；保留 ↑/↓。保存按 DOM 顺序（现有序列化）。
- 验收：`tests/blocks_editor_test.php` 断言把 blocks.js 中的重排函数在模拟 DOM 顺序下产生预期顺序（或静态断言事件绑定 + 顺序来自 DOM）。

### Task A3：右栏属性镜像编辑
- Files: Modify `blocks.js`、`entry_blocks.php`。
- Steps: 点击块→选中；读卡内 `input,textarea,select`（name `blocks[uid][data][*]`）在右栏克隆镜像（同名），输入回写卡内同名输入；切换块刷新右栏。
- 验收：右栏控件 name 与卡内一致；输入后卡内值同步（测试断言命名规则 + 同步函数存在）。

### Task A4：画布内块分身 + 只读命中预览
- Files: Modify `entry_blocks.php`、`blocks.js`、`app/Controllers/Admin.php`（新增只读 `blockVarPreview`）、`public/index.php`（路由）。
- Endpoint: `GET /admin/s/{site}/blocks/variants/preview?ref=...` → JSON（该 ref 的 variants + 当前模拟 ctx 命中：复用 `Conditions::matches` + `Variants::listOf`）。
- Steps: 右栏"分身"区列出 varByRef[ref]；新建/启停/删除复用现有端点；命中状态经只读端点渲染。底部总表保留。
- 验收：`blocks_editor_test` 断言预览端点只读（无写、无统计）、返回命中字段。

### Task B1：内容模型创建详情页
- Files: Create `views/pages/collection_new.php`；Modify `collections.php`（去内联表单、加"新建"按钮跳 `/collections/new`）、`app/Controllers/Admin.php`（`collectionNew` 渲染；`collectionCreate` 后跳详情）、`public/index.php`（路由 `GET /collections/new`）。
- Steps: 新页复用 `partial/field_editor`；POST 复用 `collectionCreate`。
- 验收：`collections_flow_test`：GET new 200；POST 创建后 redirect 详情；列表默认模型列表。

### Task D1/D2：空态/反馈/确认 + 响应式
- Files: Create `views/partial/empty.php`；Modify 关键列表视图用空态；`app.css` 响应式与一致化。
- Steps: 抽 `partial/empty`（标题/说明/CTA）；危险操作统一 `onsubmit confirm`（已有者归一）；操作列对齐/窄屏。
- 验收：关键页含空态/反馈容器；窄屏可用（冒烟）。

### Task E1/E2：去写死审计 + 后台主题入口
- Files: Modify `app/Controllers/PublicSite.php`（确认统一 `Templates::active()`，去写死分支）、新增/改后台"外观/主题"入口视图（只读显示 active 结果）、`public/index.php` 路由（如需）。
- Steps: 审计 build/视图；补后台只读入口展示"内置默认/具体模板"。
- 验收：`theme_default_test`：`Templates::active()` 未配置返回 builtin（id 空/key=default）。

### Task F1：回归
- 跑 `blocks_editor_test`、`collections_flow_test`、`theme_default_test` + 现有 access/variant/preview 测试；全绿。

archived-with: 2026-12-05-admin-editor-overhaul
---

## 提交策略（Impetus 覆盖）
不含逐任务 commit。全部任务完成、F1 验收、通过实现评审窗口后，按 `impetus/reference/commit-convention.md` 做一次变更级 build 提交。`issue_id` 为 null，最终提交方式由用户确认。
