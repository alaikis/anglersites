# Proposal: shop-s25-extended（S25 订阅 / 礼品卡 / 数字商品 / 捆绑销售）

## Problem

商城已有商品/订单/优惠券/弃单/心愿单/支付网关，但缺四类电商能力：储值礼品卡、数字商品交付、捆绑销售、周期订阅。

## Goals

1. 礼品卡（S25a）：`shop_gift_cards`（site 隔离、码唯一、余额分），批量生成 + 结算时抵扣余额（与优惠券叠加，封顶商品小计），下单成功核销余额、耗尽置 `depleted`，订单落 `gift_card_code`。
2. 数字商品（S25b）：`shop_products.digital`/`digital_media_id`/`download_limit` + 订单行 `download_token`/`delivered_at` + `shop_download_logs`；数字行不扣实体库存，下单发限时下载链接（`/shop/dl/{order}/{item}` → 媒体附件代理 + 限次记账）。
3. 捆绑销售（S25c）：`shop_bundles`（主商品 + 子商品组合 + 组合价/立减），成套管理。
4. 订阅（S25d）：`shop_subscriptions`（绑定商品 + 周期 day/week/month/year + 生命周期 active/paused/cancelled/ended），到期扫描 + 复用网关造期订单续费、回写下期扣费时间。
5. 后台 4 页（礼品卡/数字/捆绑/订阅）+ 导航 + 路由；商品编辑页「数字商品」区块；MCP 工具组。

## Non-Goals

- 不做自动定时扣费（订阅本期手动/MCP 触发续费）；不做数字文件签名 URL（走 `/media/{id}/file` 代理）。
- 不做捆绑参与下单计价（本期管理 + MCP 组合能力，下单侧留后续）。

## Scope

- 迁移：`061_shop_gift_cards` / `062_shop_digital` / `063_shop_bundles` / `064_shop_subscriptions`。
- `app/Shop.php`：礼品卡 `createGiftCards/giftCard(s)/validateGiftCard/redeemGiftCard`；数字 `issueDownloadToken/digitalDownload/digitalDownloadRoute/logDownload`；捆绑 `createBundle/cleanProductIds/bundle(s)/deleteBundle`；订阅 `createSubscription/nextPeriod/subscription(s)/setSubscriptionStatus/renewSubscription/dueSubscriptions`；`create()/update()` 接 `digital/digital_media_id/download_limit`；`checkout()` 礼品卡抵扣 + 数字不扣库存 + 订单行 `download_token` + `gift_card_code` 落库。
- `public/index.php`：前台 `/shop/dl/{order}/{item}` 路由 + 后台礼品卡/数字/捆绑/订阅路由。
- `app/Controllers/Admin.php` + 视图（`shop_gift_cards`/`shop_gift_card_edit`/`shop_digital`/`shop_bundles`/`shop_subscriptions`）+ `views/_nav.php` + 商品编辑数字区块。
- `app/Controllers/Mcp.php`：`shop_gift_card(s)_*` / `shop_bundle(s)_*` / `shop_subscription*` / `shop_digital_download`。
- 测试：`tests/shop_s25_test.php`（纳入 `scripts/verify.sh`）。
