# Impetus Design Handoff

- Change: block-editor-immersive-canvas
- Phase: design
- Mode: compact
- Context hash: 43618dab26e5c6eb0b7fe3c8197734df490baa7f07c9dc6edf0ac5452bb3abee

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/block-editor-immersive-canvas/proposal.md

- Source: openspec/changes/block-editor-immersive-canvas/proposal.md
- Lines: 1-50
- SHA256: 8e18474bc07c515a42ff67818e63d71e5ac0fafe4373e7895f3b2684934fda2a

```md
# 提案：块编辑器全屏沉浸 + Wix 式自由定位画布

## 背景

当前块编辑页（`views/pages/entry_blocks.php`）是常规后台壳内编辑：保留侧栏/顶栏，画布是固定宽度纵向块卡片流。`block-editor-page-refactor` 已去掉旧的沉浸模式与侧边预览，改用整页预览浮层。

用户要更强的可视化编辑体验，对标 Wix：
1. **全屏沉浸**：编辑时隐藏后台壳，专注画布。
2. **PS 式主体区域**：中间可缩放/平移的画布，周围工具/属性面板。
3. **完全 Wix 自由定位**：元素可拖到画布任意位置（绝对定位），而非仅文档流堆叠。

第 3 项是最大改动：会引入布局坐标、改变块数据模型与前台渲染方式。

## 目标

- 编辑页提供全屏沉浸模式（可开可关，非强制）。
- 画布支持缩放（zoom）与平移（pan），呈现「无限画布」观感。
- 每个块可自由拖放到画布任意位置（x/y 坐标 + 尺寸 + 层叠），所见即所得。
- 前台渲染按布局坐标定位块，保留原「纵向堆叠」作为无布局数据的回退。
- 不破坏既有块数据：无布局字段的旧条目仍按文档流渲染。

## 非目标

- 不做多人协作编辑、块级独立权限。
- 不做图形/位图编辑（PS 的图层像素操作），只做「块 = 组件」的自由摆放。
- 不引入前端框架（仍原生 JS + 服务端渲染）。
- 不重做块组件类型与分身/AI 能力（沿用现有 `Blocks` / `Variants` / `Ai`）。

## 方案要点

- **数据模型**：块新增 `layout` 字段（`{x, y, w, h, z, mode}`），`mode` ∈ `flow`（默认，文档流）/ `free`（绝对定位）。存于 `entries.data_json._blocks`，**不新增表**。`Blocks::normalize` 清洗 layout，越界裁剪。
- **前台渲染**：`Blocks::renderDocument` 增「布局画布」模式——`free` 块输出 `position:absolute` + 坐标，`flow` 块保持原顺序；整页容器按最大尺寸定高。无 layout 的旧条目全部走 `flow`，零迁移。
- **编辑画布**：`blocks.js` 加缩放/平移（CSS transform scale + 拖拽平移）、块自由拖放（pointer 坐标 → 归一化布局单位）。
- **全屏沉浸**：`entry_blocks.php` 加「全屏」开关（`body.blk-fullscreen` 隐藏后台壳侧栏/顶栏，仅留画布 + 顶部工具条）；可选，默认关。
- **安全**：layout 坐标/尺寸走数值白名单裁剪；渲染坐标走 `Str::h`/整数化，杜绝注入。

## 影响

- 数据库：无新表（layout 落 `data_json._blocks`）。
- 路由：块保存路由不变（layout 随 `blocks[uid]` 提交）；可能新增「全屏预览」无（复用现有预览）。
- 后台：`entry_blocks.php` 加全屏开关 + 画布缩放/平移/自由拖放；`app.css` 加画布与全屏样式。
- 兼容：旧条目无 layout → 全部 `flow`，前台渲染不变；零迁移。

## 验收

- 全屏开关可隐藏/恢复后台壳，画布聚焦。
- 画布可缩放（如 25%–200%）与平移，块跟随。
- 块可拖到任意位置并保存，前台按坐标渲染；拖动顺序不影响数据（layout 优先）。
- 无布局字段的旧条目前台渲染与现状完全一致。
- `blocks_*` 测试 + layout 专项测试全绿；`php -l` 无语法错误。
```

## openspec/changes/block-editor-immersive-canvas/design.md

- Source: openspec/changes/block-editor-immersive-canvas/design.md
- Lines: 1-57
- SHA256: 555ae4b34ad5414dea97213600a1ae0ebdfa54ce136a0634533616507b1c42eb

```md
# 设计（高层）：全屏沉浸 + Wix 式自由定位画布

## 能力边界

- **全屏沉浸**：`entry_blocks.php` 加「全屏」按钮，切换 `body.blk-fullscreen`——隐藏 `.sidebar`/`.topbar`，画布占满视口，顶部悬浮一条工具条（返回/保存/退出全屏）。默认关，可记忆（sessionStorage）。
- **缩放/平移**：画布容器 `.blk-canvas-viewport` 用 `transform: scale()` 实现 zoom（25%–200%），`overflow:auto` + 拖拽平移实现 pan。块坐标以「设计单位」存，渲染时乘 zoom。
- **自由定位**：块加 `layout` 字段。`mode=flow` 保持文档流；`mode=free` 绝对定位（x/y/w/h/z）。

## 数据模型（关键决策）

- 块结构从 `{id,type,data,style,note}` 扩展为 `{id,type,data,style,note,layout}`。
- `layout = {mode: 'flow'|'free', x:int, y:int, w:int, h:int, z:int}`，坐标/尺寸为**整数设计单位**（0–99999），`z` 层叠（0–999）。
- `Blocks::normalize` 增 `cleanLayout`：mode 白名单，数值 `max(0, min(99999, (int)))` 裁剪，非法键丢弃。无 layout → 不写（旧数据零变化）。
- `saveDocument` 的 `MAX_BYTES` 可能需上调（layout 增大体积），按实际评估。

## 前台渲染

- `renderDocument` 增参数或自动判定：若任一块有 `layout`，输出布局画布容器 `.blk-doc.blk-doc--free`（`position:relative`，高度=最大 y+h）；`free` 块 `position:absolute; left/top/width/z-index`；`flow` 块保持块级堆叠。
- 无 layout → 原 `.blk-doc` 顺序渲染，**像素级不变**（回归基线）。
- 响应式：`free` 块在窄屏可回退为 `flow`（断点配置），避免绝对定位溢出。

## 编辑画布

- `blocks.js`：
  - 缩放：`[data-zoom-in/out]` + Ctrl/滚轮，改 viewport `scale`。
  - 平移：中键/空格拖拽 viewport 滚动。
  - 自由拖放：块 `pointerdown` → 记录偏移，`pointermove` 改块 `layout.x/y`（归一化到设计单位），写回隐藏 `layout` 输入；吸附（对齐/网格）可选。
  - 工具条切换「堆叠 / 自由」布局模式（整页或逐块）。
- 属性面板（`#blk-props`）增「布局」标签：x/y/w/h/z 数字输入 + mode 开关。

## 全屏沉浸

- 独立于画布模式：全屏只是隐藏后台壳，画布逻辑复用。
- 整页预览浮层（`#blk-fp`）在全屏下仍可打开。

## 安全与兼容

- layout 渲染坐标全部 `Str::h` + 整数，杜绝 `style` 注入。
- 旧条目零迁移（无 layout = 全 flow）。
- 分身/AI 对块的覆盖逻辑不变（layout 是块属性，payload 不覆盖 layout，除非新增需求）。

## 风险

| 风险 | 缓解 |
|---|---|
| 绝对定位前台溢出/重叠 | 高度按内容计算 + 响应式回退 flow |
| 数据体积膨胀 | MAX_BYTES 评估上调 + layout 仅 free 块写 |
| 缩放坐标换算误差 | 统一设计单位，zoom 只影响视口 transform，不影响存储 |
| 自由定位破坏可访问性 | flow 为默认，free 可选；保留 DOM 顺序 |

## 分阶段（供 build 拆 task）

1. 数据模型：`layout` 字段 + `cleanLayout` + normalize/saveDocument（含测试）。
2. 前台渲染：布局画布模式 + 响应式回退（含渲染测试）。
3. 编辑画布：缩放/平移 + 自由拖放 + 属性面板布局标签（含 blocks.js 测试）。
4. 全屏沉浸：开关 + 样式 + 工具条（含视图断言）。
5. 全量回归 + 文档。
```

## openspec/changes/block-editor-immersive-canvas/tasks.md

- Source: openspec/changes/block-editor-immersive-canvas/tasks.md
- Lines: 1-43
- SHA256: 85ebf48163c2e1513156b099dc16beb0e82f30e538953b4aa34a6dac9c7b4dd3

```md
# 任务：块编辑器全屏沉浸 + Wix 式自由定位画布

## 阶段 1：数据模型（layout 字段）

- [ ] 1.1 `app/Blocks.php`：块结构增 `layout` 字段，`normalize()` 调 `cleanLayout()`（mode 白名单 flow/free，x/y/w/h 0–99999、z 0–999 整数裁剪，非法键丢弃；无 layout 不写）
- [ ] 1.2 `saveDocument`/`documentOf` 透传 layout；评估 `MAX_BYTES` 是否需上调
- [ ] 1.3 `tests/blocks_test.php` 增 layout 清洗用例（合法保留、越界裁剪、非法键丢弃、无 layout 旧数据不变）

## 阶段 2：前台渲染（布局画布）

- [ ] 2.1 `app/Blocks.php` `renderDocument`：任一块有 `layout` 时输出 `.blk-doc.blk-doc--free`（容器 `position:relative`，高度=最大 y+h），`free` 块 `position:absolute`（left/top/width/z-index），`flow` 块保持块级堆叠
- [ ] 2.2 坐标渲染全部整数化 + `Str::h`，杜绝 style 注入
- [ ] 2.3 响应式回退：窄屏（断点）`free` 块降级为 `flow`（CSS media query 或渲染参数）
- [ ] 2.4 无 layout 旧条目 `.blk-doc` 顺序渲染像素级不变（回归基线）
- [ ] 2.5 `tests/blocks_render_test.php` 增布局渲染用例（free 定位、flow 堆叠、混合、响应式、注入防御、旧数据不变）

## 阶段 3：编辑画布（缩放/平移/自由拖放）

- [ ] 3.1 `views/pages/entry_blocks.php`：画布 viewport（`.blk-canvas-viewport`）+ 缩放工具条（`[data-zoom-in/out]`）+ 「堆叠/自由」模式切换
- [ ] 3.2 块增隐藏 `layout` 输入（`blocks[uid][layout][mode/x/y/w/h/z]`），随表单提交
- [ ] 3.3 `public/assets/blocks.js`：缩放（Ctrl/滚轮 + 按钮，25%–200%，transform scale）+ 平移（空格/中键拖拽 viewport）
- [ ] 3.4 `blocks.js`：块自由拖放（pointer 事件 → 归一化设计单位 → 写回 layout.x/y），可选吸附对齐
- [ ] 3.5 `#blk-props` 属性面板增「布局」标签（x/y/w/h/z 数字 + mode 开关）
- [ ] 3.6 `public/assets/app.css`：画布 viewport、缩放、自由定位块、吸附高亮样式（含移动端）
- [ ] 3.7 `tests/blocks_editor_test.php` / `blocks_wysiwyg_test.php` 增画布缩放/平移/拖放/布局面板断言

## 阶段 4：全屏沉浸

- [ ] 4.1 `views/pages/entry_blocks.php`：「全屏」按钮 + `body.blk-fullscreen` 隐藏 `.sidebar`/`.topbar`，顶部悬浮工具条（返回/保存/退出全屏）
- [ ] 4.2 sessionStorage 记忆全屏偏好（可选）
- [ ] 4.3 `public/assets/app.css`：全屏样式（画布占满视口、工具条悬浮、z-index）
- [ ] 4.4 整页预览浮层（`#blk-fp`）全屏下仍可打开
- [ ] 4.5 `tests/blocks_design_test.php` 增全屏断言（开关、后台壳隐藏、工具条）

## 阶段 5：文档与全量回归

- [ ] 5.1 `views/pages/docs.php` 增「布局画布 / 全屏」章节
- [ ] 5.2 全量 `php tests/blocks_*.php` + `bash scripts/verify.sh` 通过
- [ ] 5.3 `php -l` 改动 PHP 文件无语法错误

## 未纳入（后续）

- 多人协作、块级权限、图形/位图图层操作、网格吸附高级规则、移动端自由定位优化
```

## openspec/changes/block-editor-immersive-canvas/specs/block-canvas-layout/spec.md

- Source: openspec/changes/block-editor-immersive-canvas/specs/block-canvas-layout/spec.md
- Lines: 1-44
- SHA256: 7aad9a8cabe585f2d15ba3e97536a1fb6a959ef266e2e52d74f755b7148a259a

```md
# block-canvas-layout delta spec

## ADDED Requirements

### Requirement: 块支持自由定位布局
块编辑器 SHALL 支持为每个块设置自由定位布局（`layout`：`mode`、`x`、`y`、`w`、`h`、`z`）；`mode=free` 的块 MUST 在画布与前台按坐标绝对定位渲染，`mode=flow`（缺省）MUST 保持文档流堆叠。布局坐标 MUST 经数值白名单裁剪（0–99999，z 0–999），非法值 MUST 被拒绝/裁剪。

#### Scenario: 自由块按坐标渲染
- **WHEN** 某块设为 `mode=free` 且 x/y 已定位并保存
- **THEN** 编辑画布与前台均按该坐标绝对定位显示
- **AND** 未设坐标的块保持文档流顺序

#### Scenario: 坐标越界被裁剪
- **WHEN** 提交越界或非法 layout 数值
- **THEN** 被裁剪到安全范围内，页面不报错

#### Scenario: 旧条目零迁移
- **WHEN** 无 `layout` 字段的旧条目被渲染
- **THEN** 全部按文档流堆叠，输出与引入该能力前像素级一致

### Requirement: 自由布局窄屏降级
`mode=free` 的块在窄屏（响应式断点）MUST 自动降级为文档流堆叠，MUST NOT 因绝对定位在小屏溢出或不可读。

#### Scenario: 窄屏回退堆叠
- **WHEN** 含自由定位块的页面在窄屏访问
- **THEN** 自由块转为文档流顺序堆叠，内容完整可读

### Requirement: 画布缩放与平移
块编辑画布 SHALL 提供缩放（25%–200%）与平移，块坐标以设计单位存储，缩放 MUST NOT 改变存储数据（仅视口变换）。

#### Scenario: 缩放不污染数据
- **WHEN** 用户缩放画布并拖放块
- **THEN** 保存的 `layout` 坐标为设计单位，与缩放比例无关

### Requirement: 全屏沉浸编辑
块编辑页 SHALL 提供可选全屏模式，隐藏后台侧栏/顶栏、画布占满视口；MUST 可一键退出恢复后台外壳，MUST NOT 破坏保存/预览功能。

#### Scenario: 进全屏
- **WHEN** 打开全屏
- **THEN** 后台侧栏/顶栏隐藏，仅留画布与顶部工具条

#### Scenario: 退出恢复
- **WHEN** 退出全屏
- **THEN** 后台外壳恢复，画布状态保留
```

