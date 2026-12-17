# block-editor-design delta spec

## MODIFIED Requirements

### Requirement: 块支持逐块设计样式
统一编辑器 SHALL 允许为每个节点（section/column/container/组件块）设置设计样式（背景色、文字色、字号、字体、行高、内边距、外边距、圆角、最大宽度、对齐）；样式 MUST 经白名单校验存储于节点（`style`），非法值 MUST 被拒绝或裁剪。节点样式 MUST 在前台渲染时生效。

#### Scenario: 设置并前台生效
- **WHEN** 为某节点设置背景色/字号/内边距等并保存
- **THEN** 该节点前台渲染应用该样式
- **AND** 其它节点不受影响

#### Scenario: 非法样式被拒
- **WHEN** 提交非法颜色或越界数值
- **THEN** 该值被拒绝或裁剪为安全范围内

### Requirement: 右栏内容/设计模式
统一编辑器右栏 SHALL 提供「Content / Style / Advanced」三页签切换；「Content」展示选中节点内容字段，「Style」展示基础样式控件与响应式设备覆盖，「Advanced」展示锚点、条件、绑定与结构节点参数；修改 MUST 反映到画布并随保存持久化。

#### Scenario: 即时预览
- **WHEN** 在 Style 页签修改某节点样式
- **THEN** 画布中该节点即时（经防抖片段刷新）变化，无需重新加载整页

#### Scenario: 高级设置与响应式
- **WHEN** 在 Advanced 配置条件/绑定，或在 Style 切换设备后修改样式
- **THEN** 配置分别写入节点 `when`/`bindings` 与 `responsive.tablet|mobile`，保存后生效

## ADDED Requirements

### Requirement: 节点样式响应式覆盖
统一编辑器 SHALL 支持节点级响应式样式覆盖（`responsive.tablet` 对应 ≤1024px、`responsive.mobile` 对应 ≤640px），覆盖字段 MUST 与基础 `style` 共用白名单清洗，输出 MUST 为受控媒体查询 CSS，非法值 MUST 被裁剪；无响应式字段的旧节点 MUST 不产出额外样式。

#### Scenario: 响应式覆盖生效
- **WHEN** 为节点设置 mobile 覆盖并保存
- **THEN** 前台在 ≤640px 输出覆盖样式，桌面保持基础样式

#### Scenario: 旧数据不产出额外样式
- **WHEN** 渲染无 `responsive` 字段的旧块/页设计文档
- **THEN** 输出不包含新增响应式 CSS，旧外观与行为保持一致
