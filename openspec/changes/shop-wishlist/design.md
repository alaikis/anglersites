# Design: shop-wishlist（S24 心愿单）

## 决策

### 存储（迁移 058）
- `shop_wishlist`（site + customer_id(可空) + buyer_email(游客) + product_id 唯一去重）：`price_cents`（加入时价）、`added_price_cents`（加入基准价）、`status`（new/reminded/converted）、`reminded_at`。
- owner 双键：已登录客户走 `customer_id`（`Shop::currentCustomer` 取），游客走 `buyer_email`；查询 `customer_id OR lower(buyer_email)` 命中。

### 领域（`Shop`）
- `wishlistItems(siteId, customerId, buyerEmail, limit)`：JOIN 商品出 name/slug/price/stock/enabled + `on_sale`（现价 < 加入价）/`in_stock` + 条目 id/status。
- `wishlistAdd`（幂等 upsert，刷新 added_price 并置 new）/`wishlistRemove`/`wishlistEntry`。
- `wishlistRemind(siteId, productId, curPriceCents)`：对 `status='new'` 且 `added_price_cents > curPrice` 且有 buyer_email 的条目，逐条 `Notifications::dispatch('shop.wishlist.price_drop', …)` + 置 `reminded`。

### 降价/补货触发
- `Shop::update()` 在 `price_cents`/`stock` 变更后调 `wishlistRemind(siteId, id, newPrice)`（门控 `shop_settings.wishlist_price_drop_enabled` 默认开 + `shop_email_enabled`）。
- 事件 `shop.wishlist.price_drop` 加入 `EVENTS`/`SHOP_EMAIL_EVENTS`，`buildShopEmailMessage` 增「心愿单降价」正文分支；收件人 = 条目 `buyer_email`。

### 前台 / 后台 / MCP
- 前台 `/wishlist`（GET，客户按 customer_id、游客按 cookie/输入邮箱）+ POST `shop_wishlist_add/remove` 拦截；商品详情页「＋ 加入心愿单」按钮；账户页「心愿单」入口。
- 后台客户详情 `Admin::shopCustomerDetail`（只读：地址簿 + 心愿单 + 订单统计）+ 客户列表链接 + 路由 `customers/{id}`。
- MCP `shop_wishlist_list`（read）/`shop_wishlist_add`/`shop_wishlist_remove`（write + Audit）。

## 非目标
- 不做心愿单自动定时扫描（降价/补货时被动触发）；不做分享/多设备同步（游客按单邮箱）。
