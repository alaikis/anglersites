# Tasks: shop-shipping-zones（S7）

- [x] 1. 迁移 `migrations/047_shop_shipping.sql`：`shop_shipping_zones`
- [x] 2. `Shop`：分区 CRUD / `cleanCities` / `resolveShippingZone` / `shippingCents`（重量 + 城市）/ `checkout()` 传重量与城市
- [x] 3. 设置：`shipping_mode` 支持 `weight` + `shipping_weight_per_kg_cents`
- [x] 4. 后台：运费分区管理页 + 导航「运费」+ 设置页按重量
- [x] 5. MCP：分区 5 工具 + 设置按重量运费
- [x] 6. 测试：`shop_products_test` 129 passed、`elementor_mcp_test` 130 passed
- [x] 7. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 8. 交付：主清单 S7 改「已交付」，spec 归档
