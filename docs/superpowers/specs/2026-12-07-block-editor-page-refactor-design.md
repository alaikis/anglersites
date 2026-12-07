---
impetus_change: block-editor-page-refactor
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-07-block-editor-page-refactor
status: final
---

# 技术设计：块编辑器页面收尾重构

## 1. 背景与目标

上一智能体已对块编辑页完成主体重构，但留下三处不一致：

1. `public/assets/blocks.js` 仍有旧侧边预览切换 IIFE，引用已从视图删除的 `#blk-preview-wrap` / `#blk-preview-frame`；
2. `public/assets/app.css` 仍保留旧预览与沉浸模式死规则；
3. `tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php` 仍断言已删除的标记，导致 3 项断言失败。

本设计的目标是让视图、脚本、样式与测试重新对齐，同时不改变块数据、渲染、保存、分身与 AI 行为。

## 2. 采用的方案

### 方案 A（已选）：就地收尾

保留上一智能体已落地的页面结构，只删除死代码并更新测试。

- 页面结构：统一 `page-head` → 折叠 AI 助手 → 三栏 `blk-editor` → 折叠组件版本 → `#blk-fp` 整页浮层。
- 前端：删除旧预览 IIFE，保留 AI、拖拽、设备宽度、整页浮层逻辑。
- 样式：删除旧预览/沉浸规则，保留仍在使用中的规则。
- 测试：改为断言新结构与新预览入口。

### 未选方案

- **回退到沉浸式 + 旧侧边预览**：与“完成重构”的目标相反，且会重新引入后台外壳冲突。
- **重写页面或新建预览系统**：超出修复范围，增加回归风险，无收益。

## 3. 文件级改动

### 3.1 `views/pages/entry_blocks.php`（既有未提交改动，作为基线）

- 保留 `page-head`、折叠 `details#ai-panel`、`details#block-variants`、`#blk-fp` 浮层。
- 确认不再输出：`blk-immersive` 脚本、`.blk-site-head`、`.blk-site-foot`、`[data-toggle-preview]`、`#blk-preview-wrap`、`#blk-preview-frame`。
- 顶部「保存页面」通过 `form="blocks-form"` 提交既有表单。

### 3.2 `public/assets/blocks.js`

- 删除 WYSIWYG IIFE 中的旧预览切换块（`document.querySelectorAll('[data-toggle-preview]')` 及其 `#blk-preview-*` 操作）。
- 不修改：AI 生成块、AI 建议分身、`insertNode`、拖拽、设备宽度、整页浮层（`#blk-fp`）。

### 3.3 `public/assets/app.css`

- 删除 `.blk-preview-wrap`、`.blk-preview-wrap.open`、`.blk-preview-frame`、`.blk-preview-close`。
- 删除 `body.blk-immersive ...`、`.blk-site-head*`、`.blk-site-foot`、`.blk-immersive .blk-props ...`。
- 保留 `.blk-device.is-active` 与块编辑器/画布规则。

### 3.4 测试

- `tests/blocks_wysiwyg_test.php`
  - 预览断言改为：视图含 `data-open-canvas` 与 `blk-fp-frame`。
  - 脚本断言改为：`blocks.js` 不含 `blk-preview-wrap`。
- `tests/blocks_design_test.php`
  - 移除 `blk-immersive` 与 `.blk-site-head` 断言。
  - 改为断言统一页面头（`page-head`）与 `#blk-fp` 浮层存在。

## 4. 数据流与边界

- 块数据仍保存于 `entries.data_json._blocks`，提交字段仍为 `blocks[uid][data]` 与 `blocks[uid][style]`。
- 不新增/修改路由、控制器或数据库迁移。
- 前台渲染路径与 `Blocks` 类不变。
- 组件版本、AI 端点、预览签名地址均不变。

## 5. 测试与验证策略

- 语法：对改动 PHP 文件执行 `php -l`。
- 回归：
  - `php tests/blocks_test.php`
  - `php tests/blocks_render_test.php`
  - `php tests/blocks_editor_test.php`
  - `php tests/blocks_wysiwyg_test.php`
  - `php tests/blocks_design_test.php`
- 残留扫描：全仓 grep `data-toggle-preview`、`blk-preview-wrap`、`blk-preview-frame`、`blk-immersive`、`blk-site-head`、`blk-site-foot`，仅允许测试中的负向断言。

## 6. 风险与缓解

| 风险 | 缓解 |
|---|---|
| 误删仍在使用的样式 | 仅删除 grep 证明无引用的选择器；保留 `.blk-device` 等在用规则 |
| 测试仍断言旧标记 | 显式更新两个测试文件并运行 5 个块测试 |
| 视图基线被误改 | 只做定向编辑，不改 `Blocks`、保存字段和 AI/拖拽逻辑 |
| 前端脚本残留引用 | grep 扫描 + 浏览器控制台检查（人工） |

## 7. 验收标准

- 5 个块编辑器测试全部通过，0 FAIL。
- 改动 PHP 文件 `php -l` 无语法错误。
- 页面仅保留一个预览入口（`data-open-canvas`），无旧预览/沉浸标记残留。
- 保存、拖拽、AI、组件版本行为与重构前一致。

## 8. verify-fail 回补（扩范围）

验证阶段全量 `scripts/verify.sh` 暴露两类预存失败，经确认与本次重构无关但需一并修复：

### 8.1 测试文案漂移（视图术语已更新，测试未跟上）

- `entry_page_test`：右栏状态断言 `发布状态` → `状态`（视图用 `发布` 卡片标题 + `状态` 行标签）。
- `template_tags_test`：`新建标签分身` → `新建标签版本`（视图已改用「版本」术语）。
- `soul_test`：`保存灵魂` → `保存受众`（视图已改用「受众」术语）。

### 8.2 灵魂条件接管逻辑 bug（`app/Variants.php`）

- 根因：`create()` 在分身引用灵魂时仍落库自身条件，而 `conditionsFor()` 又把灵魂条件与自身条件 AND，导致「西语灵魂 + 自身德语条件」不可满足，命中失败（soul_test 4 项 + 级联 Fatal）。
- 修复：`create()` 与 `update()` 一致，引用灵魂时自身条件经 `soulTakesOver` 清成空表达式；`conditionsFor()` 灵魂可用时仅返回灵魂条件（标签 `soul`），不再 AND 自身条件。
- 影响：soul_test 49/0；全量 e2e 156/0。
- delta spec：`specs/variant-snapshot/spec.md` 增「分身引用灵魂时条件归灵魂管」要求。
