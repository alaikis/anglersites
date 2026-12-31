# Tasks: shop-rest-webhook（S20）

- [x] 1. `Shop::apiCart/apiCartCreate/apiCartAdd/apiCheckout`（无状态车 + 下单，不依赖 cookie）
- [x] 2. `Api`：`shopProducts`/`shopProduct`/`shopOrders`/`shopOrder`/`shopOrderLookup`（只读，`site:read`）+ `shopCartAdd`/`shopCheckout`（写，`site:write` + `Audit::log`）+ `shapeShopProduct/Cart/Order`
- [x] 3. `public/index.php`：`/api/v1/shop/*` 路由（`orders/lookup` 先于 `{id}` 通配）
- [x] 4. Webhook 出站：`notifications.php` 事件订阅改用 `Notifications::EVENTS`（含 4 个商城事件），`webhook` 渠道 HMAC-SHA256 + 投递日志 + 手动重试（复用现有）
- [x] 5. MCP：`shop_cart_add` + `shop_checkout` 工具定义 + dispatch（Webhook 管理沿用 `notify_channel_*`）
- [x] 6. 测试：`tests/api_shop_test.php` 23 passed（路由契约 + 401/403 + 商品/订单只读 + 无状态加购下单 + 订单查询 + Webhook 出站签名 + MCP 下单）；`verify.sh` 纳入 `api_shop_test`，PASS 156 FAIL 0
- [x] 7. 交付：主清单 S20 改「已交付」，spec 归档
