# 任务：块编辑器沉浸画布 + Wix 式 Design 模式

> 每任务验收后勾选并补证据。优先样式模型与前台一致，再做画布即时与沉浸。

## S. 样式模型

- [x] **S1 块 style 存储与净化**
  - `Blocks::normalize` 保留 `style`；新增 `cleanStyle`（白名单：bg/color `#hex`、font_size/line_height/padding/margin/radius/max_width 范围、font_family/align 枚举）；`styleToCss` 输出受控内联样式。
  - 验收：`blocks_design_test` 断言非法被拒/裁剪、styleToCss 无注入。

- [x] **S2 前台包裹应用**
  - `renderDocument` 每块包裹 `<div class="blk-wrap" data-blkref style="...">`。无 style 输出空。
  - 验收：渲染含 blk-wrap 且应用样例样式；回归前台不破。

## C. 编辑器画布即时

- [x] **C1 画布节点样式 + 隐藏输入**
  - `.blk-node-visual` 绑定 `styleToCss(block.style)`；块卡加隐藏 `blocks[uid][style][key]`。
  - 验收：保存带 style 的块，前台一致。

- [x] **C2 右栏「内容/设计」标签 + 设计面板**
  - 右栏标签切换；设计面板控件（背景/文字色/字号/字体/行高/内边距/外边距/圆角/最大宽度/对齐）→ 改隐藏输入 + 即时应用 CSS。
  - 验收：改样式画布即时变化；切块加载对应值；清空恢复默认。

## M. 沉浸画布

- [x] **M1 沉浸 body + 站点框架**
  - 块编辑页 body 加 `blk-immersive`（隐藏 sidebar/topbar、main 全宽）；画布上注入站点页头（品牌+菜单）、下注入页脚（footer token）。
  - 验收：进入为沉浸，离开恢复；页头/页脚按站点 tokens 呈现。

## T. 测试与回归

- [x] **T1 `tests/blocks_design_test.php`**：cleanStyle/styleToCss/normalizeDocument 保留/ renderDocument 包裹 / 视图-前端源码断言（沉浸 class、标签、设计控件、styleToCss）。
- [x] **T2 回归**：blocks_wysiwyg/blocks_editor/preview/access 全绿；`php -l`/`node --check`。

