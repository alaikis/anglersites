# Tasks: shop-payment-gateway（S9）

- [x] 1. `app/ShopPayment.php`：`ShopPaymentGateway` 接口 + `ShopPaymentManual` + `ShopPaymentCod`
- [x] 2. `Shop`：注册表 `PAYMENT_GATEWAYS` + `gateways/gateway/currentGateway` + 设置默认 `payment_gateway`
- [x] 3. `checkout()` 按当前网关写 `payment_json`；结算页/下单页展示支付方式
- [x] 4. 后台：商城设置可选网关 + 订单详情显示支付方式
- [x] 5. MCP：`shop_settings_get/set` 网关 + 订单出参 `gateway`
- [x] 6. 测试：`shop_products_test` 145 passed、`elementor_mcp_test` 133 passed
- [x] 7. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 8. 交付：主清单 S9 改「已交付」，spec 归档
