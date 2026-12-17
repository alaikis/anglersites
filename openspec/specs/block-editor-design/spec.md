# block-editor-design delta spec

## Requirements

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

### Requirement: 沉浸式编辑画布
**Reason**: 重构后块编辑器不再进入沉浸模式；后台侧栏/顶栏保持显示，页面通过统一 `page-head` 与整页预览浮层提供编辑体验，避免与后台外壳冲突。

**Migration**: 无需数据迁移。移除 `blk-immersive` 注入、`.blk-site-head`、`.blk-site-foot` 及相关样式；需要整页查看时使用「整页预览」浮层（`#blk-fp`）。

### Requirement: 样式安全
样式值 MUST 经白名单校验并以受控字段输出，MUST NOT 允许注入任意 CSS。

#### Scenario: 防注入
- **WHEN** 样式值包含脚本/任意 CSS 片段
- **THEN** 被过滤，仅受控键与安全值输出
