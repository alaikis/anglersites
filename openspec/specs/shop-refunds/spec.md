# shop-refunds delta spec

## Requirements

### Requirement: 退款记录与累计
系统 SHALL 在 `shop_order_refunds` 记录每次退款（金额/原因/是否回补库存/操作人/时间），
并在 `shop_orders.refunded_cents` 维护累计已退金额。

#### Scenario: 部分退款
- **WHEN** 已付款订单退款 5 元（合计 20 元）
- **THEN** 写入一条退款记录，`refunded_cents=500`，订单状态仍为 `paid`

#### Scenario: 全额退完
- **WHEN** 累计退款达到订单合计
- **THEN** 订单状态自动置为 `refunded`

### Requirement: 退款校验
系统 SHALL 仅允许 `paid` / `shipped` 订单退款，金额必须 > 0 且不超过剩余可退金额。

#### Scenario: 待付款订单不可退
- **WHEN** 对 `pending` 订单调用 `createRefund`
- **THEN** 抛 `SHOP_REFUND_STATUS_INVALID`

#### Scenario: 超额退款被拦
- **WHEN** 退款金额超过 `total_cents - refunded_cents`
- **THEN** 抛 `SHOP_REFUND_AMOUNT_EXCEEDED`

### Requirement: 退款回补库存
系统 SHALL 在 `restock=true` 时按订单行回补库存：变体行回补变体库存，普通行回补商品库存（`-1` 不限量不变）。

#### Scenario: 回补库存
- **WHEN** 退款时勾选回补库存
- **THEN** 对应商品/变体库存按订单行数量增加

### Requirement: 后台退款
系统 SHALL 在后台订单详情提供退款表单（金额元→分、原因、回补库存）并显示退款记录与已退/剩余可退金额。

#### Scenario: 后台记录退款
- **WHEN** 后台提交退款表单
- **THEN** 走 PRG，订单 `refunded_cents` 累加并出现退款记录

### Requirement: MCP 退款
系统 SHALL 提供 `shop_order_refund` 工具（`id`/`amount_cents`/`reason`/`restock`），订单出参包含 `refunded_cents`。

#### Scenario: MCP 退款
- **WHEN** 调用 `shop_order_refund`
- **THEN** 返回 `refund` 与更新后的 `order`
