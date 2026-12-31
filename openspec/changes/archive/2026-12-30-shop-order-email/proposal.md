# Proposal: shop-order-email（S17 客户订单邮件）

## Problem

现有邮件渠道（`email`）收件人固定为渠道配置的静态收件箱（商家侧），买家收不到订单确认/发货/退款邮件；`createRefund` 也没有退款事件。

## Goals

1. 新增邮件渠道类型 `shop_email`（商城买家邮件）：收件人从事件 payload 的 `order.buyer_email` 动态解析，走系统级 SMTP。
2. 新增事件 `shop.order.refunded`；`shop.order.created/paid/shipped` 已存在。
3. 买家事务邮件（确认/发货/退款）：`Shop::checkout`（确认）、`Shop::setOrderStatus`（shipped→发货）、`Shop::createRefund`（退款）在 payload 携带 `buyer_email` 并触发 `shop_email` 渠道。
4. 配置开关：`shop_settings.shop_email_enabled`（默认开），控制买家邮件是否发送；商家侧 `notify_on_order` 渠道保持独立。
5. 测试：SMTP transport 注入断言收件人/主题/正文。

## Non-Goals

- 不改现有 `email` 渠道行为（商家静态收件）。
- 不做邮件模板可视化编辑器（正文为结构化文本）。
- 不做多语言邮件（跟随站点语言，正文暂为默认语）。

## Scope

- `app/Notifications.php`：`KINDS` 加 `shop_email`；`EVENTS` 加 `shop.order.refunded`；`kindMeta`/`sanitizeConfig`/`maskConfig`/`buildMessage`/`sendOnce`（`shop_email` 分支：payload 收件 + 事务邮件正文 + 开关门控）。
- `app/Shop.php`：`settings` 默认 `shop_email_enabled`；`checkout` payload 加 `buyer_email` 并按开关触发；`setOrderStatus` shipped payload 加 `buyer_email`；`createRefund` 新增 `shop.order.refunded` 事件。
- `app/Controllers/Admin.php` + 通知管理页：渠道类型选项含 `shop_email`；商城设置「买家邮件开关」。
- `app/Controllers/Mcp.php`：通知渠道 MCP 支持 `shop_email` kind。
- 测试：`tests/notifications_test.php`（`shop_email` 收件/主题/开关）+ `tests/shop_products_test.php`（下单/发货/退款触发买家邮件）。
