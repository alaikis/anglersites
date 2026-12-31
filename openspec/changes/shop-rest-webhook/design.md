# Design: shop-rest-webhook（S20 REST API 与 Webhook）

## 决策

### REST API（`/api/v1/shop/*`）
- 复用现有 PAT 鉴权层（`Auth::bearer` + `Api::auth`），**不新增 `shop:*` scope**——沿用 MCP 所用的 `site:read`/`site:write`（`Scope::ALL` 不变，token 创建 UI 不受影响）。
- 只读端点：商品列表/详情（id 或 slug）、订单列表/详情（id 或 order_no）、游客订单查询（order_no + email 双因子，邮箱不匹配 404 防枚举）。
- 写端点：`POST /shop/cart`（无状态加购）+ `POST /shop/checkout`（下单，201 + `Audit::log`）。

### 无状态购物车（关键）
- 前台购物车走 cookie（`ac_shop_cart`），REST 调用方无 cookie 会话。
- 新增 `Shop::apiCart/apiCartCreate/apiCartAdd/apiCheckout`：以 `cart_id` 显式寻址，内部临时写 `$_COOKIE[CART_COOKIE]` 复用既有 `add`/`checkout` 语义再清空，不改动前台 cookie 流程。
- `shop_cart_add` 返回 `cart_id`，`shop_checkout` 携带该 id 完成下单——两步式，幂等性沿用 `checkout`（同车同邮箱 1h 去重）。

### 路由顺序（关键坑）
- `/api/v1/shop/orders/lookup` 是字面段，必须**先于** `/api/v1/shop/orders/{id}` 注册，否则被 `{id}` 通配吞掉（与 S19 同类问题）。

### Webhook 出站
- **不新建**独立 webhook 系统——复用 `Notifications` 的 `webhook` 渠道（`config{url,secret}`、`events_json` 订阅、`X-Notify-Signature` HMAC-SHA256、`notification_deliveries` 日志 + 手动重试）。
- 唯一缺口：`notifications.php` 事件订阅下拉写死 2 个事件，改为 `Notifications::EVENTS`（含 4 个商城事件），商家即可订阅 `shop.order.*`。
- 事件已在 `Shop::checkout/setOrderStatus/createRefund` 触发（带 `order` 上下文：order_no/buyer_email/total/tracking/refund_cents）。

### MCP 同步
- 新增 `shop_cart_add` + `shop_checkout` 工具（dispatch + schema）；Webhook 管理沿用已有 `notify_channel_create/update/delete/test/list`（其 `kind` 已含 `webhook`、`events` 可传商城事件）。

## 非目标
- 不做事件自动重试/退避、不做 API 限流/配额。
- 不做 `shop:*` 细粒度 scope（本期复用 `site:read`/`site:write`）。
