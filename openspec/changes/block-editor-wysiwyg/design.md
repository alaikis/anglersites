# 设计：块编辑器可视化画布 + 内联分身 + AI

## 总体

把 `entry_blocks.php` 从“表单卡片列表”升级为“真实渲染画布 + 浮动工具条/属性面板 + 内联分身 + AI”，复用服务端渲染 `Blocks::renderBlock` 与既有 variants/AI 能力。保持块为流式栈（拖拽排序），不做自由绝对定位。

## 1. 画布（真实渲染）

- 每块容器：`<article class="blk-node" data-ref data-uid>` 内放 `Blocks::renderBlock($block, $ctx)` 的真实 HTML（服务端已净化）。
- hover/选中：浮层工具条（拖动排序、上/下移、克隆、删除、分身、AI），绝对定位于该块右上角（`position:absolute`，画布 `position:relative`）。
- 新增：左组件库点击 → 追加块 → 服务端渲染该块 HTML 插入画布。
- 提交：保留隐藏输入 `blocks[uid][id/type/data]`（每块内），DOM 顺序=提交顺序；属性面板编辑写回隐藏输入（沿用 `partial/block_field` 名称）。
- 与前端一致：画布用站点 `Templates::active()` 的 tokens/CSS 作为作用域样式，尽量接近真实外观；另提供“整页预览”切换。

## 2. 属性面板（浮动/停靠）

- 点选块：面板（右栏停靠或浮层）渲染该块字段（`partial/block_field`，同名输入）；实时写回块内隐藏输入。
- 收起/展开、窄屏抽屉。

## 3. 整页预览（iframe）

- 切换“编辑/预览”：`<iframe src="/preview/{slug}/{entryPath}">`（复用签名预览 `Preview::attach`），在真实主题下看草稿/线上；`entryPath` 由集合 url_pattern 推导。

## 4. 内联组件分身（去文案）

- 选中块 → 面板“分身”区：列出该块 variants（注入 JSON），提供新建/启停/删除（复用 `POST /blocks/variants/save|{id}/toggle|{id}/delete`）+ 命中状态（只读 `GET /blocks/variants/preview`）。
- 新建用内联表单（目标块预填当前 ref、名称、条件构建器、替换 payload），**移除**“这个页面还没有组件分身 / 先把块加到页面…”等说明性 `<p>`，改为可用控件与空态一行操作。

## 5. AI 协助（四件套）

- **生成块**：新端点 `POST /admin/s/{site}/entries/{id}/blocks/ai/generate`（body: prompt、type?）→ 调 `Ai` 生成块 payload → `Blocks::cleanPayload` → 返回 `{block, html}`（`renderBlock` 预览）→ 前端确认后插入。
- **改写选中块**：复用 `blockAiRewrite`（润色/扩写/精简/校对/语气/翻译），提到浮动工具条。
- **建议分身**：新端点 `POST /admin/s/{site}/blocks/variants/ai-suggest`（body: ref、目标/受众提示）→ 返回建议条件+替换文案 → 前端预填分身表单，一键保存（复用 `blockVariantSave`）。
- **整页大纲**：复用 `entryOutline`，入口放顶部 AI 面板。
- 统一 AI 入口：选中块工具条“AI”菜单 + 顶部“AI 面板”。

## 6. 约束

- 块 HTML 由 `Blocks::renderBlock` 服务端出（已净化）；AI 输出经 `Blocks::cleanPayload`/`Render::sanitizeHtml`；所有插值 `Str::h()`；CSRF 沿用。
- 无 schema 变更。

## 测试策略

- `tests/blocks_wysiwyg_test.php`：
  - 画布渲染：`Blocks::renderBlock` 对样例块输出含预期片段；块容器带 `data-ref`。
  - 保存顺序=DOM 顺序（沿用序列化）。
  - 内联分身端点复用 + 命中预览只读。
  - AI 生成块端点：mock `Ai` 返回 → 经 `cleanPayload` → 返回 html（不落库）。
  - AI 建议分身：返回结构含 conditions/payload。
- 回归：现有 blocks/collections/variant/preview/access。

## 权衡

- 选“服务端渲染画布”而非 iframe 内直接编辑：复用 `renderBlock`、避免 postMessage 复杂桥接；真实主题外观由“整页预览 iframe”补足。
- 保持流式块栈（非自由画布）：符合现有数据结构与排序语义，风险低。
- AI 端点统一走 `Ai`，前端只负责预览/确认/插入。
