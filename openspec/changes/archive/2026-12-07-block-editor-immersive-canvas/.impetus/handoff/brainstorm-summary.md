# Brainstorm 摘要（恢复检查点）

- Change: `block-editor-immersive-canvas`
- 阶段：design（brainstorming 已确认关键决策）

## 确认的方向

- 档位：完全 Wix 自由定位（非仅编辑画布）。
- 作用面：编辑画布与前台都按坐标绝对定位渲染；窄屏自动降级为文档流堆叠。
- 全屏：可选开关，默认关，sessionStorage 记忆；不破坏保存/预览。

## 数据模型

- 块扩展 `layout = {mode: flow|free, x, y, w, h, z}`，存 `entries.data_json._blocks`，不新增表。
- `cleanLayout` 数值白名单裁剪；无 layout 不写（旧数据字节级不变）。

## 关键权衡

- 真 Wix 所见即所得 vs 改动面：选「前台也按坐标渲染」，需改 `Blocks::renderDocument` 与 `Render::entryBody`，加响应式 CSS 降级。
- 缩放不写数据：zoom 只改视口 transform，存储恒为设计单位。
- 可访问性：flow 为默认，free 保留 DOM 顺序，窄屏回退。

## 测试策略

- 数据：layout 清洗/裁剪/旧数据不变。
- 渲染：free 定位、flow 堆叠、混合、窄屏降级、注入防御、旧条目像素级不变（回归基线）。
- 画布：缩放/平移/自由拖放/属性面板布局标签。
- 全屏：开关、后台壳隐藏、工具条、浮层可用。
- 全量 `blocks_*` + `verify.sh`。

## Spec Patches（待写回）

- 新增能力 `block-canvas-layout`（ADDED）：自由定位、窄屏降级、画布缩放平移、全屏沉浸。
