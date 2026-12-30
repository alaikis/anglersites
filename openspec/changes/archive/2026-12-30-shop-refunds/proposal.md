# Proposal: shop-refunds（S10 退款/退货）

## Problem

订单只有状态 `refunded`，没有退款金额与退款记录：无法做部分退款、无法记录原因/操作人、
退款时也无法回补库存。`shop_payments` 表预留未用。

## Goals

1. 新表 `shop_order_refunds`（订单/金额/原因/是否回补库存/操作人/时间）+ `shop_orders.refunded_cents` 累计已退。
2. `Shop::createRefund($siteId, $orderId, $amountCents, $reason, $restock, $createdBy)`：
   - 仅 `paid` / `shipped` 订单可退（其他状态报 `SHOP_REFUND_STATUS_INVALID`）；
   - 金额 > 0 且 ≤ 剩余可退（`SHOP_REFUND_AMOUNT_INVALID` / `SHOP_REFUND_AMOUNT_EXCEEDED`）；
   - `restock=true` 时按订单行回补库存（变体/普通商品）；
   - 累计退完（≥ 订单合计）自动置订单状态 `refunded`。
3. `Shop::refunds($siteId, $orderId)` 退款记录（倒序）。
4. 后台订单详情：已退/剩余可退金额、退款表单（金额元→分 + 原因 + 回补库存）、退款记录列表。
5. MCP：`shop_order_refund` 工具；订单出参含 `refunded_cents`。
6. 前台订单查询页：已退金额 > 0 时显示「已退款」。

## Non-Goals

- 不做退货物流单/RMA 流程（仅记录退款与回补库存）。
- 不做线上支付渠道原路退回（线下收款场景）。

## Scope

- `migrations/048_shop_refunds.sql`。
- `app/Shop.php`：`refunds()` / `createRefund()`；`orderLookupHtml()` 显示已退款。
- `app/Controllers/Admin.php` + `views/pages/shop_order_edit.php` + `public/index.php` 路由。
- `app/Controllers/Mcp.php`：`shop_order_refund` + `shapeShopOrder.refunded_cents`。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
