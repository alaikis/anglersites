# shop-reviews delta spec

## Requirements

### Requirement: 评价数据模型
系统 SHALL 在 `shop_reviews` 保存评价（订单行关联、评分 1–5、内容、状态：待审/通过/拒绝，默认待审）。

#### Scenario: 默认待审
- **WHEN** 买家提交评价
- **THEN** 评价状态为「待审」，前台默认不展示

### Requirement: 评分聚合
系统 SHALL 提供 `Shop::reviewStats`（平均评分 + 通过评价数）。

#### Scenario: 均分
- **WHEN** 商品有 3 条已通过评价（5/4/3）
- **THEN** `reviewStats` 返回平均分 4.0、数量 3

### Requirement: 评价审核与展示
系统 SHALL 在后台提供评价管理（列表/状态筛选/通过/拒绝/删除）；前台详情页仅展示已通过评价与评分区块。

#### Scenario: 通过后展示
- **WHEN** 评价被置为「通过」
- **THEN** 详情页评价列表包含该条

### Requirement: MCP 评价工具
系统 SHALL 提供 MCP 评价 5 工具（增/查列表/按 id/改状态/删）。

#### Scenario: 通过评价
- **WHEN** 调用 MCP 置评价为通过
- **THEN** 返回更新后的状态
