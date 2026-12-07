---
impetus_change: block-editor-immersive-canvas
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-07-block-editor-immersive-canvas
status: final
---

# 技术设计：块编辑器全屏沉浸 + Wix 式自由定位画布

## 1. 意图与目标

把块编辑页从「后台壳内、固定宽度纵向流」升级为 Wix 式可视化编辑：

- **全屏沉浸**：编辑时隐藏后台侧栏/顶栏，画布占满视口。
- **可缩放/平移画布**：中间主体区域像 PS/设计工具一样 zoom + pan。
- **自由定位**：每个块可拖到画布任意位置（x/y 坐标 + 尺寸 + 层叠），编辑画布与前台都按坐标渲染（所见即所得），窄屏自动降级为文档流堆叠。

## 2. 已定方向（用户确认）

- 档位：**完全 Wix 自由定位**（非仅编辑画布）。
- 作用面：**前台也按坐标渲染**，窄屏（断点）**降级为 flow 堆叠**。
- 全屏：**可选开关**，默认关，sessionStorage 记忆。

## 3. 数据模型

块结构扩展：`{id, type, data, style, note, layout}`。

```
layout = {
  mode: 'flow' | 'free',   // 缺省/无 layout = flow（旧数据零变化）
  x:int, y:int,           // 设计单位坐标（0–99999）
  w:int,                  // 宽度（设计单位，0=自动按内容）
  h:int,                  // 高度（0=自动）
  z:int                  // 层叠（0–999）
}
```

- 存于 `entries.data_json._blocks`，**不新增表**。
- `Blocks::cleanLayout()`：mode 白名单；x/y/w/h `max(0,min(99999,(int)))`；z `max(0,min(999,(int)))`；非法键丢弃；空 layout 不写（保证旧数据字节级不变）。
- `MAX_BYTES` 评估：layout 每块 ~40 字节，300 块上限 +3 万字节；现有 `MAX_BYTES=240000` 足够，暂不上调（build 时按实测确认）。

## 4. 前台渲染（`Blocks::renderDocument` + `Render::entryBody`）

- **判定**：文档中任一块有 `layout.mode === 'free'` → 布局画布模式。
- **布局容器**：`.blk-doc.blk-doc--free`，`position:relative`；高度 = `max(y+h) + 边距`（自动计算）；宽度 = 设计基准（如 1200 设计单位，等比缩放）。
- **free 块**：`position:absolute; left/top/width`（设计单位 → CSS，按容器宽度等比换算）；`z-index`。
- **flow 块**（free 画布里混入的）：仍按文档流堆叠在容器顶部区。
- **响应式降级**：`.blk-doc--free` 在窄屏（如 `max-width:640px`）通过 CSS 把 `free` 块 `position:static`（回退堆叠），坐标失效——无需前端 JS 判定，纯 CSS 断点。
- **无 layout 旧条目**：`.blk-doc` 顺序渲染，**像素级不变**（回归基线，必须钉测试）。
- **安全**：所有坐标 `int` + `Str::h`；宽度换算 `floor`，杜绝小数/注入。

## 5. 编辑画布（`views/pages/entry_blocks.php` + `blocks.js` + `app.css`）

- **viewport**：`.blk-canvas-viewport`（`overflow:auto`）内放 `.blk-canvas-surface`（按设计宽度，`transform: scale(zoom)`）。
- **缩放**：`[data-zoom-in/out]` + Ctrl/滚轮，zoom 25%–200%；改 surface `transform`，不写数据。
- **平移**：空格/中键拖 viewport 滚动；或抓手工具。
- **自由拖放**：块 `pointerdown` → 记录起始偏移，`pointermove` 换算 viewport 像素 → 设计单位，写隐藏 `layout.x/y`；`pointerup` 结束。可选吸附（对齐 8px 网格 / 边线）。
- **模式切换**：工具条「堆叠 / 自由」——整页 mode 切；逐块也可在属性面板切。
- **属性面板**：`#blk-props` 增「布局」标签，x/y/w/h/z 数字输入 + mode 开关。
- **全屏**：`body.blk-fullscreen` 隐藏 `.sidebar`/`.topbar`，顶部悬浮工具条（返回/保存/退出全屏/缩放）；`#blk-fp` 整页预览浮层全屏下仍可打开。

## 6. 安全与兼容

- layout 渲染坐标全整数 + `Str::h`。
- 旧条目零迁移（无 layout = 全 flow，前台不变）。
- 分身/AI 覆盖逻辑不变：payload 不覆盖 layout（layout 是块自身属性；如需「分身改布局」是后续需求）。
- 可访问性：flow 为默认；free 块保留 DOM 顺序（视觉位置变但阅读顺序不变），窄屏回退 flow。

## 7. 风险与缓解

| 风险 | 缓解 |
|---|---|
| 绝对定位前台溢出/重叠 | 容器高度自动计算 + 窄屏 CSS 降级 flow |
| 设计单位 → 像素换算误差 | 统一 1200 设计基准 + floor 取整；zoom 只改视口 transform 不写数据 |
| 数据体积膨胀 | 仅 free 块写 layout；MAX_BYTES 实测确认 |
| 缩放拖放坐标漂移 | 归一化到设计单位存储，缩放只影响视口 |
| 破坏既有块渲染 | 无 layout 回归基线测试钉死 |

## 8. 分阶段（build 拆 task 的依据）

1. 数据模型：`layout` + `cleanLayout` + normalize/saveDocument + 测试。
2. 前台渲染：布局画布 + 响应式降级 + 旧数据不变 + 渲染测试。
3. 编辑画布：viewport 缩放/平移 + 自由拖放 + 属性面板布局标签 + blocks.js/CSS + 测试。
4. 全屏沉浸：开关 + 样式 + 工具条 + 测试。
5. 文档 + 全量回归。

## 9. 验收

- 全屏开关隐藏/恢复后台壳。
- 画布 zoom 25%–200% + 平移，块跟随。
- 块拖到任意位置保存，前台按坐标渲染；窄屏降级堆叠。
- 无 layout 旧条目前台渲染与现状像素级一致。
- 全部 `blocks_*` 测试 + `verify.sh` 绿；`php -l` 无错。
