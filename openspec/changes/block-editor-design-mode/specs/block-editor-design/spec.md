# block-editor-design delta spec

## ADDED Requirements

### Requirement: 块支持逐块设计样式
块编辑器 SHALL 允许为每个块设置设计样式（背景色、文字色、字号、字体、行高、内边距、外边距、圆角、最大宽度、对齐）；样式 MUST 经白名单校验存储于块（`style`），非法值 MUST 被拒绝/裁剪。块样式 MUST 在前台渲染时生效。

#### Scenario: 设置并前台生效
- **WHEN** 为某块设置背景色/字号/内边距等并保存
- **THEN** 该块前台渲染应用该样式
- **AND** 其它块不受影响

#### Scenario: 非法样式被拒
- **WHEN** 提交非法颜色或越界数值
- **THEN** 该值被拒绝或裁剪为安全范围内

### Requirement: 右栏内容/设计模式
块编辑器右栏 SHALL 提供「内容 / 设计」切换；「设计」标签 SHALL 展示选中块的样式控件，修改 MUST 即时反映到画布并随保存持久化。

#### Scenario: 即时预览
- **WHEN** 在设计标签修改某块样式
- **THEN** 画布中该块即时变化（无需重新加载）

### Requirement: 沉浸式编辑画布
块编辑器 SHALL 在沉浸模式下隐藏后台侧栏与顶栏，并在画布外围显示站点页头/页脚（基于站点主题），使块在真实页面框架内编辑；离开编辑页 MUST 恢复后台外壳。

#### Scenario: 进入沉浸
- **WHEN** 打开某条目的块编辑
- **THEN** 后台侧栏/顶栏隐藏，画布外围显示站点页头/页脚

#### Scenario: 离开恢复
- **WHEN** 离开块编辑页
- **THEN** 后台外壳恢复

### Requirement: 样式安全
样式值 MUST 经白名单校验并以受控字段输出，MUST NOT 允许注入任意 CSS。

#### Scenario: 防注入
- **WHEN** 样式值包含脚本/任意 CSS 片段
- **THEN** 被过滤，仅受控键与安全值输出
