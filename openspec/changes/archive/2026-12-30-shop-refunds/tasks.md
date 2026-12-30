# Tasks: shop-refunds（S10）

- [x] 1. 迁移 `migrations/048_shop_refunds.sql`：`shop_order_refunds` + `shop_orders.refunded_cents`
- [x] 2. `Shop::refunds` / `createRefund`（状态/金额校验 + 回补库存 + 全额置 refunded）
- [x] 3. 后台：订单详情退款区块（金额/原因/回补库存）+ 退款记录 + 已退/剩余可退
- [x] 4. MCP：`shop_order_refund` + 订单出参 `refunded_cents`
- [x] 5. 前台订单查询页显示已退款
- [x] 6. 测试：`shop_products_test` 152 passed、`elementor_mcp_test` 134 passed
- [x] 7. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 8. 交付：主清单 S10 改「已交付」，spec 归档
