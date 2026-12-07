# block-editor-wysiwyg delta spec

## MODIFIED Requirements

### Requirement: 整页预览
块编辑器 SHALL 提供整页预览，在真实主题下展示当前内容；预览 MUST 通过页面顶部「整页预览」入口（`data-open-canvas`）打开整页浮层（`#blk-fp`），浮层内 iframe（`#blk-fp-frame`）加载签名预览地址。旧的侧边 iframe 切换入口（`data-toggle-preview`）MUST NOT 再作为预览入口。

#### Scenario: 打开整页预览
- **WHEN** 点击「整页预览」
- **THEN** 打开 `#blk-fp` 浮层，`#blk-fp-frame` 展示真实主题下的页面
- **AND** 浮层可关闭并返回编辑画布

#### Scenario: 不再使用旧侧边预览
- **WHEN** 打开块编辑器页面
- **THEN** 页面不包含 `data-toggle-preview` 入口与 `#blk-preview-frame` 元素
