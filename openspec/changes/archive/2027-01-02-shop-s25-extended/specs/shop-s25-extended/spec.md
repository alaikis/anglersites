# shop-s25-extended delta spec

## Requirements

### Requirement: 礼品卡生成与抵扣
系统 SHALL 提供 `Shop::createGiftCards(siteId, amountCents, count, in)`（批量生成 `GC-*` 码，余额=面值分，上限 500 张）与 `Shop::validateGiftCard(siteId, code, capCents)`（可用+未过期+有余额，折扣=min(余额, capCents)）；`checkout()` 接受 `gift_card` 入参，抵扣与优惠券叠加且封顶商品小计，下单成功 `Shop::redeemGiftCard` 原子扣余额（耗尽置 `depleted`），订单落 `gift_card_code`。

#### Scenario: 礼品卡抵扣下单
- **WHEN** 商品小计 100.00 元、礼品卡余额 50.00 元、`gift_card=码`
- **THEN** `total_cents=5000`、`gift_card_code=码`、下单后该卡 `balance_cents=0` 且 `status=depleted`

#### Scenario: 无效礼品卡拒绝
- **WHEN** `gift_card` 为不存在的码
- **THEN** 抛 `SHOP_GIFT_CARD_INVALID`（422），不下单

### Requirement: 数字商品交付
系统 SHALL 在 `shop_products` 增 `digital/digital_media_id/download_limit`，`create()/update()` 可标记数字商品；`checkout()` 对 `digital=1` 商品不扣实体库存、订单行写 `download_token`、下单成功 `Shop::logDownload` 记首次交付；`GET /shop/dl/{order}/{item}` → `Shop::digitalDownloadRoute` 校验（订单归属+商品 digital+媒体 ready+未超 `download_limit`）后 302 到 `/media/{media_id}/file`。

#### Scenario: 数字下载 302 到媒体
- **WHEN** 数字商品订单存在、下载次数未用完
- **THEN** `GET /shop/dl/{order_no}/{item_id}` 返回 302 → `/media/{id}/file`

#### Scenario: 下载次数用尽
- **WHEN** 该订单行 `download_limit` 已用完
- **THEN** `digitalDownload` 返回 null，路由 404

### Requirement: 捆绑销售
系统 SHALL 提供 `Shop::createBundle(siteId, in)`（主商品必须存在，`cleanProductIds` 去空去重 ≤20）、`Shop::bundles/site`/`Shop::bundle(site, id|主商品)`、`Shop::deleteBundle`（软删）；后台「捆绑销售」页 + MCP `shop_bundles_list`/`shop_bundle_create`/`shop_bundle_delete`。

#### Scenario: 按主商品查捆绑
- **WHEN** 存在以商品 X 为主商品的启用捆绑
- **THEN** `Shop::bundle(site, X)` 命中该捆绑

### Requirement: 订阅生命周期
系统 SHALL 提供 `Shop::createSubscription(siteId, in)`（绑定商品 + 周期 day/week/month/year，金额缺省取商品价，算 `next_charge_at`）、`Shop::subscriptions(site, status)`、`Shop::setSubscriptionStatus`（白名单 active/paused/cancelled/ended）、`Shop::dueSubscriptions`（`next_charge_at<=now 且 active`）、`Shop::renewSubscription`（造无 cookie 购物车复用 `apiCheckout` 下单 + 回写下期，非 active 拒绝）；后台「订阅」页 + MCP `shop_subscriptions_list`/`shop_subscription_create`/`shop_subscription_set_status`/`shop_subscription_renew`。

#### Scenario: 续费造期订单
- **WHEN** active 订阅有 `customer_email`
- **THEN** `renewSubscription` 返回订单（`subscription_id` 回填），`next_charge_at` 推进到下期

#### Scenario: 非 active 不可续费
- **WHEN** 订阅状态为 `cancelled`
- **THEN** `renewSubscription` 抛 `SHOP_SUB_NOT_ACTIVE`（422）

### Requirement: 订单出参带礼品卡码
`Mcp::shapeShopOrder` 与 `Api::shapeShopOrder` SHALL 出参 `coupon_code` 与 `gift_card_code`。

#### Scenario: 订单出参
- **WHEN** 订单使用了礼品卡
- **THEN** MCP/REST 订单出参含非空 `gift_card_code`
