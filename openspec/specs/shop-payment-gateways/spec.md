# shop-payment-gateways delta spec

## Requirements

### Requirement: 在线网关注册与凭据门控
系统 SHALL 注册 Stripe / PayPal 网关；凭据未配置（空或打码占位 `********`）时该网关 `available()=false`、不进站点网关列表、`currentGateway` 回落 manual；配置后可用。

#### Scenario: 未配置不可用
- **WHEN** `stripe_secret_key` 为空
- **THEN** `Shop::gateways($siteId)` 不含 `stripe`

#### Scenario: 配置后可用
- **WHEN** `stripe_secret_key=sk_test_x`
- **THEN** `gateways` 含 `stripe`，`gateway('stripe')` 返回 Stripe 实例

### Requirement: 在线支付 start（创建支付事务/订单）
系统 SHALL 在 `start()` 调 provider API 创建支付事务：Stripe `POST /v1/payment_intents`（Bearer 密钥，amount=分）返回 `type=redirect` + `ref=pi_*` + checkout 跳转 url；PayPal `POST /v2/checkout/orders`（Basic auth，`intent=CAPTURE`）返回 `ref=PAYID-*` + approve 跳转。失败回退 manual + 错误提示，订单保持 pending。

#### Scenario: Stripe start
- **WHEN** 注入假 Stripe 返回 `pi_test`
- **THEN** `start` 返回 `type=redirect`、`ref=pi_test`、url 含 `checkout.stripe.com`，且发出 `/v1/payment_intents` 请求（body 含 `amount`）

### Requirement: 在线退款（provider API + gateway_ref 落库）
系统 SHALL 在 `createRefund` 成功后，若订单 `payment_json` 为在线网关且有 `ref`，调 `gateway.refund()`（Stripe `/v1/charges/{ref}/refund`、PayPal `/v2/payments/captures/{ref}/refund`）；成功写 `shop_order_refunds.gateway_ref`，失败把 `[网关退款失败：…]` 并入 `reason` 且不阻断记账。manual/cod 返回不支持。

#### Scenario: Stripe 退款落 gateway_ref
- **WHEN** 对 `payment_json.ref=pi_hook` 的已付款订单全额退款，注入假 Stripe refund 返回 `re_hook`
- **THEN** `createRefund` 成功，退款行 `gateway_ref=re_hook`，且发出 `/v1/charges/pi_hook/refund` 请求

### Requirement: 入站 Webhook 校验 + 自动置 paid
系统 SHALL 提供免登录入站路由 `POST /admin/s/{site}/shop/payment/webhook`：按 slug 解析站点、取当前网关 `webhook()` 校验（Stripe `X-Stripe-Signature` HMAC-SHA256 / PayPal `PAYPAL-TRANSMISSION-ID` + 事件类型），命中支付成功事件则按 ref 找订单并 `setOrderStatus(paid, ref)`；已 settled 幂等返回，签名失败 400，站点/订单缺失 404。

#### Scenario: Stripe 支付成功自动核销
- **WHEN** 注入合法 Stripe webhook 签名 + `payment_intent.succeeded`（`object.id=pi_x`）
- **THEN** `webhook()` 返回 `order_ref=pi_x`；路由对该 ref 订单置 `paid`（已 paid 则 skipped）

#### Scenario: 签名失败拒绝
- **WHEN** `X-Stripe-Signature` 的 `v1` 与 `HMAC-SHA256(t.payload, secret)` 不符
- **THEN** `webhook()` 返回 `null`，路由 400

### Requirement: 凭据配置（打码 + 占位保留）
系统 SHALL 在后台「商城设置」提供 Stripe/PayPal 凭据输入（打码 `********` 显示）+ PayPal 沙箱开关；保存语义：占位符保留原值、留空清除、新值更新；MCP `shop_settings_get` 出 `stripe_configured`/`paypal_configured`/`paypal_sandbox`（布尔，不回传密钥原文），`shop_settings_set` 接凭据键（占位保留）。

#### Scenario: 打码占位保留原值
- **WHEN** MCP `shop_settings_set` 传 `stripe_secret_key=********`
- **THEN** 原密钥保留，`stripe_configured` 仍 `true`
