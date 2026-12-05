# 任务：块编辑器可视化画布 + 内联分身 + AI

> 每任务验收后勾选并补证据。大改造，优先画布与提交正确性。

## C. 可视化画布

- [x] **C1 真实渲染画布**
  - `.blk-canvas` 每块用 `Blocks::renderBlock($block,$ctx)` 渲染真实 HTML，外层 `article.blk-node[data-ref]`；新增块经组件库插入并服务端渲染；保留隐藏输入 `blocks[uid][...]`，DOM 顺序=提交顺序。
  - 验收：画布块外观接近前台；保存后前台一致；顺序正确。

- [x] **C2 浮动块工具条**
  - hover/选中显示浮层工具条（拖动排序/上移/下移/克隆/删除/分身/AI）；`position:absolute` 定位。
  - 验收：工具条操作生效；拖动排序保存顺序正确。

- [x] **C3 浮动/停靠属性面板**
  - 点选块→属性面板渲染其字段（`partial/block_field` 同名输入），实时写回块内隐藏输入；窄屏抽屉。
  - 验收：右栏/浮层编辑即时同步；提交完整。

- [x] **C4 整页预览切换**
  - 编辑/预览切换：`iframe src=/preview/{slug}/{entryPath}`（签名预览）。
  - 验收：iframe 在真实主题下展示；切换不丢编辑内容。

## V. 内联组件分身（去文案）

- [x] **V1 内联分身面板**
  - 选中块→分身面板：列出 variants、新建（目标块预填/名称/条件构建器/替换 payload）、启停、删除（复用现有端点）+ 命中（只读 preview）。
  - 移除说明性 `<p>` 与空态提示，改可用控件。
  - 验收：可就地增改/停用分身；命中状态正确；无冗余文案。

## A. AI 协助

- [x] **A1 AI 生成块**
  - `POST .../entries/{id}/blocks/ai/generate`（prompt/type）→ `Ai`→`Blocks::cleanPayload`→ 返回 `{block, html}`；前端预览确认插入。
  - 验收：生成→预览→插入；输出净化；不落库直到保存。

- [x] **A2 AI 改写选中块（提可见性）**
  - 复用 `blockAiRewrite`，入口置于浮动工具条。
  - 验收：选中块可触发改写并应用。

- [x] **A3 AI 建议分身**
  - `POST .../blocks/variants/ai-suggest`（ref/受众提示）→ 返回 conditions+payload；前端预填分身表单，一键保存。
  - 验收：建议结构合法；一键采用。

- [x] **A4 AI 整页大纲（提可见性）**
  - 复用 `entryOutline`，入口置于顶部 AI 面板。
  - 验收：可用。

## T. 测试与回归

- [x] **T1 `tests/blocks_wysiwyg_test.php`**：画布 renderBlock、data-ref、保存顺序、分身端点复用、AI 生成/建议端点（mock Ai）。
- [x] **T2 回归**：blocks/collections/variant/preview/access/seo 等全绿；`php -l`/`node --check`。

