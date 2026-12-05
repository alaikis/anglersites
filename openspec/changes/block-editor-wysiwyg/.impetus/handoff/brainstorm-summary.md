# Brainstorm Summary：block-editor-wysiwyg

> change: `block-editor-wysiwyg`。阶段：design。

## 已确认
- 画布用 `Blocks::renderBlock` 服务端真实渲染 + 浮动工具条 + 浮动/停靠属性面板；块为流式栈（拖拽排序），非自由绝对定位。
- 整页预览用 iframe `/preview/{slug}/{entryPath}`。
- 内联组件分身面板（去说明文案），复用 variants 端点 + 只读命中预览。
- AI 四件套：生成块（新端点）、改写（复用）、建议分身（新端点）、整页大纲（复用）。
- 无 schema 变更。

## 关键
- 提交完整性：每块隐藏输入 `blocks[uid][id/type/data]`，DOM 顺序=提交顺序；属性面板写回同名输入。
- 安全：renderBlock 净化；AI 输出 cleanPayload/sanitizeHtml；Str::h；CSRF。

## 测试
- `blocks_wysiwyg_test`：renderBlock 输出、data-ref、保存顺序、分身端点、AI 生成/建议(mock Ai)。回归。
