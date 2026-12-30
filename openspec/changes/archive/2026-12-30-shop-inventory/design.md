# Design: shop-inventory（S13 库存增强）

## 数据模型

- `shop_products.low_stock_threshold`（INTEGER，0=不预警）
- `shop_products.allow_backorder`（0/1）
- `shop_inventory_logs`：`id / site_id / product_id / variant_id / delta / stock_after / reason / created_by / created_at`

## 领域层（`app/Shop.php`）

- `adjustStock($siteId, $productId, $delta, $reason, $createdBy, $variantId)`：
  - `delta=0` → `SHOP_STOCK_DELTA_INVALID`；
  - 变体：按变体 id 更新 `stock`（不限量 -1 视为 0 基数）；商品：按商品更新；
  - 写 `shop_inventory_logs`；返回 `log / stock_after / target`。
- `inventoryLogs($siteId, $productId)`：按时间倒序。
- `lowStockProducts($siteId)`：`low_stock_threshold > 0 AND stock >= 0 AND stock <= low_stock_threshold`。
- `create/update` 接 `low_stock_threshold` / `allow_backorder`。
- `checkout()`：`allow_backorder=1` 时不做 `stock >= qty` 原子校验，直接扣减（可负）；变体沿用商品的 `allow_backorder`。

## 后台

- 商品编辑页：低库存阈值、缺货下单勾选；「库存调整」卡片（变动量 + 原因）与流水列表。
- 路由 `POST /admin/s/{site}/shop/products/{id}/stock`。
- 商品列表：低库存/缺货可订徽章；页头低库存预警计数。

## MCP

- `shop_inventory_adjust`（`product_id`、`delta`、`variant_id`、`reason`）→ `stock_after / target / log`。
- 商品工具接受并返回 `low_stock_threshold` / `allow_backorder`。

## 测试

- `shop_products_test`：低库存识别、调整库存写流水、delta=0 被拦、backorder 下单库存变负、后台库存调整 PRG、商品列表低库存标记。
- `elementor_mcp_test`：MCP 商品库存字段 + `shop_inventory_adjust`。
