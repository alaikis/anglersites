# Proposal: shop-payment-gateway（S9 支付网关接口与实现）

## Problem

下单只写死 `payment_json.gateway=manual`，没有网关抽象：无法切换货到付款，也无法接入在线支付；
`shop_payments` 表预留未用。

## Goals

1. `ShopPaymentGateway` 接口（`id/name/available/start/verify`）+ 两个内置实现：`manual`（线下收款）、`cod`（货到付款）。
2. `Shop::PAYMENT_GATEWAYS` 注册表 + `gateways()` / `gateway()` / `currentGateway()`（设置值不可用时回落 manual）。
3. 站点设置 `payment_gateway`（默认 manual）；`checkout()` 按当前网关写 `payment_json`（gateway/gateway_name/type/status/message/url）。
4. 前台：结算页显示支付方式；下单成功页显示网关提示。
5. 后台：商城设置可选网关；订单详情显示支付方式。
6. MCP：`shop_settings_get/set` 支持 `payment_gateway`；订单出参含 `gateway`。

## Non-Goals

- 不接入真实在线支付（Stripe/PayPal）——接口已可插拔，后续单独 change。
- 不做回调签名校验（`verify()` 默认 false，在线网关实现时补）。

## Scope

- `app/ShopPayment.php`：接口 + `ShopPaymentManual` + `ShopPaymentCod`。
- `app/Shop.php`：注册表、`currentGateway`、设置默认、`checkout()` 写 `payment_json`、结算页/下单页展示。
- `app/Controllers/Admin.php` + `views/pages/shop_settings.php` + `views/pages/shop_order_edit.php`。
- `app/Controllers/Mcp.php`：settings + 订单出参。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
