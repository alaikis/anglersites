---
change: block-editor-page-refactor
design-doc: docs/superpowers/specs/2026-12-07-block-editor-page-refactor-design.md
base-ref: 662961d4d0c189f87eb6eca7910129b687b5cca5
archived-with: 2026-12-07-block-editor-page-refactor
---

# 块编辑器页面收尾重构 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 让块编辑器视图、`blocks.js`、`app.css` 与测试重新对齐，删除旧预览/沉浸死代码并使 5 个块编辑器测试全绿。

**Architecture:** 视图已由上一智能体重构为「统一页面头 + 折叠 AI + 三栏画布 + 折叠组件版本 + 整页浮层预览」，本次只做收尾：以测试先行删除 `blocks.js` 旧预览 IIFE 与 `app.css` 旧预览/沉浸规则，再跑全量块测试与 `php -l`。

**Tech Stack:** PHP 8.3（原生，无框架）、原生 JavaScript、CSS、PHP 文本断言测试。

**Spec:** `docs/superpowers/specs/2026-12-07-block-editor-page-refactor-design.md`

## Global Constraints

- 不修改 `app/Blocks.php`、数据库结构、路由、控制器、前台渲染。
- 不修改 `views/pages/entry_blocks.php` 的既有重构结构（除非发现与设计不一致）。
- 不修改 AI、拖拽、设备宽度、组件版本、整页浮层逻辑。
- 所有新增/修改注释使用中文。
- 不按任务提交；全部任务完成且实现评审窗口通过后，最多做一次构建提交（`issue_id` 为 null，默认保留工作区改动）。

## Review Focus

- 删除旧预览脚本时误删 AI/拖拽/设备宽度/浮层逻辑：每步后运行对应测试与负向 grep。
- 删除 CSS 时误删仍在使用的 `.blk-device`、`.blk-item` 等规则：只删精确选择器，保留设备按钮样式。
- 测试负向断言写反（把「不含」写成「含」）：断言必须使用 `!str_contains(...)`。
- 页面仍残留旧标记导致前端空引用：Task 5 全仓扫描 6 个旧标记。

archived-with: 2026-12-07-block-editor-page-refactor
---

### Task 1: 更新 WYSIWYG 测试断言（先失败）

**Files:**
- Modify: `tests/blocks_wysiwyg_test.php:25`
- Modify: `tests/blocks_wysiwyg_test.php:31`

**Interfaces:**
- Consumes: 视图 `data-open-canvas`、`blk-fp-frame`；`public/assets/blocks.js`
- Produces: 对 JS 的负向断言 `!str_contains($js, 'blk-preview-wrap')`，供 Task 2 转绿

- [ ] **Step 1: 修改整页预览断言**

将第 25 行改为：

```php
ok('整页预览入口 data-open-canvas + 浮层 iframe', str_contains($view, 'data-open-canvas') && str_contains($view, 'blk-fp-frame'));
```

- [ ] **Step 2: 修改脚本预览断言为负向**

将第 31 行改为：

```php
ok('blocks.js 已移除旧预览切换', !str_contains($js, 'blk-preview-wrap'));
```

- [ ] **Step 3: 运行测试确认按预期失败**

Run: `php tests/blocks_wysiwyg_test.php`
Expected: FAIL `blocks.js 已移除旧预览切换`（JS 仍含 `blk-preview-wrap`），其余通过。

archived-with: 2026-12-07-block-editor-page-refactor
---

### Task 2: 删除 blocks.js 旧预览 IIFE

**Files:**
- Modify: `public/assets/blocks.js:455-468`

**Interfaces:**
- Consumes: 无
- Produces: 不再定义 `[data-toggle-preview]` 监听与 `#blk-preview-*` 操作

- [ ] **Step 1: 删除旧预览切换代码块**

删除 WYSIWYG IIFE 中「整页预览」注释及 `document.querySelectorAll('[data-toggle-preview]')` 整个 `forEach` 块（约 455-468 行），保留其后的「AI 生成块」代码。

- [ ] **Step 2: 运行 WYSIWYG 测试验证转绿**

Run: `php tests/blocks_wysiwyg_test.php`
Expected: PASS，`FAIL 0`。

archived-with: 2026-12-07-block-editor-page-refactor
---

### Task 3: 更新 Design 测试断言（先失败）

**Files:**
- Modify: `tests/blocks_design_test.php:52-53`

**Interfaces:**
- Consumes: 视图 `page-head`、`#blk-fp`；`public/assets/app.css`
- Produces: 对 CSS 的负向断言 `!str_contains($css, '.blk-preview-wrap')` 与 `!str_contains($css, 'blk-immersive')`，供 Task 4 转绿

- [ ] **Step 1: 替换沉浸/站点页头断言**

将第 52-53 行替换为：

```php
ok('视图含统一页面头 .page-head', str_contains($view, 'page-head'));
ok('视图含整页浮层 #blk-fp', str_contains($view, 'id="blk-fp"') && str_contains($view, 'blk-fp-frame'));
```

- [ ] **Step 2: 追加 CSS 负向断言**

在该文件源码断言区追加：

```php
$css = (string) file_get_contents($root . '/public/assets/app.css');
ok('CSS 已移除旧预览规则', !str_contains($css, '.blk-preview-wrap'));
ok('CSS 已移除沉浸规则', !str_contains($css, 'blk-immersive'));
```

- [ ] **Step 3: 运行测试确认按预期失败**

Run: `php tests/blocks_design_test.php`
Expected: FAIL `CSS 已移除旧预览规则` 与 `CSS 已移除沉浸规则`，其余通过。

archived-with: 2026-12-07-block-editor-page-refactor
---

### Task 4: 删除 app.css 旧预览/沉浸规则

**Files:**
- Modify: `public/assets/app.css:571-574`
- Modify: `public/assets/app.css:579-587`

**Interfaces:**
- Consumes: 无
- Produces: 不再存在 `.blk-preview-*`、`body.blk-immersive*`、`.blk-site-head*`、`.blk-site-foot` 规则

- [ ] **Step 1: 删除旧预览规则**

删除 `.blk-preview-wrap`、`.blk-preview-wrap.open`、`.blk-preview-frame`、`.blk-preview-close` 四条规则。

- [ ] **Step 2: 删除沉浸模式规则**

删除 `body.blk-immersive .sidebar, ...`、`body.blk-immersive .shell`、`body.blk-immersive .main`、`.blk-site-head`、`.blk-site-head .brand`、`.blk-site-head .brand-mark`、`.blk-site-foot`、`.blk-immersive .blk-props .blk-props-title` 相关规则；保留 `.blk-device.is-active` 等在用规则。

- [ ] **Step 3: 运行 Design 测试验证转绿**

Run: `php tests/blocks_design_test.php`
Expected: PASS，`FAIL 0`。

archived-with: 2026-12-07-block-editor-page-refactor
---

### Task 5: 残留扫描、语法检查与全量回归

**Files:**
- Test: `tests/blocks_test.php`、`tests/blocks_render_test.php`、`tests/blocks_editor_test.php`、`tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php`
- Check: `views/pages/entry_blocks.php`、`tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php`

**Interfaces:**
- Consumes: Task 1-4 的改动
- Produces: 全绿回归证据与残留扫描证据

- [ ] **Step 1: 全仓扫描旧标记**

Run:

```powershell
Select-String -Path views/pages/entry_blocks.php,public/assets/blocks.js,public/assets/app.css -Pattern 'data-toggle-preview|blk-preview-wrap|blk-preview-frame|blk-immersive|blk-site-head|blk-site-foot'
```

Expected: 无输出（测试文件中的负向断言除外，不在扫描范围）。

- [ ] **Step 2: PHP 语法检查**

Run: `php -l views/pages/entry_blocks.php; php -l tests/blocks_wysiwyg_test.php; php -l tests/blocks_design_test.php`
Expected: 三个文件均 `No syntax errors detected`。

- [ ] **Step 3: 运行全部块编辑器测试**

Run:

```powershell
php tests/blocks_test.php; php tests/blocks_render_test.php; php tests/blocks_editor_test.php; php tests/blocks_wysiwyg_test.php; php tests/blocks_design_test.php
```

Expected: 5 个测试均 `FAIL 0` / `失败 0`，退出码 0。

- [ ] **Step 4: 核对视图与设计一致（dirty worktree 归因）**

确认 `views/pages/entry_blocks.php` 仍包含统一 `page-head`、折叠 `#ai-panel`、`#blocks-form`、`#block-variants`、`#blk-fp`，且不含旧预览/沉浸标记；如不一致，记录偏差并回到对应任务修正。

archived-with: 2026-12-07-block-editor-page-refactor
---

## 完成后

全部任务通过后停在实现评审窗口，等待用户确认实现与预期一致；确认后按 `impetus/reference/commit-convention.md` 做一次构建提交（`issue_id` 为 null，默认保留工作区改动由用户处理）。
