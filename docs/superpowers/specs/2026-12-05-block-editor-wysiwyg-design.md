---
impetus_change: block-editor-wysiwyg
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-05-block-editor-wysiwyg
status: final
---

# 技术设计：块编辑器可视化画布 + 内联分身 + AI

> canonical spec = `openspec/changes/block-editor-wysiwyg/specs/block-editor-wysiwyg/spec.md`。

## 意图

把块编辑器从“表单卡片”升级为“真实渲染画布 + 浮动工具条/属性 + 内联分身 + AI”，复用 `Blocks::renderBlock/renderDocument` 与既有 variants/AI；保持流式块栈与数据结构。

## 约束

- 服务端渲染 `Blocks::renderBlock`（已净化）；AI 输出经 `Blocks::cleanPayload`/`Render::sanitizeHtml`；`Str::h()`；CSRF；无 schema 变更。
- 提交完整性：`blocks[uid][id/type/data]` 隐藏输入，DOM 顺序=提交顺序。

## 1. 画布
- 每块：`<article class="blk-node" data-ref data-uid>` 内含 `Blocks::renderBlock($block,$ctx)` HTML；hover/选中浮层工具条（`position:absolute`）。
- 新增块：组件库点击→追加→服务端渲染插入；拖拽排序（HTML5 DnD）重排 DOM。
- 作用域样式：画布容器挂站点 `Templates::active()` tokens/CSS，接近前台。

## 2. 属性面板
- 点选块→面板渲染 `partial/block_field`（同名输入）实时写回块内隐藏输入；浮动/停靠，窄屏抽屉。

## 3. 整页预览
- 编辑/预览切换：`<iframe src="/preview/{slug}/{entryPath}">`（`Preview::attach` 签名）。

## 4. 内联组件分身（去文案）
- 选中块→面板：列 variants、新建（ref 预填/名称/条件/替换）、启停、删除（复用 `POST /blocks/variants/*`）、命中（`GET /blocks/variants/preview`）；移除说明性 `<p>`/空态提示。

## 5. AI
- 生成块：`POST .../entries/{id}/blocks/ai/generate`（prompt/type）→`Ai`→`cleanPayload`→返回 `{block,html}`；前端预览→插入（不落库直到保存）。
- 改写：复用 `blockAiRewrite`，入口浮动工具条。
- 建议分身：`POST .../blocks/variants/ai-suggest`（ref/受众）→ 返回 conditions+payload，前端预填一键保存。
- 大纲：复用 `entryOutline`，顶部 AI 面板。

## 数据流
编辑画布 → 隐藏输入序列化 → `entryBlocksSave`（不变）；分身/AI → 各自端点。

## 测试
- `tests/blocks_wysiwyg_test.php`：renderBlock 输出含片段、`data-ref`、保存顺序、分身端点复用、AI 生成/建议（mock `Ai`）。
- 回归 blocks/collections/variant/preview/access/seo。

## 权衡
- 服务端渲染画布 + 预览 iframe（非 iframe 内直接编辑）：复用 renderBlock、避免 postMessage 桥；真实主题由 iframe 补足。
- 流式块栈（非自由画布）：契合现有数据结构/排序。
