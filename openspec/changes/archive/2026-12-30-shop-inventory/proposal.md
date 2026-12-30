# Proposal: shop-inventory（S13 库存增强）

## Problem

库存只有单个 `stock`（-1 不限量）：没有低库存预警阈值、没有缺货下单（backorder），
也没有库存调整流水，后台无法追溯库存变化。

## Goals

1. `shop_products` 增 `low_stock_threshold`（0=不预警）与 `allow_backorder`（允许缺货下单，库存可为负）。
2. 新表 `shop_inventory_logs`：记录每次库存调整（商品/变体、变动量、结余、原因、操作人、时间）。
3. `Shop::adjustStock()`（商品或变体，写流水）、`inventoryLogs()`、`lowStockProducts()`。
4. 下单：`allow_backorder=1` 时跳过库存不足拦截，库存可扣为负数。
5. 后台：商品编辑页阈值/缺货下单字段 + 库存调整表单 + 流水列表；商品列表低库存标记与预警计数。
6. MCP：`shop_inventory_adjust` 工具；商品工具支持新字段并返回。

## Non-Goals

- 不做多地点/仓库库存（列 P2 后续）。
- 不做库存预占（reservation）。

## Scope

- `migrations/051_shop_inventory.sql`。
- `app/Shop.php`：`adjustStock` / `inventoryLogs` / `lowStockProducts`；create/update 接字段；`checkout()` backorder。
- `app/Controllers/Admin.php` + `views/pages/shop_product_edit.php` + `shop_products.php` + `public/index.php` 路由。
- `app/Controllers/Mcp.php`：`shop_inventory_adjust` + 商品字段。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
