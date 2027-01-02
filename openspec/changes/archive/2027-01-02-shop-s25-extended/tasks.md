# Tasks: shop-s25-extended（S25 订阅 / 礼品卡 / 数字商品 / 捆绑销售）

## Build
- [x] 迁移 `061_shop_gift_cards.sql`（`shop_gift_cards` + `shop_orders.gift_card_code`）
- [x] 迁移 `062_shop_digital.sql`（`shop_products.digital/digital_media_id/download_limit` + `shop_order_items.download_token/delivered_at` + `shop_download_logs`）
- [x] 迁移 `063_shop_bundles.sql`（`shop_bundles`）
- [x] 迁移 `064_shop_subscriptions.sql`（`shop_subscriptions`）
- [x] `Shop.php` 礼品卡：`createGiftCards/giftCard/giftCards/validateGiftCard/redeemGiftCard`
- [x] `Shop.php` 数字：`issueDownloadToken/digitalDownload/digitalDownloadRoute/logDownload`；`create()/update()` 接数字字段；`checkout()` 不扣数字库存 + 订单行 `download_token` + 首次交付 `logDownload`
- [x] `Shop.php` 捆绑：`createBundle/cleanProductIds/bundles/bundle/deleteBundle`
- [x] `Shop.php` 订阅：`createSubscription/nextPeriod/subscriptions/subscription/setSubscriptionStatus/renewSubscription/dueSubscriptions`
- [x] `Shop.php` `checkout()` 礼品卡抵扣（`gift_card` 入参 → `validateGiftCard` → `redeemGiftCard` + 订单 `gift_card_code`）
- [x] `public/index.php` 前台 `/shop/dl/{order}/{item}` 路由 + 后台 4 组路由
- [x] `Admin.php` 控制器：`shopGiftCards/New/Store`、`shopDigital`、`shopBundles/BundleStore/Delete`、`shopSubscriptions/SubscriptionStatus/Renew`
- [x] 视图 `shop_gift_cards/gift_card_edit/digital/bundles/subscriptions` + 商品编辑「数字商品」区块 + `_nav.php` 4 项
- [x] `Mcp.php` 工具：`shop_gift_card_create/list`、`shop_bundles_list/bundle_create/delete`、`shop_subscriptions_list/subscription_create/set_status/renew`、`shop_digital_download` + `shapeShopBundle/shapeShopSubscription` + 订单出参 `gift_card_code`
- [x] `Api.php` `shapeShopOrder` 增 `gift_card_code`
- [x] `tests/shop_s25_test.php`（33 断言）+ 纳入 `scripts/verify.sh`

## Verify
- [x] `php tests/shop_s25_test.php` → 33 passed / 0 failed
- [x] `scripts/verify.sh` → PASS 156 / FAIL 0
