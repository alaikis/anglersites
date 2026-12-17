# block-canvas-layout delta spec

## MODIFIED Requirements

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
