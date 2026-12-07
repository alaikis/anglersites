---
change: block-editor-immersive-canvas
design-doc: docs/superpowers/specs/2026-12-07-block-editor-immersive-canvas-design.md
base-ref: a37c36c006ed572f633b924f89667ea388b8c71e
archived-with: 2026-12-07-block-editor-immersive-canvas
---

# 块编辑器全屏沉浸 + Wix 式自由定位画布 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 让块编辑页支持全屏沉浸、可缩放/平移画布、块自由定位（编辑 + 前台按坐标渲染，窄屏降级堆叠），旧条目零迁移。

**Architecture:** 块扩展 `layout` 字段（`mode/x/y/w/h/z`）存于 `data_json._blocks`；`Blocks::cleanLayout` 清洗、`renderDocument` 增布局画布模式（free 绝对定位 + 容器定高，flow 堆叠，CSS 窄屏降级）；`entry_blocks.php` 加 viewport 缩放/平移/自由拖放 + 属性面板布局标签 + 全屏开关；`blocks.js`/`app.css` 承载画布交互。

**Tech Stack:** PHP 8.3（原生）、原生 JavaScript、CSS。

**Spec:** `docs/superpowers/specs/2026-12-07-block-editor-immersive-canvas-design.md` 与 delta spec `specs/block-canvas-layout/spec.md`。

## Global Constraints

- 不新增数据库表；layout 落 `entries.data_json._blocks`。
- 无 layout 旧条目前台渲染必须像素级不变（回归基线）。
- layout 坐标/尺寸整数化 + `Str::h`，杜绝注入。
- 缩放不写数据（视口 transform 与存储解耦，存储恒为设计单位）。
- 注释用中文。
- 不按任务提交；全部任务完成且实现评审窗口通过后，做一次构建提交（issue_id 为 null，默认保留工作区改动）。
- 设计基准宽度 1200 设计单位；zoom 仅影响视口。

## Review Focus

- 自由定位前台溢出/重叠（容器高度自动计算 + 窄屏降级 CSS）。
- 设计单位→像素换算取整误差（floor、1200 基准）。
- 无 layout 旧数据回归（`.blk-doc` 顺序渲染不变）。
- 缩放拖放坐标漂移（归一化设计单位，缩放不改存储）。
- layout 注入（坐标非整数/负数/超大值）。

archived-with: 2026-12-07-block-editor-immersive-canvas
---

### Task 1: 数据模型 — layout 字段

**Files:**
- Modify: `app/Blocks.php`（`normalize` 增 `cleanLayout`；块结构加 `layout`）
- Test: `tests/blocks_test.php`

**Interfaces:**
- Consumes: 现有 `normalize()` 块结构
- Produces: 块可含 `layout`；`Blocks::cleanLayout(array): array`（供 Task 2 渲染读取）

- [x] **Step 1: 写失败测试**

在 `tests/blocks_test.php` 增：`cleanLayout` 合法保留（mode/x/y/w/h/z）、越界裁剪（x=99999 上限、z=999 上限）、非法键丢弃、mode 非 flow/free 归 flow、无 layout 不写（normalize 输出无 `layout` 键）。运行确认 RED。

- [x] **Step 2: 实现 `Blocks::cleanLayout` + `normalize` 集成**

`normalize()` 读 `$raw['layout']`，调 `cleanLayout`，非空才写 `$block['layout']`。数值 `max(0,min(99999,(int)))`（z 上限 999）；mode 白名单 flow/free，否则 flow。

- [x] **Step 3: 运行测试确认 GREEN**

Run: `php tests/blocks_test.php`，layout 用例全 PASS。

- [x] **Step 4: 确认 `saveDocument`/`documentOf` 透传 layout，评估 MAX_BYTES**

确认保存后 layout 落库可读回；`MAX_BYTES=240000` 是否够（300 块 × layout），不够则上调并加测试。

archived-with: 2026-12-07-block-editor-immersive-canvas
---

### Task 2: 前台渲染 — 布局画布模式

**Files:**
- Modify: `app/Blocks.php`（`renderDocument` 增布局分支）
- Test: `tests/blocks_render_test.php`

**Interfaces:**
- Consumes: Task 1 的 `layout` 字段
- Produces: `renderDocument` 有 `free` 块时输出 `.blk-doc--free` + 绝对定位；无 layout 输出不变

- [x] **Step 1: 写失败测试**

`blocks_render_test.php` 增：free 块输出 `position:absolute` + left/top、容器 `.blk-doc--free`、flow 块堆叠、混合、窄屏降级标记（CSS class）、坐标注入防御（负/超大）、**无 layout 旧条目输出与现状字节一致**（回归基线）。RED。

- [x] **Step 2: 实现 `renderDocument` 布局分支**

任一块 `layout.mode=free` → 容器 `.blk-doc--free`（`position:relative`，高度=最大 y+h + 边距）；free 块 `position:absolute; left/top/width/z-index`（设计单位→CSS，floor 取整 + `Str::h`）；flow 块块级堆叠。无 layout → 原 `.blk-doc` 顺序，不变。

- [x] **Step 3: 加窄屏降级 CSS 钩子**

`public/assets/app.css`：`.blk-doc--free .blk-wrap` 在 `max-width:640px` 断点 `position:static`（回退堆叠）。

- [x] **Step 4: 运行测试确认 GREEN**

Run: `php tests/blocks_render_test.php`，含「无 layout 不变」基线全 PASS。

> 修复轮（quality review）：`applyVariant` 两条返回路径保留 `layout`；窄屏 CSS 用 `!important` 覆盖内联 width。33/0。

archived-with: 2026-12-07-block-editor-immersive-canvas
---

### Task 3: 编辑画布 — 缩放/平移/自由拖放

**Files:**
- Modify: `views/pages/entry_blocks.php`（viewport + 缩放工具条 + 模式切换 + 隐藏 layout 输入）
- Modify: `public/assets/blocks.js`（缩放/平移/自由拖放/属性面板布局标签）
- Modify: `public/assets/app.css`（viewport/缩放/自由定位块/吸附高亮）
- Test: `tests/blocks_editor_test.php`、`tests/blocks_wysiwyg_test.php`

**Interfaces:**
- Consumes: Task 1 `layout`、Task 2 渲染
- Produces: 画布可缩放/平移/自由拖放；`blocks[uid][layout][...]` 随表单提交

- [x] **Step 1: 写失败测试**

`blocks_editor_test.php` 断言：视图含 `.blk-canvas-viewport`、`[data-zoom-in/out]`、「堆叠/自由」切换、隐藏 `blocks[uid][layout][mode]` 输入；`blocks.js` 含 zoom/pan/drag 逻辑与 `#blk-props` 布局标签。RED。

- [x] **Step 2: 视图加 viewport + 工具条 + 隐藏 layout 输入**

`entry_blocks.php`：画布外包 `.blk-canvas-viewport`，surface `.blk-canvas-surface`；缩放按钮 + 「堆叠/自由」切换；每块增隐藏 `layout` 输入（mode/x/y/w/h/z）。

- [x] **Step 3: blocks.js 缩放/平移**

Ctrl/滚轮 + 按钮改 surface `transform: scale()`（25%–200%）；空格/中键拖 viewport 平移。不写数据。

- [x] **Step 4: blocks.js 自由拖放 + 属性面板布局标签**

块 `pointerdown/move/up` → 视口像素换算设计单位 → 写隐藏 `layout.x/y`；可选 8px 网格吸附；`#blk-props` 增「布局」标签（x/y/w/h/z 数字 + mode 开关）。

- [x] **Step 5: app.css 画布样式**

viewport/surface/缩放/自由定位块/吸附高亮，含移动端。

- [x] **Step 6: 运行测试确认 GREEN**

Run: `php tests/blocks_editor_test.php tests/blocks_wysiwyg_test.php`，画布断言全 PASS。

> 修复轮（spec review）：`cleanLayout` 对 flow+全零/空坐标返回 `[]`，恢复「旧数据字节级不变」存储不变量（unconditional 隐藏输入提交空串不再给旧块加 layout 键）。blocks_test 33/0。

archived-with: 2026-12-07-block-editor-immersive-canvas
---

### Task 4: 全屏沉浸

**Files:**
- Modify: `views/pages/entry_blocks.php`（全屏开关 + `body.blk-fullscreen` + 悬浮工具条）
- Modify: `public/assets/app.css`（全屏样式）
- Test: `tests/blocks_design_test.php`

**Interfaces:**
- Consumes: Task 3 画布
- Produces: 全屏隐藏后台壳、保留保存/预览/浮层

- [x] **Step 1: 写失败测试**

`blocks_design_test.php` 断言：视图含「全屏」按钮、`body.blk-fullscreen` 切换、悬浮工具条（返回/保存/退出）；`#blk-fp` 全屏下仍可打开。RED。

- [x] **Step 2: 视图加全屏开关 + 工具条**

「全屏」按钮 toggle `body.blk-fullscreen`（隐藏 `.sidebar`/`.topbar`，画布占满）；顶部悬浮工具条；sessionStorage 记忆（可选）；`#blk-fp` 浮层全屏可用。

- [x] **Step 3: app.css 全屏样式**

`body.blk-fullscreen` 隐藏侧栏/顶栏、画布全屏、工具条悬浮 + z-index。

- [x] **Step 4: 运行测试确认 GREEN**

Run: `php tests/blocks_design_test.php`，全屏断言全 PASS。

> 遗留 Minor（非阻塞，final review 记录）：全屏工具条 `.fs-zoom-val` 标签与主画布 zoom 标签不同步；z-index 测试断言较宽松（`>1000` 而非 `>2147483000`）。

archived-with: 2026-12-07-block-editor-immersive-canvas
---

### Task 5: 文档与全量回归

**Files:**
- Modify: `views/pages/docs.php`
- Test: 全量 `blocks_*` + `scripts/verify.sh`

**Interfaces:**
- Consumes: Task 1–4
- Produces: 文档章节 + 全绿回归证据

- [x] **Step 1: docs.php 增「布局画布 / 全屏」章节 + 导航**

- [x] **Step 2: 全量块测试 + verify.sh**

Run: `php tests/blocks_test.php tests/blocks_render_test.php tests/blocks_editor_test.php tests/blocks_wysiwyg_test.php tests/blocks_design_test.php`，再 `bash scripts/verify.sh`，全绿。

- [x] **Step 3: php -l 改动 PHP 文件**

archived-with: 2026-12-07-block-editor-immersive-canvas
---

## 完成后

全部任务通过后停在实现评审窗口，等待用户确认；确认后按 `impetus/reference/commit-convention.md` 做一次构建提交（issue_id 为 null，默认保留工作区改动）。
