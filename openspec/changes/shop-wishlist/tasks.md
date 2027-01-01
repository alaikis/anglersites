# Tasks: shop-wishlist（S24）

- [x] 1. 迁移 `migrations/058_shop_wishlist.sql`：`shop_wishlist`（site+owner+商品 唯一去重，status/reminded_at/added_price_cents）
- [x] 2. `Shop`：`wishlistItems`（JOIN 商品 + on_sale/in_stock）/`wishlistAdd`（幂等）/`wishlistRemove`/`wishlistEntry`/`wishlistRemind`；`update()` 降价/补货钩子触发 remind（门控 `wishlist_price_drop_enabled`）；`settings` 默认
- [x] 3. `Notifications`：事件 `shop.wishlist.price_drop` + `buildShopEmailMessage` 降价分支
- [x] 4. 前台 `/wishlist` GET + POST add/remove 拦截；商品详情页「＋ 加入心愿单」按钮；账户页「心愿单」入口
- [x] 5. 后台 `Admin::shopCustomerDetail`（地址簿 + 心愿单 + 订单统计，只读）+ 路由 + 客户列表链接
- [x] 6. MCP `shop_wishlist_list/add/remove`（定义 + dispatch + Audit）
- [x] 7. 测试：`tests/shop_wishlist_test.php` 15 passed（加入/幂等/列/降价钩子自动提醒/状态/客户绑定/移除/前台页/MCP 三工具）；`verify.sh` 纳入，PASS 156 FAIL 0
- [x] 8. 交付：主清单 S24 改「已交付」，spec 归档
