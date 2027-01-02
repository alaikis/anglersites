# Tasks: shop-payment-gateways（S9 续：Stripe + PayPal）

- [x] 1. `app/ShopPayment.php`：接口扩展（`start` 增 `ref`、`refund`、`webhook`）+ 抽象基类 `ShopPaymentOnline`（可注入 HTTP transport）+ `ShopPaymentStripe`（PaymentIntents/charges refund/X-Stripe-Signature HMAC webhook）+ `ShopPaymentPaypal`（Orders v2/captures refund/transmission-id webhook + 沙箱）
- [x] 2. `app/Shop.php`：`PAYMENT_GATEWAYS` 注册 stripe/paypal；`settings` 增 5 个凭据键；`checkout` 写 `payment_json.ref`；`createRefund` 网关退款钩子（`gateway_ref` 落库 / 失败并入 reason）
- [x] 3. `migrations/059_shop_payment.sql`：`shop_order_refunds.gateway_ref`
- [x] 4. `public/index.php` 3b 段免登录拦截 `POST /admin/s/{site}/shop/payment/webhook` → `Admin::shopPaymentWebhook`（按 slug 解析 + 网关签名 + 自动置 paid）
- [x] 5. `views/pages/shop_settings.php` + `Admin::shopSettingsSave`：凭据输入（打码 `********` 占位保留/留空清除）+ PayPal 沙箱开关
- [x] 6. `app/Controllers/Mcp.php`：`shop_settings_get` 出 `stripe_configured/paypal_configured/paypal_sandbox`；`shop_settings_set` 接凭据键（占位保留）+ input schema
- [x] 7. 测试：`tests/payment_test.php` 23 passed（Stripe/PayPal start/verify/refund/webhook + createRefund 钩子 + 凭据门控 + MCP 打码）；更新 `shop_products_test` 网关注册断言；`verify.sh` PASS 156 FAIL 0
- [x] 8. 交付：主清单记 S9 续，spec 归档
