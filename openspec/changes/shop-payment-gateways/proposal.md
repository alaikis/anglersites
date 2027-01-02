# Proposal: shop-payment-gateways（S9 线上支付网关：Stripe + PayPal）

## Problem

S9 已建 `ShopPaymentGateway` 接口 + `manual`/`cod` 占位，但无在线支付：无 `refund`/webhook 校验、无网关凭据配置、`verify()` 从未被消费。商家无法收款/退款/对账。

## Goals

1. 接口扩展：`ShopPaymentGateway` 增 `refund(siteId, order, amountCents, reason)` 与 `webhook(siteId, request): ?array`（默认实现 manual/cod 返回 unsupported）。
2. Stripe 网关：`start()` 创建 PaymentIntent → 返回 `type=redirect` + `client_secret` 引导；`verify()` 校验 `X-Stripe-Signature`（HMAC-SHA256 `t.payload`）；`refund()` 调 Stripe refund API；凭据 `stripe_secret_key`/`stripe_webhook_secret`（站点 `shop_settings`，打码显示 + 保留占位符）。
3. PayPal 网关：`start()` 创建订单 → 返回跳转 `paypal_url`；`verify()` 校验 `PayPal-Webhook-Id` + 回调体匹配；`refund()` 调 PayPal refund API；凭据 `paypal_client_id`/`paypal_client_secret`/`paypal_sandbox`。
4. 退款钩子：`Shop::createRefund` 成功后若订单 `payment_json.gateway` 为在线网关且有 `ref`，调 `refund()` 并把 gateway_refund_id 写入 `shop_order_refunds.gateway_ref`（新增列）。
5. 入站 Webhook 路由：`POST /admin/s/{site}/shop/payment/webhook`（CSRF 豁免，按网关分派）→ 校验签名 → `setOrderStatus(paid, ref)`。
6. 后台设置表单增网关凭据区；MCP `shop_settings_get/set` 暴露。

## Non-Goals

- 不做支付宝/微信（本期仅 Stripe + PayPal）。
- 不做 3DS/指纹挑战 UI（依赖网关跳转页）。
- 不做自动重试/退避。
- 不做跨站/平台级网关聚合。

## Scope

- `migrations/059_shop_payment.sql`：`shop_order_refunds.gateway_ref`。
- `app/ShopPayment.php`：接口扩展 + `ShopPaymentStripe`/`ShopPaymentPaypal` + 可注入 HTTP transport（仿 `Notifications::setTransport`）。
- `app/Shop.php`：`PAYMENT_GATEWAYS` 注册 + `gateways()` 凭据门控 + `setSetting` 凭据 + `createRefund` 网关钩子。
- `app/Controllers/Admin.php` + `views/pages/shop_settings.php`：凭据表单 + 保存（打码占位保留）。
- `public/index.php`：webhook 路由 + `Admin::shopPaymentWebhook`。
- `app/Controllers/Mcp.php`：settings 网关凭据字段。
- 测试：`tests/payment_test.php`（Stripe/PayPal start/verify/refund/webhook，注入假 HTTP）。
