# Design: shop-refunds（S10 退款/退货）

## 数据模型

`shop_order_refunds`：`id / site_id / order_id / order_no / amount_cents / reason / restock / created_by / created_at`。
`shop_orders.refunded_cents`：累计已退金额。

## 领域层（`app/Shop.php`）

- `refunds($siteId, $orderId)`：按创建时间倒序。
- `createRefund($siteId, $orderId, $amountCents, $reason = '', $restock = false, $createdBy = '')`：
  1. 取订单（不存在 → `SHOP_ORDER_NOT_FOUND`）；
  2. 状态必须 `paid` / `shipped`（否则 `SHOP_REFUND_STATUS_INVALID`）；
  3. 金额 > 0（`SHOP_REFUND_AMOUNT_INVALID`）且 ≤ `total_cents - refunded_cents`（`SHOP_REFUND_AMOUNT_EXCEEDED`）；
  4. 写退款记录 + 累加 `refunded_cents`；
  5. `restock` → 按订单行回补库存（变体 `shop_product_variants.stock`，普通 `shop_products.stock`，`-1` 不限量不变）；
  6. 累计 ≥ `total_cents` → 订单状态置 `refunded`。
- `orderLookupHtml()`：已退 > 0 时显示「已退款」行。

## 后台

- `POST /admin/s/{site}/shop/orders/{id}/refund`（金额元→分、原因、回补库存、操作人=当前用户邮箱）。
- 订单详情：金额区显示「已退款 / 剩余可退」；退款卡片：表单 + 记录列表（时间/金额/原因/回补/操作人）。

## MCP

- `shop_order_refund`（`id`、`amount_cents`、`reason`、`restock`）→ 返回 `refund` 与更新后的 `order`。
- `shapeShopOrder()` 增加 `refunded_cents`。

## 测试

- `shop_products_test`：待付款不可退、部分退款 + 累计 + 回补库存、超额被拦、全额退完置 refunded、退款记录列表、后台退款 PRG 与订单页显示。
- `elementor_mcp_test`：`shop_order_refund` 工具在 tools/list 中。
