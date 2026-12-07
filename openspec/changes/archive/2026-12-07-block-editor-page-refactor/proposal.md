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
- `variant-snapshot`（verify-fail 回补扩范围）：修正分身引用灵魂时的条件接管逻辑——`create()` 与 `update()` 一致，引用灵魂时自身条件落库清空、渲染仅用灵魂条件（不 AND），修复 soul_test 命中失败。

## 影响面

- 代码：`views/pages/entry_blocks.php`、`public/assets/blocks.js`、`public/assets/app.css`、`tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php`
- 数据与路由：无变化。
- 兼容性：已有块与组件版本数据不变；前台渲染不变。
