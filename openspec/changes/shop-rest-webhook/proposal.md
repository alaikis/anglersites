# Proposal: shop-rest-webhook（S20 REST API 与 Webhook）

## Problem

商城能力仅经 MCP 工具与后台暴露，无公开 REST API；商家无法把 `shop.order.*` 事件出站到自己系统（仅站点通知渠道，无面向商家的 Webhook 管理）。

## Goals

1. 公开 REST `/api/v1/shop/*`：商品（列表/详情）、订单（列表/详情/订单号查询）、下单（写），PAT 鉴权，复用 `Api::auth` + `site:read`/`site:write`。
2. 商城事件 Webhook 出站：商家可配置 `webhook` 渠道订阅 `shop.order.created/paid/shipped/refunded`，HMAC-SHA256 签名 + 投递日志 + 手动重试（复用 `Notifications`）。
3. 后台「通知」页已支持 webhook 渠道；补充商城事件说明。
4. MCP 侧：商城只读工具已存在；新增 webhook 管理工具与商城下单工具。

## Non-Goals

- 不做事件自动重试/退避（仅手动重试，沿用 `Notifications`）。
- 不做 API 配额/限流（沿用现有 API 层）。
- 不新增 `shop:*` scope（复用 `site:read`/`site:write`）。

## Scope

- `app/Controllers/Api.php`：`shopProducts`/`shopProduct`/`shopOrders`/`shopOrder`/`shopOrderLookup`/`shopCheckout`（写，`Audit::log`）。
- `public/index.php`：`/api/v1/shop/*` 路由（REST v1 块）。
- `tests/api_shop_test.php`：静态路由/scope 契约 + live 调用（下单/只读/401/403）。
- `docs/skills` 或 MCP：webhook 管理工具（`notify_channel_*` 已覆盖，确认商城事件可订阅）。
