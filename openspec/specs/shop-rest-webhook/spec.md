# shop-rest-webhook delta spec

## Requirements

### Requirement: 商城只读 REST
系统 SHALL 提供 PAT 鉴权的只读端点 `GET /api/v1/shop/products`、`/api/v1/shop/products/{id}`（id 或 slug）、`/api/v1/shop/orders`、`/api/v1/shop/orders/{id}`、`/api/v1/shop/orders/lookup?order_no=&email=`；`site:read` scope；401 未鉴权、403 缺 scope、404 资源不存在。

#### Scenario: 商品列表
- **WHEN** 持 `site:read` PAT 调 `GET /api/v1/shop/products`
- **THEN** 200，`products` 为数组且含 `id/slug/name/price_cents`

#### Scenario: 无 token 401
- **WHEN** 无 Authorization 调 `/api/v1/shop/products`
- **THEN** 401 `UNAUTHENTICATED`

### Requirement: 商城下单 REST（无状态车）
系统 SHALL 提供 `POST /api/v1/shop/cart`（加购，可传 `cart_id` 或新建）与 `POST /api/v1/shop/checkout`（下单），`site:write` scope；下单返回订单（201），并过 `Audit::log`。

#### Scenario: 加购 + 下单
- **WHEN** `POST /shop/cart` 返回 `cart_id`，再 `POST /shop/checkout` 传该 `cart_id` + `name`
- **THEN** 201 返回订单，`order_no` 形如 `SO{n}`

### Requirement: 商城事件 Webhook 出站
系统 SHALL 允许商家经 `webhook` 通知渠道订阅 `shop.order.created/paid/shipped/refunded`，出站 POST JSON（`{event,site_id,site_name,sent_at,data}`），可选 `X-Notify-Signature`（HMAC-SHA256）；投递记入 `notification_deliveries`，支持手动重试。

#### Scenario: 发货 Webhook
- **WHEN** 存在订阅 `shop.order.shipped` 的启用 `webhook` 渠道，订单置 shipped
- **THEN** POST 至该 URL，body `event=shop.order.shipped` 且含 `data.order.order_no`

### Requirement: MCP 工具同步
系统 SHALL 提供 MCP 工具 `shop_cart_add`（加购）、`shop_checkout`（无状态下单）；Webhook 管理沿用 `notify_channel_*` 工具（可订阅商城事件）。

#### Scenario: MCP 下单
- **WHEN** 调 `shop_cart_add` 得 `cart_id`，再调 `shop_checkout` 传该 `cart_id`
- **THEN** `structuredContent.order` 含 `order_no`
