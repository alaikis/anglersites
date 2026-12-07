# variant-snapshot delta spec

## MODIFIED Requirements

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
