# variant-snapshot delta spec

## Requirements

### Requirement: 分身支持快照式内容
系统 SHALL 支持入口分身以「完整内容快照」存储（`payload_json` 快照模式），并可对个别字段标记「继承原文」。旧「差异覆盖」分身 MUST 继续可用（向后兼容）。

#### Scenario: 快照命中整份复写
- **WHEN** 访客命中一个快照式入口分身
- **THEN** 该内容以快照的完整字段呈现
- **AND** 标记继承的字段取主内容原文

#### Scenario: 旧差异分身兼容
- **WHEN** 已有（差异式）分身命中
- **THEN** 仍按「仅覆盖改动字段」生效

### Requirement: 快照编辑复用内容字段
入口分身的创建/编辑 SHALL 复用集合字段组件，预填完整内容（原文或已有快照），并提供逐字段「继承原文」开关。

#### Scenario: 基于原文创建快照
- **WHEN** 基于某内容新建分身并编辑字段
- **THEN** 保存为该内容的完整快照版本
- **AND** 未取消继承的字段仍可跟随原文

### Requirement: 块级快照
块分身 SHALL 支持整块快照替换（块类型+字段+样式），命中时整块以快照呈现。

#### Scenario: 块快照替换
- **WHEN** 块分身以快照模式命中
- **THEN** 该块整块被快照版本替换

### Requirement: 分身预览
分身列表/编辑 SHALL 提供真实前台预览入口。

#### Scenario: 打开预览
- **WHEN** 点击分身预览
- **THEN** 打开该内容的真实前台（预览 iframe）

### Requirement: 分身引用灵魂时条件归灵魂管
变体一旦引用灵魂（`soul_id` 非空），其自身 `conditions_json` 落库 MUST 被清成空表达式（`{"all":[]}`）；渲染解析时命中判定 MUST 仅用灵魂条件，不 AND 变体自身条件。灵魂暂停/删除/跨站时该变体整体不参与解析（不回落成空条件全员命中）。

#### Scenario: 创建带灵魂的分身
- **WHEN** 新建一个绑定灵魂的条目分身，同时填了自身条件
- **THEN** 落库的 `conditions_json` 为空表达式，自身条件被丢弃

#### Scenario: 命中判定用灵魂条件
- **WHEN** 访客上下文满足灵魂条件
- **THEN** 该分身命中（`state=variant`）
- **AND** 不满足灵魂条件时不命中（`state=none`）

#### Scenario: 灵魂暂停后整体下线
- **WHEN** 绑定的灵魂被暂停
- **THEN** 该分身不参与解析（`soul_unavailable`），不回落到自身条件
