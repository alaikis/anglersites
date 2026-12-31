# shop-order-email delta spec

## Requirements

### Requirement: 买家邮件渠道类型
系统 SHALL 提供邮件渠道类型 `shop_email`（商城买家邮件），收件人解析自事件 payload 的 `order.buyer_email`，走系统级 SMTP；payload 无 `buyer_email` 时该渠道投递记为失败（`收件邮箱为空`），不阻塞下单/发货/退款主流程。

#### Scenario: 收件人取自 payload
- **WHEN** 触发 `shop.order.shipped`，payload `order.buyer_email` 为 `buyer@x.com`，存在启用的 `shop_email` 渠道
- **THEN** SMTP 发送 `to = [buyer@x.com]`

#### Scenario: 无买家邮箱
- **WHEN** payload `order.buyer_email` 为空
- **THEN** 该渠道投递记为失败（`收件邮箱为空`），下单/发货流程不中断

### Requirement: 买家事务邮件事件
系统 SHALL 在下单（`shop.order.created`）、发货（`shop.order.shipped`）、退款（`shop.order.refunded`，新增事件）时携带买家上下文并发给订阅的 `shop_email` 渠道；正文含订单号/金额/物流或退款信息。

#### Scenario: 退款事件
- **WHEN** 对已付款订单创建退款
- **THEN** 触发 `shop.order.refunded`，含 `order_no`/`refund_cents`/`buyer_email`，收件买家邮箱

### Requirement: 买家邮件开关
系统 SHALL 以 `shop_settings.shop_email_enabled`（默认 `1`）门控买家邮件；关闭时不向 `shop_email` 渠道投递，商家侧渠道不受影响。

#### Scenario: 开关关闭
- **WHEN** `shop_email_enabled = 0` 时下单
- **THEN** 不产生面向买家的 `shop_email` 投递
