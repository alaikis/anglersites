# Impetus Design Handoff

- Change: block-editor-page-refactor
- Phase: design
- Mode: compact
- Context hash: e027fad050a2229f6078f3d19965d8d60fd1f566dbeb9eb4851eb970eb769aff

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/block-editor-page-refactor/proposal.md

- Source: openspec/changes/block-editor-page-refactor/proposal.md
- Lines: 1-43
- SHA256: 2dc9fe0faa8847a972a2e41c699b0265a2a4376559c23c5423f02f07c7291853

```md
# 提案：块编辑器页面收尾重构

## 背景

上一轮智能体已经对 `views/pages/entry_blocks.php` 做了未提交的重构：去掉沉浸式站点页头/页脚和旧侧边 iframe 预览，统一顶部操作条，把 AI 助手与组件版本改为折叠区，预览统一走整页浮层。

但重构只完成了一半：视图已删除的标记仍被 `public/assets/blocks.js` 和测试引用，`public/assets/app.css` 残留旧预览/沉浸样式，`tests/blocks_wysiwyg_test.php` 与 `tests/blocks_design_test.php` 共有 3 项断言失败；同时没有变更记录，无法安全验收。

## 目标

- 完成这次重构的收尾：页面结构、前端脚本、样式与测试保持一致。
- 保持块渲染、拖拽排序、属性/设计面板、AI 生成与建议、组件版本等现有能力不变。
- 所有块编辑器测试通过，改动 PHP 文件语法检查通过。

## 非目标

- 不新增编辑功能，不调整 `Blocks` 数据模型或前台渲染输出。
- 不重做拖拽交互、AI 行为或设备预览逻辑。
- 不包含线上发布后的人工验收（沿用既有发布流程）。

## 变更内容

- 视图：保留统一页面头（返回/标题/设备宽度/整页预览/看前台/保存）；AI 助手与组件版本保持可折叠；不再输出沉浸页头页脚与旧侧边预览 DOM。
- 前端：删除失效的旧预览切换脚本；保留整页浮层、设备宽度、拖拽、AI 生成/建议逻辑。
- 样式：删除 `.blk-preview-*`、`body.blk-immersive`、`.blk-site-head*`、`.blk-site-foot` 等不再使用的规则。
- 测试：更新 `tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php`，改为断言新页面结构与新预览入口。

## 能力影响

### 新增能力

- 无

### 修改能力

- `block-editor-wysiwyg`：整页预览入口由侧边 iframe 切换改为整页浮层（`data-open-canvas` + `#blk-fp` / `#blk-fp-frame`）。
- `block-editor-design`：移除沉浸模式（`blk-immersive`、站点页头/页脚），保留逐块样式与设计面板。

## 影响面

- 代码：`views/pages/entry_blocks.php`、`public/assets/blocks.js`、`public/assets/app.css`、`tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php`
- 数据与路由：无变化。
- 兼容性：已有块与组件版本数据不变；前台渲染不变。
```

## openspec/changes/block-editor-page-refactor/design.md

- Source: openspec/changes/block-editor-page-refactor/design.md
- Lines: 1-49
- SHA256: f0ba5666b1992a19670489d68b2e3ed837964fdd1c547506549ed6d4180a9eba

```md
# 设计（高层）：块编辑器页面收尾重构

## 现状与差距

- 已实现：`entry_blocks.php` 已改为统一页面头、折叠 AI 面板、折叠组件版本、整页浮层预览。
- 缺口：
  - `blocks.js` 仍保留旧预览切换 IIFE，引用已删除的 `#blk-preview-wrap` / `#blk-preview-frame`。
  - `app.css` 仍有旧预览与沉浸模式死规则。
  - `blocks_wysiwyg_test.php`、`blocks_design_test.php` 仍断言已删除的标记，导致 3 项失败。

## 页面结构决策

自顶向下固定为：

1. `page-head`：返回编辑、页面标题、设备宽度（桌面/平板/手机）、整页预览、看前台、保存页面。
2. 折叠的 AI 助手（`details.card#ai-panel`）。
3. `blk-editor` 三栏：组件库、画布表单（`#blocks-form`）、属性面板（`#blk-props`）。
4. 折叠的组件版本（`details.card#block-variants`）。
5. 整页浮层 `#blk-fp`（`#blk-fp-frame` iframe + 浮层组件库/属性区）。

## 关键决策

- **预览唯一入口**：`[data-open-canvas]` 打开 `#blk-fp`；移除旧的 `data-toggle-preview` 侧边预览机制。
- **保存入口**：顶部按钮通过 `form="blocks-form"` 提交同一表单，底部保存条保留，二者提交内容一致。
- **取消沉浸模式**：不再向 `body` 注入 `blk-immersive`，后台侧栏/顶栏正常显示，避免与后台外壳冲突。
- **设备宽度**：按钮继续约束 `#block-list` 的最大宽度，不涉及 iframe 预览。

## 前端清理

- 删除 `blocks.js` 中旧预览切换 IIFE（约 455-468 行），不触碰 AI 生成/建议、拖拽、设备宽度与整页浮层逻辑。
- 确认无脚本再引用 `data-toggle-preview`、`blk-preview-wrap`、`blk-preview-frame`、`blk-immersive`、`blk-site-head`、`blk-site-foot`。

## 样式清理

- 删除 `.blk-preview-wrap`、`.blk-preview-wrap.open`、`.blk-preview-frame`、`.blk-preview-close`。
- 删除 `body.blk-immersive ...`、`.blk-site-head*`、`.blk-site-foot`、`.blk-immersive .blk-props ...`。
- 保留 `.blk-device.is-active` 等仍在使用的规则。

## 测试与验证策略

- `blocks_wysiwyg_test.php`：改为断言 `data-open-canvas` 与 `blk-fp-frame`，并断言 `blocks.js` 不再包含 `blk-preview-wrap`。
- `blocks_design_test.php`：移除 immersive / site-head 断言，改为断言统一页面头与整页浮层结构。
- 回归：`blocks_test.php`、`blocks_render_test.php`、`blocks_editor_test.php` 必须保持全绿。
- 语法：对改动的 PHP 文件运行 `php -l`。

## 数据流与边界

- 无数据库迁移、无新增路由、无接口变更。
- 块提交字段命名（`blocks[uid][data]`、`blocks[uid][style]`）保持不变，保存/分身/渲染路径不受影响。
```

## openspec/changes/block-editor-page-refactor/tasks.md

- Source: openspec/changes/block-editor-page-refactor/tasks.md
- Lines: 1-18
- SHA256: 2a3765cbd41f610411d8fd5c3ed9e4924bf978864afcd722844428216a184cc9

```md
# 任务：块编辑器页面收尾重构

## 1. 清理前端与样式

- [ ] 1.1 删除 `public/assets/blocks.js` 中旧预览切换 IIFE（`data-toggle-preview` / `blk-preview-wrap` / `blk-preview-frame`）
- [ ] 1.2 删除 `public/assets/app.css` 中旧预览规则（`.blk-preview-*`）与沉浸模式规则（`blk-immersive`、`.blk-site-head*`、`.blk-site-foot`）
- [ ] 1.3 全仓确认无残留引用：`data-toggle-preview`、`blk-preview-wrap`、`blk-preview-frame`、`blk-immersive`、`blk-site-head`、`blk-site-foot`

## 2. 更新测试断言

- [ ] 2.1 更新 `tests/blocks_wysiwyg_test.php`：整页预览断言改为 `data-open-canvas` + `blk-fp-frame`，并断言 `blocks.js` 不再含 `blk-preview-wrap`
- [ ] 2.2 更新 `tests/blocks_design_test.php`：移除 immersive / `.blk-site-head` 断言，改为统一页面头与整页浮层结构断言

## 3. 验证

- [ ] 3.1 对改动的 PHP 文件运行 `php -l` 语法检查
- [ ] 3.2 运行 `php tests/blocks_test.php`、`tests/blocks_render_test.php`、`tests/blocks_editor_test.php`、`tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php` 全部通过
- [ ] 3.3 核对 `views/pages/entry_blocks.php` 未提交重构与 proposal/design 描述一致（dirty worktree 归因）
```

## openspec/changes/block-editor-page-refactor/specs/block-editor-design/spec.md

- Source: openspec/changes/block-editor-page-refactor/specs/block-editor-design/spec.md
- Lines: 1-8
- SHA256: 6e12b3000f7eb3eecca7be985b7d1fd771085ed75bc96f6734527002a3708d04

```md
# block-editor-design delta spec

## REMOVED Requirements

### Requirement: 沉浸式编辑画布
**Reason**: 重构后块编辑器不再进入沉浸模式；后台侧栏/顶栏保持显示，页面通过统一 `page-head` 与整页预览浮层提供编辑体验，避免与后台外壳冲突。

**Migration**: 无需数据迁移。移除 `blk-immersive` 注入、`.blk-site-head`、`.blk-site-foot` 及相关样式；需要整页查看时使用「整页预览」浮层（`#blk-fp`）。
```

## openspec/changes/block-editor-page-refactor/specs/block-editor-wysiwyg/spec.md

- Source: openspec/changes/block-editor-page-refactor/specs/block-editor-wysiwyg/spec.md
- Lines: 1-15
- SHA256: 91f04df57bab3f322b3740a5ff6b0c1668b2c34e402c3de62a7b4b56af243b53

```md
# block-editor-wysiwyg delta spec

## MODIFIED Requirements

### Requirement: 整页预览
块编辑器 SHALL 提供整页预览，在真实主题下展示当前内容；预览 MUST 通过页面顶部「整页预览」入口（`data-open-canvas`）打开整页浮层（`#blk-fp`），浮层内 iframe（`#blk-fp-frame`）加载签名预览地址。旧的侧边 iframe 切换入口（`data-toggle-preview`）MUST NOT 再作为预览入口。

#### Scenario: 打开整页预览
- **WHEN** 点击「整页预览」
- **THEN** 打开 `#blk-fp` 浮层，`#blk-fp-frame` 展示真实主题下的页面
- **AND** 浮层可关闭并返回编辑画布

#### Scenario: 不再使用旧侧边预览
- **WHEN** 打开块编辑器页面
- **THEN** 页面不包含 `data-toggle-preview` 入口与 `#blk-preview-frame` 元素
```

