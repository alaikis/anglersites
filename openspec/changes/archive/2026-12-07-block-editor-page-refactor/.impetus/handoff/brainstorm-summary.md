# Brainstorm 摘要（恢复检查点）

- Change: `block-editor-page-refactor`
- 阶段：design（brainstorming 已完成，用户已确认方案 A）

## 确认的方案

就地收尾上一智能体的块编辑器页面重构，不推翻既有页面结构：

- 保留统一 `page-head`、折叠 AI 助手、三栏 `blk-editor`、折叠组件版本、`#blk-fp` 整页浮层。
- 删除 `public/assets/blocks.js` 中旧 `[data-toggle-preview]` 预览切换 IIFE。
- 删除 `public/assets/app.css` 中 `.blk-preview-*`、`body.blk-immersive`、`.blk-site-head*`、`.blk-site-foot` 等死规则。
- 更新 `tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php` 为断言新结构与整页浮层入口。
- 不触碰 `Blocks` 数据模型、渲染、拖拽、AI、设备宽度、组件版本逻辑。

## 权衡与风险

- 不选回退方案：与“完成重构”目标相反。
- 不选重写/新预览系统：超出修复范围、引入无必要风险。
- 主要风险是残留引用未被清除（测试失败或前端报错），用全仓 grep、5 个块测试与 `php -l` 兜底。
- 无数据迁移、无路由/API 变更。

## 测试策略

- `tests/blocks_test.php`、`tests/blocks_render_test.php`、`tests/blocks_editor_test.php` 回归全绿。
- `tests/blocks_wysiwyg_test.php`、`tests/blocks_design_test.php` 更新断言后全绿。
- 改动 PHP 文件运行 `php -l`。

## Spec Patches（待写回 delta spec）

- `block-editor-wysiwyg`：`整页预览` 修改为整页浮层（`[data-open-canvas]` 打开 `#blk-fp`，内含 `#blk-fp-frame`）。
- `block-editor-design`：移除 `沉浸式编辑画布` 要求（不再注入 `blk-immersive`，不再渲染站点页头/页脚，后台外壳正常显示）。
