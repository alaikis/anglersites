# Tasks: shop-inventory（S13）

- [x] 1. 迁移 `migrations/051_shop_inventory.sql`：阈值/缺货下单 + `shop_inventory_logs`
- [x] 2. `Shop`：`adjustStock` / `inventoryLogs` / `lowStockProducts`；create/update 接字段
- [x] 3. `checkout()` backorder（缺货可下单，库存可负）
- [x] 4. 后台：商品编辑库存调整卡片 + 流水 + 阈值/缺货字段；商品列表低库存标记与预警
- [x] 5. MCP：`shop_inventory_adjust` + 商品字段
- [x] 6. 测试：`shop_products_test` 176 passed、`elementor_mcp_test` 138 passed
- [x] 7. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 8. 交付：主清单 S13 改「已交付」，spec 归档
