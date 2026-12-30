# shop-payment-gateway delta spec

## Requirements

### Requirement: 支付网关接口
系统 SHALL 提供 `ShopPaymentGateway` 接口（`id/name/available/start/verify`），
内置 `manual`（线下收款）与 `cod`（货到付款）两个实现，并通过 `Shop::PAYMENT_GATEWAYS` 注册表可插拔。

#### Scenario: 内置网关注册
- **WHEN** 读取 `Shop::gateways($siteId)`
- **THEN** 返回 `manual` 与 `cod` 两个实现

#### Scenario: 非法网关回落
- **WHEN** 站点设置为不存在的网关
- **THEN** `Shop::currentGateway()` 回落 `manual`

### Requirement: 结算按网关写入支付信息
系统 SHALL 在下单时按站点当前网关写 `shop_orders.payment_json`（gateway/gateway_name/type/status/message/url），
并在结算页显示支付方式、下单成功页显示网关提示。

#### Scenario: COD 下单
- **WHEN** 站点网关为 `cod` 且下单成功
- **THEN** `payment_json.gateway = cod`、`gateway_name = 货到付款`、`status = pending`

#### Scenario: 结算页显示支付方式
- **WHEN** 站点网关为 `cod`
- **THEN** 结算页显示「支付方式：货到付款」

### Requirement: 后台与 MCP
系统 SHALL 在商城设置提供网关选择（仅接受已注册网关），在订单详情显示支付方式；
MCP `shop_settings_get/set` 支持 `payment_gateway`，订单出参包含 `gateway`。

#### Scenario: 后台保存网关
- **WHEN** 后台提交 `payment_gateway=cod`
- **THEN** 站点设置保存为 `cod`

#### Scenario: MCP 读写网关
- **WHEN** MCP `shop_settings_set` 传 `payment_gateway=cod`
- **THEN** `shop_settings_get` 返回 `cod`，订单出参含 `gateway`
