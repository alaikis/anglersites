# Proposal: shop-abandoned-cart（S23 弃单挽回）

## Problem

购物车 30d 持久化已有（`shop_carts`），但无挽回：无弃单识别、无状态追踪、无提醒邮件。

## Goals

1. 弃单识别：`deleted_at IS NULL` + 有商品行 + 无 live 订单指向该 cart（`shop_orders.cart_id`）= 弃车。
2. 挽回状态追踪：`shop_cart_reminders`（按 cart 唯一）记 `new/reminded/converted/ignored`，防重复追；下单成功置 converted。
3. 弃单提醒邮件：给留过 `buyer_email` 的弃车发挽回邮件（复用 `shop_email` 渠道 + 新事件 `shop.cart.abandoned`，收件人取 payload.order.buyer_email；门控 `abandoned_remind_enabled`）。
4. 后台「弃单」页（列表 + 搜索 + 标记 + 发提醒）+ 导航。
5. MCP `shop_abandoned_list` / `shop_abandoned_remind` 工具。

## Non-Goals

- 不做自动定时触发（本期仅手动/商家触发提醒）。
- 不做多语言邮件正文（沿用 `shop_email` 渠道正文）。

## Scope

- `migrations/057_shop_abandoned.sql`：`shop_carts.buyer_email` + `shop_cart_reminders`。
- `app/Shop.php`：`abandonedCarts` / `abandonedReminderStatus` / `remindAbandonedCart` / `setReminderStatus`；`checkout` 置该 cart converted；`clear`/`checkout` 落 buyer_email。
- `app/Notifications.php`：`shop.cart.abandoned` 事件 + `buildShopEmailMessage` 购物车分支。
- `app/Controllers/Admin.php` + 视图 + 导航 + 路由。
- `app/Controllers/Mcp.php`：弃单工具。
- 测试：`tests/shop_abandoned_test.php`。
