# shop-tax delta spec

## Requirements

### Requirement: 税费设置
系统 SHALL 在 `shop_settings` 保存 `tax_enabled`、`tax_rate`（百分比）、`tax_inclusive`（价内税）。
未启用时税额恒为 0。

#### Scenario: 默认未启用
- **WHEN** 站点未配置税费
- **THEN** `Shop::taxCents()` 返回 0

### Requirement: 税额计算
系统 SHALL 按折后商品小计计算税额：
- 不含税：`round(base × rate / 100)` 并计入合计；
- 含税：`round(base × rate / (100 + rate))`，合计不变（从价内拆出）。

#### Scenario: 不含税
- **WHEN** 税率 13%、小计 100 元、不含税
- **THEN** 税额 13 元（1300 分）

#### Scenario: 含税
- **WHEN** 税率 13%、小计 113 元、含税
- **THEN** 税额 13 元（1300 分），合计 113 元不变

### Requirement: 订单税额
系统 SHALL 在下单时把税额写入 `shop_orders.tax_cents`，并在结算页/下单成功页/后台订单详情显示税额。

#### Scenario: 下单含税
- **WHEN** 启用 10% 不含税、商品 2 件共 20 元、运费 5 元
- **THEN** 订单 `tax_cents=200`、`total_cents=2700`

### Requirement: MCP 税费
系统 SHALL 在 `shop_settings_get/set` 支持税费三字段，订单出参包含 `tax_cents`。

#### Scenario: MCP 设置税率
- **WHEN** `shop_settings_set` 传 `tax_enabled=true`、`tax_rate="10"`
- **THEN** 设置生效并可由 `shop_settings_get` 读回
