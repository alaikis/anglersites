# Tasks: shop-tax（S6）

- [x] 1. 迁移 `migrations/046_shop_tax.sql`：`shop_orders.tax_cents`
- [x] 2. `Shop::settings()` 增 tax_enabled/tax_rate/tax_inclusive；`taxRate/taxCents/taxInclusive/orderTotalCents`
- [x] 3. `checkout()` 写 `tax_cents` 并按含税/不含税计合计
- [x] 4. 前台结算页/下单成功页 + 后台订单详情显示税额
- [x] 5. 后台商城设置增税费配置
- [x] 6. MCP `shop_settings_get/set` 税费 + 订单出参 `tax_cents`
- [x] 7. 测试：`shop_products_test` 123 passed、`elementor_mcp_test` 119 passed
- [x] 8. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 9. 交付：主清单 S6 改「已交付」，spec 归档
