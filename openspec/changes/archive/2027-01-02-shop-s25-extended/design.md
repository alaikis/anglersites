# Design: shop-s25-extended（S25 订阅 / 礼品卡 / 数字商品 / 捆绑销售）

## 决策

### S25a 礼品卡（储值抵扣）
- 表 `shop_gift_cards`（site 隔离，码 `(site_id, upper(code))` 唯一、软删；`balance_cents`/`initial_cents` 分；状态 `active/depleted`；`expires_at` 可选；`owner_email`/`issued_by`/`notes`）。
- 生成 `createGiftCards`：批量造 `GC-{rand12}` 码，余额=面值分；上限 500 张。
- 抵扣：`checkout()` 读 `$in['gift_card']` → `validateGiftCard(site,code,商品小计)`（可用+未过期+有余额，折扣=min(余额, 封顶)），与优惠券叠加、合计折扣封顶商品小计；下单成功 `redeemGiftCard` 原子扣余额（`balance_cents >= spend` 条件 + 耗尽置 `depleted`）。
- 订单落 `gift_card_code`（061：`shop_orders.gift_card_code`），MCP/REST `shapeShopOrder` 出参带出。

### S25b 数字商品交付
- `shop_products` 增 `digital`('0'/'1')/`digital_media_id`/`download_limit`（062）；订单行增 `download_token`/`delivered_at` + 新表 `shop_download_logs`。
- 不扣实体库存：`checkout()` 里 `digital=1` 商品跳过库存扣减；订单行 insert 时数字行写 `download_token=Str::rand(24)`，下单成功 `logDownload` 记首次交付。
- 交付：`GET /shop/dl/{order}/{item}` → `digitalDownloadRoute` 按订单号/id 解析订单 → `digitalDownload` 校验（订单归属 + 商品 digital=1 + 媒体 ready + 未超 `download_limit`）→ `logDownload` 记账 → 302 到 `/media/{media_id}/file` 附件代理。
- 媒体仅允许 `image/*`/`pdf`/`mp4`（沿用 `Media::storeFromPath` 白名单），下载走既有加密媒体代理（含 Range/解密）。

### S25c 捆绑销售
- 表 `shop_bundles`（`main_product_id` + `child_product_ids` JSON 数组 + `bundle_price_cents`/`discount_cents` + `name`/`enabled`，软删）。
- `createBundle` 校验主商品存在；`cleanProductIds` 去空去重（≤20，大写）；`bundle(site, id|主商品)` 双查；`deleteBundle` 软删。
- 本期管理 + MCP 组合能力，下单计价侧留后续（不阻塞交付）。

### S25d 订阅（周期扣费）
- 表 `shop_subscriptions`（绑定 `product_id` + `interval`(day/week/month/year) + `amount_cents`/`currency` + `customer_email/name` + `current_period_end`/`next_charge_at` + 状态机 `active/paused/cancelled/ended`，软删）。
- `createSubscription`：金额缺省取商品价，`nextPeriod` 算下期（ISO Z）。
- 生命周期 `setSubscriptionStatus`（合法状态白名单）；`dueSubscriptions` 扫 `next_charge_at <= now 且 active`。
- `renewSubscription`：造独立无 cookie 购物车 → 复用 `apiCheckout` 下单 → 回写 `next_charge_at`/`current_period_end`（续费用 `nextPeriod(graceDays=1)` 避免「刚续费又被到期扫描命中」的边界抖动）；非 active 拒绝。
- 本期手动/MCP/后台触发续费，不做自动定时扣费。

## 非目标
- 不做自动定时扣费；不做数字文件签名 URL（走 `/media` 代理）；不做捆绑下单计价。
