# Design: shop-abandoned-cart（S23 弃单挽回）

## 决策

### 弃车识别
- 弃车 = `shop_carts.deleted_at IS NULL` + `items_json` 非空 + **无 live 订单指向该车**（`NOT EXISTS shop_orders WHERE cart_id = c.id AND deleted_at IS NULL`）。
- 下单成功 → `checkout` 内 `clear()` 软删车 + 置 `shop_cart_reminders.status='converted'`（幂等），故成交车自动从弃车列表消失。

### 身份（buyer_email）
- `shop_carts` 补 `buyer_email` 列（迁移 057，默认 ''）；`hydrate`/`cartOf`/`apiCart` 带出。
- `setCartEmail`（cookie 车）/`setCartEmailBy`（无 cookie 车）绑定；`checkout` 成功后把买家邮箱落回车上（便于回溯/报表）。
- 无邮箱的弃车仍可列入，但提醒返回 `ok=true,sent=false,error=未留邮箱`。

### 挽回状态（`shop_cart_reminders`，按 cart 唯一）
- `new/reminded/converted/ignored`；`setAbandonedStatus` 幂等 upsert（置对应时间戳）。
- `abandonedCarts` LEFT JOIN 出 `reminder_status`；`converted/ignored` 的不再展示操作。

### 提醒邮件
- 复用 `shop_email` 渠道 + 新事件 `shop.cart.abandoned`（加入 `EVENTS`/`SHOP_EMAIL_EVENTS`），`buildShopEmailMessage` 增购物车分支；`remindAbandonedCart` 经 `Notifications::dispatch` 投递并写 `notification_deliveries`（可重试/审计），成功置 `reminded`。
- 门控：`shop_settings.abandoned_remind_enabled`（默认 1）+ `shop_email_enabled`。

### 后台 / MCP
- 后台「弃单」页（列表 + 邮箱/车 id 搜索 + 滞留时长 + 提醒/忽略操作）+ 导航 + 路由（GET 列表 + POST remind/mark）。
- MCP `shop_abandoned_list`（site:read）/`shop_abandoned_remind`（site:write，过 Audit）。

## 非目标
- 不做自动定时触发（本期仅手动/商家/MCP 触发）；不做多语言邮件正文。
