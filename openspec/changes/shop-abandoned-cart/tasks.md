# Tasks: shop-abandoned-cart（S23）

- [x] 1. 迁移 `migrations/057_shop_abandoned.sql`：`shop_carts.buyer_email` + `shop_cart_reminders`（按 cart 唯一，new/reminded/converted/ignored）
- [x] 2. `Shop`：`abandonedCarts`（有商品未下单，LEFT JOIN 状态）/`abandonedReminderStatus`/`setAbandonedStatus`/`remindAbandonedCart`；`setCartEmail`/`setCartEmailBy`；`hydrate/cartOf/apiCart` 带 `buyer_email`；`checkout` 成交置 converted + 落邮箱；`settings` 默认 `abandoned_remind_enabled=1`
- [x] 3. `Notifications`：事件 `shop.cart.abandoned` + 购物车邮件正文分支
- [x] 4. 后台 `Admin::shopAbandoned/Remind/Mark` + `views/pages/shop_abandoned.php` + 导航「弃单」+ 路由
- [x] 5. MCP `shop_abandoned_list`/`shop_abandoned_remind`（定义 + dispatch + Audit）
- [x] 6. 测试：`tests/shop_abandoned_test.php` 19 passed（弃车识别/邮箱落车/状态追踪/提醒收发/门控/成交转化/MCP），SMTP 设置测后还原；`verify.sh` PASS 156 FAIL 0（已纳入）
- [x] 7. 交付：主清单 S23 改「已交付」，spec 归档
