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
