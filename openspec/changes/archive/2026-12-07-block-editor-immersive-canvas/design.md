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
