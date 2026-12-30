# Tasks: shop-order-admin（S12）

- [x] 1. 迁移 `migrations/050_shop_order_notes.sql`：`shop_order_notes`
- [x] 2. `Shop`：`orderNotes` / `addOrderNote` / `updateOrderShipping` / `ordersPage`
- [x] 3. 后台：订单列表搜索 + 分页；订单详情备注/时间线 + 编辑收件信息
- [x] 4. 发票打印页 `/admin/s/{site}/shop/orders/{id}/invoice`
- [x] 5. 测试：`shop_products_test` 169 passed、`elementor_mcp_test` 135 passed
- [x] 6. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 7. 交付：主清单 S12 改「已交付」，spec 归档
