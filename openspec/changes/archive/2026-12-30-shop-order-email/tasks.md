# Tasks: shop-order-email（S17）

- [x] 1. `Notifications`：`KINDS` 加 `shop_email`、`EVENTS` 加 `shop.order.refunded`、`kindMeta`/`sanitizeConfig`/`maskConfig` 支持 `shop_email`（无需静态收件箱）
- [x] 2. `Notifications::buildShopEmailMessage`（确认/发货/退款正文）+ `sendOnce` `shop_email` 分支（payload.buyer_email 收件 + 系统级 SMTP）
- [x] 3. `Notifications::dispatch` 增 `$gates`（门控 `shop_email` 渠道）
- [x] 4. `Shop::settings` 默认 `shop_email_enabled=1`；`checkout` payload 加 `buyer_email` 并按开关触发；`setOrderStatus` shipped/paid payload 加 `buyer_email`；`createRefund` 新增 `shop.order.refunded` 事件
- [x] 5. 后台「买家邮件开关」+ 渠道类型选项（`shop_email` 自动出现在 kindMeta 驱动的下拉）+ MCP `notify_channel_*` kind 枚举扩展
- [x] 6. 测试：`notifications_test` 58 passed（+9：渠道创建/收件/主题/退款金额/无邮箱失败/门控）、`verify.sh` PASS 156 FAIL 0
- [x] 7. 交付：主清单 S17 改「已交付」，spec 归档
