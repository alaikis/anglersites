# block-canvas-layout delta spec

## Requirements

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
统一编辑器画布 SHALL 提供缩放（25%–200%）与平移，节点坐标以设计单位存储，缩放 MUST NOT 改变存储数据（仅视口变换）。

#### Scenario: 缩放不污染数据
- **WHEN** 用户缩放画布并拖放节点
- **THEN** 保存的 `layout` 坐标为设计单位，与缩放比例无关

### Requirement: 全屏沉浸编辑
统一编辑器页面 SHALL 提供可选全屏模式，隐藏后台侧栏/顶栏、画布占满视口；MUST 可一键退出恢复后台外壳，MUST NOT 破坏保存/预览功能。

#### Scenario: 进全屏
- **WHEN** 打开全屏
- **THEN** 后台侧栏/顶栏隐藏，仅留画布与顶部工具条

#### Scenario: 退出恢复
- **WHEN** 退出全屏
- **THEN** 后台外壳恢复，画布状态保留
