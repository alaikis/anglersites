# Design: shop-payment-gateways（S9 续：Stripe + PayPal 在线支付网关）

## 决策

### 接口扩展（`ShopPaymentGateway`）
- 原接口仅 `id/name/available/start/verify`。新增：
  - `start()` 返回体增 `'ref'`（网关事务号：Stripe `pi_*` / PayPal `PAYID-*`），落 `payment_json.ref`（`checkout` 已写）。
  - `refund(siteId, order, amountCents, reason): {ok, gateway_ref?, error?}`：在线网关调 provider API；manual/cod 返回 `ok:false`。
  - `webhook(siteId, request): ?{order_ref, event, raw}`：入站签名校验 + 事件归一化，未通过返回 `null`。
- 抽象基类 `ShopPaymentOnline`：可注入 HTTP transport（`setHttp(fn(method,url,headers,body):[code,body])`），生产走 cURL/stream；测试注入假响应。`ShopPayment::setHttp` 是 `ShopPaymentOnline::setHttp` 的别名入口。

### Stripe（`ShopPaymentStripe`）
- `available`：`stripe_secret_key` 非空且非占位 `********`。
- `start`：`POST /v1/payment_intents`（Bearer 密钥，`amount`=分、`currency`、`automatic_payment_methods=enabled`、metadata order_no/site_id）→ 返回 `type=redirect` + `url=https://checkout.stripe.com/c/pay/{client_secret}` + `ref=pi_*`。失败回退 manual + 错误提示。
- `refund`：`POST /v1/charges/{ref}/refund`（amount + reason）→ `gateway_ref=re_*`。缺 ref/密钥 → `ok:false`。
- `webhook`：校验 `X-Stripe-Signature`（`t=...,v1=HMAC-SHA256(t.payload, secret)`，`hash_equals`）；仅接受 `payment_intent.succeeded`/`checkout.session.completed`/`charge.succeeded`，取 `data.object.id` 或 `.payment_intent`。

### PayPal（`ShopPaymentPaypal`）
- `available`：`paypal_client_id` + `paypal_client_secret` 非空非占位。
- `start`：`POST /v2/checkout/orders`（Basic base64(client:secret)，`intent=CAPTURE` + purchase_units）→ `ref=P...`，approve link（`links[rel=approve].href`）。
- `refund`：`POST /v2/payments/captures/{ref}/refund` → `gateway_ref`。
- `webhook`：需 `PAYPAL-TRANSMISSION-ID` 头 + body 含 `resource.id/sale_id`；仅接受 `CHECKOUT.ORDER.APPROVED`/`PAYMENT.SALE.COMPLETED`/`PAYMENT.CAPTURE.COMPLETED`。
- 沙箱：`paypal_sandbox=1` → `sandbox-m.paypal.com`。

### 凭据与门控（`shop_settings` 站点隔离）
- 新增键：`stripe_secret_key`/`stripe_webhook_secret`/`paypal_client_id`/`paypal_client_secret`/`paypal_sandbox`（`Shop::settings()` 默认空）。
- `available()` 门控：未配置 → 该网关不进 `gateways($siteId)` 列表（后台下拉自动隐藏，`currentGateway` 回落 manual）。
- 打码显示：后台/视图用 `********` 占位；保存时 `占位符=保留原值 / 留空=清除 / 新值=更新`（`Admin::shopSettingsSave` + MCP `shop_settings_set` 同款语义）。

### 退款钩子（`Shop::createRefund`）
- 读 `payment_json`（`gateway`+`ref`）；在线网关且有 ref → `gw->refund()`；成功写 `shop_order_refunds.gateway_ref`，失败把 `[网关退款失败：…]` 拼进 `reason`（不阻断记账）。
- 迁移 `059_shop_payment.sql`：`ALTER TABLE shop_order_refunds ADD COLUMN gateway_ref`。

### 入站 Webhook 路由（免登录）
- `public/index.php` 3b 段早拦截 `POST /admin/s/{site}/shop/payment/webhook`（绕过 admin requireUser 闸）→ `Admin::shopPaymentWebhook`：按 slug 解析站点（非 ctx）→ 取当前 `payment_gateway` → `gw->webhook()` 校验 → 按 ref 找订单（`payment_json.ref` 或 `order_no`）→ 未 settled 则 `setOrderStatus(paid, ref)`；已 settled 回 `skipped`；签名失败 400 / 站点或订单缺失 404。

### MCP / 后台
- `shop_settings_get` 出 `stripe_configured`/`paypal_configured`/`paypal_sandbox`（布尔，不回传密钥原文）；`shop_settings_set` 接凭据键（占位保留）。
- 后台「商城设置」新增「线上支付网关密钥」区（密码输入 + 打码占位 + PayPal 沙箱开关）。

## 非目标
- 不接支付宝/微信；不做 3DS 挑战 UI；不做自动重试/退避；不做平台级网关聚合。
- PayPal OAuth 简化为 Basic base64(client:secret)（未做完整 token exchange 流程，沙箱/生产均可直传）。
