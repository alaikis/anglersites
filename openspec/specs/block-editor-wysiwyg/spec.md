# block-editor-wysiwyg delta spec

## Requirements

### Requirement: 块编辑器以真实渲染画布呈现
块编辑器 SHALL 在编辑画布中以真实块外观呈现每个块（服务端 `renderBlock`），每个块容器 MUST 携带其块 ref（`data-ref`）；块的增删改排序 MUST 保存后与前台一致。

#### Scenario: 画布显示真实块
- **WHEN** 打开含块的条目块编辑
- **THEN** 每个块以真实渲染外观显示，容器带 `data-ref`
- **AND** 保存后前台顺序与外观与画布一致

#### Scenario: 拖动排序并保存
- **WHEN** 拖动块改变顺序并保存
- **THEN** 保存顺序等于拖拽后顺序，各块数据完整

### Requirement: 浮动工具条与属性面板
块编辑器 SHALL 在块 hover/选中时显示浮动工具条（排序/克隆/删除/分身/AI），并在属性面板编辑当前块字段；属性编辑 MUST 同步到提交数据。

#### Scenario: 选中块显示工具条
- **WHEN** 鼠标悬浮或选中某块
- **THEN** 出现浮动工具条，操作对该块生效

#### Scenario: 属性面板编辑同步
- **WHEN** 在属性面板修改字段
- **THEN** 该块提交数据同步更新，保存生效

### Requirement: 整页预览
块编辑器 SHALL 提供整页预览，在真实主题下展示当前内容；预览 MUST 通过页面顶部「整页预览」入口（`data-open-canvas`）打开整页浮层（`#blk-fp`），浮层内 iframe（`#blk-fp-frame`）加载签名预览地址。旧的侧边 iframe 切换入口（`data-toggle-preview`）MUST NOT 再作为预览入口。

#### Scenario: 打开整页预览
- **WHEN** 点击「整页预览」
- **THEN** 打开 `#blk-fp` 浮层，`#blk-fp-frame` 展示真实主题下的页面
- **AND** 浮层可关闭并返回编辑画布

#### Scenario: 不再使用旧侧边预览
- **WHEN** 打开块编辑器页面
- **THEN** 页面不包含 `data-toggle-preview` 入口与 `#blk-preview-frame` 元素

### Requirement: 内联组件分身配置
块编辑器 SHALL 在选中块时就地配置其分身（条件 + 替换内容 + 命中预览），并 MUST NOT 以说明性文字/空态提示代替功能。

#### Scenario: 就地新建分身
- **WHEN** 选中块并新增分身（条件+替换）
- **THEN** 保存后按条件替换该块
- **AND** 面板显示命中预览，界面无冗余说明文案

### Requirement: AI 协助
块编辑器 SHALL 提供 AI：生成块、改写选中块、建议分身、整页大纲；AI 输出 MUST 经净化后使用。

#### Scenario: AI 生成块并插入
- **WHEN** 输入提示词生成块
- **THEN** 返回渲染预览，确认后插入画布（净化后）

#### Scenario: AI 建议分身
- **WHEN** 请求为某块建议分身
- **THEN** 返回合法的条件与替换内容，可一键采用

#### Scenario: AI 改写选中块
- **WHEN** 对选中块执行改写
- **THEN** 应用改写结果
