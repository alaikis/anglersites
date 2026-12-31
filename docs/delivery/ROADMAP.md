# 商城能力补齐 · 主交付清单（ROADMAP）

> 唯一进度事实源。流程见 `docs/conventions/delivery-process.md`（清单驱动 · 逐项确认 · 清理勾选）。
> 状态：`待确认` / `进行中` / `已交付`。关联 change 一 capability 一 change。
> 来源：2026-12-30 商城 vs Shopify 功能差距分析（证据见各条备注）。
> 约束：金额一律整数分；全部按 `site_id` 隔离；迁移只增不改、幂等；一 capability 一 change。

## 差距分析摘要（当前 vs Shopify）

**已有**：商品 CRUD（名称/slug/摘要/正文/单一价格/币种/SKU/库存/重量/规格键值/上下架/排序）、游客 cookie 购物车、结算下单（收件信息 + 券 + 运费 + 原子扣库存 + 订单号）、订单状态机（pending→paid→shipped→refunded / pending→cancelled）、发货单号、优惠券（fixed/percent + 门槛 + 限次 + 有效期）、运费 4 种模式（free/flat/per_item/threshold_free）、后台商品/订单/券/设置、前台 `/shop` `/shop/{slug}` `/cart` `/checkout` `/order-placed`、模板标签 `[[shop:*]]`、通知事件 `shop.order.created/paid/shipped`、MCP 15 个工具。

**缺失**（按 Shopify 领域）：
- 目录：图片/画廊、分类/集合、变体、类型/标签/品牌、划线价、草稿/定时、搜索筛选排序、SEO、批量导入导出、相关推荐、评价、多语言、长宽高
- 库存：多地点、低库存提醒、缺货下单（backorder）、库存流水
- 结算：税费、运费分区/按重量、在线支付网关、客户账户、弃单挽回、省/州/国家地址字段
- 订单：部分履约、退款/退货、备注/时间线、订单编辑、草稿单、搜索分页、发票打印
- 客户：账户/地址簿/订单历史、客户分组
- 营销：自动折扣、免邮券、商品评价、心愿单、客户邮件、报表
- 平台：REST API、Webhook、多币种、权限细分

## P0 · 核心闭环（缺失即无法正常卖货）

| ID | 能力项 | 优先级 | 状态 | 关联 change | 备注（证据） |
|---|---|---|---|---|---|
| S1 | 商品图片与画廊（多图/主图/alt/排序，复用 media 库） | P0 | 已交付 | `shop-product-images` | `shop_products` 无图片字段（`migrations/040_shop.sql:4-23`）；`Shop.php` 无 image 引用。已交付：`042_shop_media.sql` + `Shop::images/cleanImages` + 后台图片区块 + 前台主图/画廊 + MCP；`shop_products_test` 61 passed / `elementor_mcp_test` 94 passed / `verify.sh` PASS 156 FAIL 0 |
| S2 | 商品分类/集合（分类树 + 商品归属 + 前台分类页 + `/shop` 过滤 + 后台管理） | P0 | 已交付 | `shop-categories` | 无分类表/字段；`/shop` 无过滤（`public/index.php:675-682`）；后台商城组仅 4 项（`views/_nav.php:54-57`）。已交付：`043_shop_categories.sql` + `Shop` 分类 CRUD/树/过滤 + 前台分类页与导航 + 后台分类管理 + MCP 5 工具；`shop_products_test` 83 passed / `elementor_mcp_test` 107 passed / `verify.sh` PASS 156 FAIL 0 |
| S3 | 商品变体（选项/变体矩阵：价格/SKU/库存/重量；购物车/订单携带变体） | P0 | 已交付 | `shop-variants` | 仅 `attrs_json` 展示用键值，不参与定价/库存（`app/Shop.php:865-872`、`732-736`）；无 `product_type`。已交付：`044_shop_variants.sql`（`options_json` + `shop_product_variants` + 订单行变体）+ `Shop` 选项/矩阵/解析/起价 + 购物车/结算/取消接变体 + 后台矩阵 + MCP；`shop_products_test` 100 passed / `elementor_mcp_test` 111 passed / `verify.sh` PASS 156 FAIL 0 |
| S4 | 商品类型/标签/品牌（product_type、tags、vendor + 前台筛选） | P0 | 已交付 | `shop-product-meta` | `shop_products` 无 type/tags/vendor 列（`migrations/040_shop.sql`）。已交付：`045_shop_meta.sql` + `Shop::cleanTags/tags` + `list` tag/vendor/type/q 过滤 + 前台 `/shop?tag=&vendor=&type=&q=` 与卡片/详情展示 + 后台字段/筛选 + MCP；`shop_products_test` 110 passed / `elementor_mcp_test` 114 passed / `verify.sh` PASS 156 FAIL 0 |
| S5 | 前台搜索/筛选/排序（关键词、分类、价格区间、排序） | P0 | 已交付 | `shop-search-sort` | `Shop::list()` 仅 `sort_order ASC`（`app/Shop.php:66-78`）。已交付：`list` 支持 `sort`（default/newest/price_asc/price_desc/name）与价格区间 + `effectivePriceCents` + `/shop` 搜索/排序 GET 表单（`controls=1`）+ 模板标签透传 + MCP；`shop_products_test` 116 passed / `elementor_mcp_test` 116 passed / `verify.sh` PASS 156 FAIL 0 |
| S6 | 税费（税率设置、含税/不含税、订单税行） | P0 | 已交付 | `shop-tax` | `shop_orders` 无 tax 字段；`checkout()` 无税计算（`app/Shop.php:650-671`）。已交付：`046_shop_tax.sql`（`tax_cents`）+ `taxRate/taxCents/taxInclusive/orderTotalCents` + `checkout()` 写税额 + 前台/后台税额展示 + 后台税费设置 + MCP；`shop_products_test` 123 passed / `elementor_mcp_test` 119 passed / `verify.sh` PASS 156 FAIL 0 |
| S7 | 运费分区与按重量计费（zones + weight-based + 免邮门槛） | P0 | 已交付 | `shop-shipping-zones` | 仅全局 4 模式（`app/Shop.php:591-610`）；`weight_g` 已存但未参与计费。已交付：`047_shop_shipping.sql`（`shop_shipping_zones`）+ `shippingCents` 重量/城市参数 + `resolveShippingZone`（城市匹配/默认区回落）+ 设置 `weight` 模式 + 后台运费分区页 + MCP 5 工具；`shop_products_test` 129 passed / `elementor_mcp_test` 130 passed / `verify.sh` PASS 156 FAIL 0 |
| S8 | 游客订单查询（订单号 + 邮箱）→ 订单详情页（状态/商品行/金额/物流单号） | P0 | 已交付 | `shop-order-lookup` | 无 customers 表；订单仅按 id/no 查（`app/Shop.php:775-783`）。已交付：`orderLookup` + `/order-lookup` 表单/详情 + `/order-placed` 查询链接；客户账户见 S26。`shop_products_test` 138 passed / `elementor_mcp_test` 130 passed / `verify.sh` PASS 156 FAIL 0 |
| S9 | 支付网关接口与实现（PaymentGateway 接口 + 手动/线下/COD + 可插拔） | P0 | 已交付 | `shop-payment-gateway` | 仅 `payment_json.gateway=manual`（`app/Shop.php:722`）；`shop_payments` 表预留未用（`migrations/041_shop_orders.sql:48-61`）。已交付：`app/ShopPayment.php`（接口 + manual + cod）+ `Shop::gateways/currentGateway` + `checkout()` 写 `payment_json` + 结算页/下单页/订单详情展示 + 后台设置网关 + MCP；`shop_products_test` 145 passed / `elementor_mcp_test` 133 passed / `verify.sh` PASS 156 FAIL 0 |

## P1 · 经营增强

| ID | 能力项 | 优先级 | 状态 | 关联 change | 备注（证据） |
|---|---|---|---|---|---|
| S10 | 退款/退货（部分退款、金额记录、库存回补、退货单） | P1 | 已交付 | `shop-refunds` | 仅状态 `refunded`，无退款金额/记录（`app/Shop.php:810-816`）。已交付：`048_shop_refunds.sql`（`shop_order_refunds` + `refunded_cents`）+ `Shop::createRefund/refunds`（状态/金额校验 + 回补库存 + 全额置 refunded）+ 后台订单页退款区块 + MCP `shop_order_refund` + 前台显示已退款；`shop_products_test` 152 passed / `elementor_mcp_test` 134 passed / `verify.sh` PASS 156 FAIL 0 |
| S11 | 优惠券扩展（免邮券、自动折扣、按商品/分类限定、每客户限次） | P1 | 已交付 | `shop-coupon-ext` | 仅 fixed/percent + 门槛 + 限次（`app/Shop.php:430-590`）。已交付：`049_shop_coupon_ext.sql`（`applies_to/applies_ids/per_customer_limit/auto`）+ `free_shipping` 类型 + 范围限定 + 每客户限次 + 自动折扣（`autoCoupon` 最优）+ 后台编辑页 + MCP；另修 `Shop::add()` 多商品加购丢行；`shop_products_test` 159 passed / `elementor_mcp_test` 135 passed / `verify.sh` PASS 156 FAIL 0 |
| S12 | 订单管理增强（备注/时间线、订单编辑、草稿单、搜索分页、发票打印） | P1 | 已交付 | `shop-order-admin` | 订单仅按状态过滤（`app/Shop.php:785-800`）。已交付：`050_shop_order_notes.sql`（备注/时间线）+ `ordersPage`（搜索/状态/分页）+ `updateOrderShipping`（收件信息编辑）+ 发票打印页 `/shop/orders/{id}/invoice`；`shop_products_test` 169 passed / `elementor_mcp_test` 135 passed / `verify.sh` PASS 156 FAIL 0。草稿单未做（非 P1 必选） |
| S13 | 库存增强（低库存提醒、backorder 缺货下单、库存调整流水、多地点） | P1 | 已交付 | `shop-inventory` | 仅 `stock` 单值 + `-1` 不限量（`app/Shop.php:684-691`）。已交付：`051_shop_inventory.sql`（`low_stock_threshold`/`allow_backorder` + `shop_inventory_logs`）、`Shop::adjustStock/inventoryLogs/lowStockProducts`、`checkout()` backorder、后台库存调整卡片+流水+低库存标记、MCP `shop_inventory_adjust`；`shop_products_test` 176 passed / `elementor_mcp_test` 138 passed / `verify.sh` PASS 156 FAIL 0。多地点库存未做（列 P2） |
| S14 | 商品 SEO（meta 标题/描述、canonical、JSON-LD Product） | P1 | 已交付 | `shop-seo` | `shop_products` 无 SEO 字段。已交付：`052_shop_seo.sql`（`meta_title`/`meta_description`）+ `Shop::productMeta/metaHeadHtml` + `PublicSiteShell::page` 注入 head + 前台 `/shop`/分类/详情页 meta/canonical/JSON-LD + 后台 SEO 字段 + MCP；`shop_products_test` 181 passed / `elementor_mcp_test` 138 passed / `verify.sh` PASS 156 FAIL 0 |
| S15 | 商品评价与评分（评分、审核、聚合） | P1 | 已交付 | `shop-reviews` | 无 reviews 表。已交付：`053_shop_reviews.sql`（`shop_reviews`）+ `Shop::reviewStats/reviews/review/addReview/setReviewStatus/deleteReview/submitReview/reviewSectionHtml` + 前台评分区块与提交表单 + `POST /shop/review` + 后台「评价」管理页（列表/状态筛选/通过/拒绝/删除）+ MCP 评价 5 工具；`shop_products_test` 190 passed / `elementor_mcp_test` 146 passed / `verify.sh` PASS 156 FAIL 0 |
| S16 | 相关推荐/交叉销售（同分类、手动推荐） | P1 | 已交付 | `shop-related` | 无推荐字段/逻辑。已交付：`054_shop_related.sql`（`related_ids`）+ `Shop::related/cleanRelated/relatedIds/relatedHtml` + 详情页区块 + 模板标签 `[[shop:related]]` + 后台推荐 id 字段 + MCP；`shop_products_test` 186 passed / `elementor_mcp_test` 138 passed / `verify.sh` PASS 156 FAIL 0 |
| S17 | 客户订单邮件通知（订单确认/发货/退款邮件给买家） | P1 | 已交付 | `shop-order-email` | 仅商家侧静态收件。已交付：`shop_email` 渠道类型（收件人取 `order.buyer_email`）+ 事件 `shop.order.refunded` + `checkout`/`setOrderStatus(shipped)`/`createRefund` 携带买家上下文并门控 `shop_settings.shop_email_enabled` + 后台买家邮件开关 + MCP kind 扩展；`notifications_test` 58 passed、`verify.sh` PASS 156 FAIL 0 |
| S18 | 销售报表（销售额/订单数/商品排行/趋势） | P1 | 已交付 | `shop-sales-report` | 无统计/报表。已交付：`Shop::salesReport`（KPI 仅计已收款/发货/退款 + 状态/网关拆分 + 商品 Top + 日/周/月趋势）、`salesReportCsv`、后台「销售报表」页（KPI 卡+内联柱状趋势+维度拆分+排行+导出按钮）、CSV 导出（UTF-8 BOM）、导航+路由；`shop_products_test` 194 passed、`verify.sh` PASS 156 FAIL 0 |
| S19 | 批量导入导出 CSV | P1 | 已交付 | `shop-csv-io` | 无导入导出。已交付：`Shop::exportProductsCsv/importProductsCsv`（价格元、sku/slug 匹配更新，逐行 ok/skip/err）、`exportOrdersCsv`、后台商品页导出/导入/模板 + 订单页导出（CSV UTF-8 BOM 附件）、路由+按钮；`shop_products_test` 201 passed、`verify.sh` PASS 156 FAIL 0 |
| S20 | REST API 与 Webhook（商城事件出站） | P1 | 已交付 | `shop-rest-webhook` | 仅 MCP 工具。已交付：`/api/v1/shop/*`（商品/订单只读 + 游客查询 + 无状态加购/下单，PAT `site:read/write`）、`Shop::apiCart*`/`apiCheckout`（无 cookie 车）、Webhook 出站复用 `webhook` 渠道（订阅 `shop.order.*` + HMAC 签名 + 投递日志/重试）、MCP `shop_cart_add`/`shop_checkout`；`api_shop_test` 23 passed、`verify.sh` PASS 156 FAIL 0 |
| S26 | 客户账户（前台注册/登录、地址簿、我的订单列表） | P1 | 已交付 | `shop-customer-accounts` | S8 仅游客订单查询。已交付：迁移 `055_shop_customers.sql`（`shop_customers`/`shop_customer_sessions`/`shop_addresses`，独立于平台后台会话）+ `Shop::registerCustomer/loginCustomer/logoutCustomer/currentCustomer/myOrders`/地址簿 CRUD + 前台 `/account*` 路由与视图 + 后台客户列表 + MCP 客户工具；`customer_account_test` 23 passed、`verify.sh` PASS 156 FAIL 0 |

## P2 · 进阶（明确后续）

| ID | 能力项 | 优先级 | 状态 | 关联 change | 备注（证据） |
|---|---|---|---|---|---|
| S21 | 多币种/市场 | P2 | 已交付 | `shop-multicurrency` | 仅每商品 `currency` 字段。已交付：`shop_settings` 增 `market_currencies`/`fx_rates`（主币+市场外币+汇率）、`Shop::marketCurrencies/fxRate/convertCents`（主币基准换算，无汇率不换算，仅展示层不改下单）、后台商城设置「市场货币+汇率」输入、MCP settings 暴露；`shop_products_test` 211 passed、`verify.sh` PASS 156 FAIL 0 |
| S22 | 商品多语言翻译 | P2 | 待确认 | — | 站点 i18n 框架存在，商品未接 |
| S23 | 弃单挽回 | P2 | 待确认 | — | 购物车 30d 持久化已有（`app/Shop.php:18`），无挽回 |
| S24 | 心愿单 | P2 | 待确认 | — | 无 |
| S25 | 订阅 / 礼品卡 / 数字商品 / 捆绑销售 | P2 | 待确认 | — | 明确不做（首期），列后续 |

## 进度日志

- 2026-12-30：完成商城 vs Shopify 差距分析，主清单建立（9 P0 / 11 P1 / 5 P2）。
- 2026-12-30：**S1 商品图片与画廊 已交付**（change `shop-product-images`，1.3.050）：迁移 `042_shop_media.sql`（`images_json`）、`Shop::images/cleanImages`、前台主图+画廊、后台图片区块（上传/媒体 ID/alt/排序/删除）、MCP `images` 字段；`shop_products_test` 61 passed、`elementor_mcp_test` 94 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S2 商品分类/集合 已交付**（change `shop-categories`，1.3.051）：迁移 `043_shop_categories.sql`（分类树 + 商品 `category_id`）、`Shop` 分类 CRUD/树/按分类过滤（含子分类）、前台 `/shop?category=` 与 `/shop/category/{slug}`、模板标签 `[[shop:categories]]`、后台分类管理、MCP 5 个分类工具；`shop_products_test` 83 passed、`elementor_mcp_test` 107 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S3 商品变体 已交付**（change `shop-variants`，1.3.052）：迁移 `044_shop_variants.sql`（`options_json` + `shop_product_variants` + 订单行 `variant_id`/`variant_label`）、选项/矩阵/按选项解析/起价、购物车按商品+变体定位、下单原子扣变体库存与取消回补、后台选项+矩阵、MCP `options`/`variants`；`shop_products_test` 100 passed、`elementor_mcp_test` 111 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S4 商品类型/标签/品牌 已交付**（change `shop-product-meta`，1.3.053）：迁移 `045_shop_meta.sql`（`product_type`/`tags_json`/`vendor`）、`Shop::cleanTags/tags`、`list` 支持 tag/vendor/type/q 过滤、前台 `/shop?tag=&vendor=&type=&q=` 与卡片/详情展示、后台字段与筛选、MCP 支持；`shop_products_test` 110 passed、`elementor_mcp_test` 114 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S5 前台搜索/筛选/排序 已交付**（change `shop-search-sort`，1.3.054）：`Shop::list()` 支持 `sort`（default/newest/price_asc/price_desc/name）与价格区间、`effectivePriceCents()`（变体取最低启用变体价）、`/shop` 搜索/价格区间/排序 GET 表单（`controls=1`）、模板标签参数透传、MCP `shop_products_list` 支持；`shop_products_test` 116 passed、`elementor_mcp_test` 116 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S6 税费 已交付**（change `shop-tax`，1.3.055）：迁移 `046_shop_tax.sql`（`shop_orders.tax_cents`）、设置 `tax_enabled/tax_rate/tax_inclusive`、`taxCents/orderTotalCents`（不含税外加/含税价内）、`checkout()` 写税额、结算页/下单页/后台订单详情显示税额、后台商城设置税费配置、MCP 设置与订单出参；`shop_products_test` 123 passed、`elementor_mcp_test` 119 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S7 运费分区与按重量计费 已交付**（change `shop-shipping-zones`，1.3.056）：迁移 `047_shop_shipping.sql`（`shop_shipping_zones`）、`shippingCents` 重量/城市参数、`resolveShippingZone`（城市匹配 + 默认区回落）、设置 `weight` 模式与每公斤运费、后台运费分区页、MCP 分区 5 工具；`shop_products_test` 129 passed、`elementor_mcp_test` 130 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S8 游客订单查询 已交付**（change `shop-order-lookup`，1.3.057）：`Shop::orderLookup`（订单号+邮箱校验）+ `/order-lookup` 表单与详情页（状态/商品行/金额/物流单号）+ `/order-placed` 查询链接；`shop_products_test` 138 passed、`elementor_mcp_test` 130 passed、`verify.sh` PASS 156 FAIL 0。客户账户另立 S26（P1）。
- 2026-12-30：**S9 支付网关接口与实现 已交付**（change `shop-payment-gateway`，1.3.058）：`app/ShopPayment.php`（`ShopPaymentGateway` 接口 + `manual`/`cod` 实现）+ `Shop::PAYMENT_GATEWAYS/gateways/currentGateway` + `checkout()` 按网关写 `payment_json` + 结算页/下单页/后台订单详情展示 + 后台设置网关 + MCP；`shop_products_test` 145 passed、`elementor_mcp_test` 133 passed、`verify.sh` PASS 156 FAIL 0。**P0（S1–S9）全部交付。**
- 2026-12-30：**S10 退款/退货 已交付**（change `shop-refunds`，1.3.059）：迁移 `048_shop_refunds.sql`（`shop_order_refunds` + `shop_orders.refunded_cents`）、`Shop::createRefund/refunds`（状态与金额校验、可选回补库存、全额自动置 refunded）、后台订单详情退款区块 + 退款记录、MCP `shop_order_refund`、前台查询页显示已退款；`shop_products_test` 152 passed、`elementor_mcp_test` 134 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S11 优惠券扩展 已交付**（change `shop-coupon-ext`，1.3.060）：迁移 `049_shop_coupon_ext.sql`（`applies_to/applies_ids/per_customer_limit/auto`）、`free_shipping` 类型、按商品/分类限定、每客户限次、自动折扣（`autoCoupon` 取最优）、后台优惠券编辑页、MCP schema/出参；另修 `Shop::add()` 多商品加购丢行；`shop_products_test` 159 passed、`elementor_mcp_test` 135 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S12 订单管理增强 已交付**（change `shop-order-admin`，1.3.061）：迁移 `050_shop_order_notes.sql`（备注/时间线）、`Shop::addOrderNote/orderNotes/updateOrderShipping/ordersPage`、后台订单列表搜索+分页、订单详情备注/编辑收件信息、发票打印页；`shop_products_test` 169 passed、`elementor_mcp_test` 135 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S13 库存增强 已交付**（change `shop-inventory`，1.3.062）：迁移 `051_shop_inventory.sql`（`low_stock_threshold`/`allow_backorder` + `shop_inventory_logs`）、`Shop::adjustStock/inventoryLogs/lowStockProducts`、`checkout()` backorder、后台库存调整与低库存标记、MCP `shop_inventory_adjust`；`shop_products_test` 176 passed、`elementor_mcp_test` 138 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S14 商品 SEO 已交付**（change `shop-seo`，1.3.063）：迁移 `052_shop_seo.sql`（`meta_title`/`meta_description`）、`Shop::productMeta/metaHeadHtml`、`PublicSiteShell::page` 注入 head、前台 `/shop`/分类/详情页 meta/canonical/JSON-LD Product、后台 SEO 字段、MCP 支持；`shop_products_test` 181 passed、`elementor_mcp_test` 138 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S15 商品评价与评分 已交付**（change `shop-reviews`，1.3.064）：迁移 `053_shop_reviews.sql`（`shop_reviews`）、`Shop::reviewStats/reviews/review/addReview/setReviewStatus/deleteReview/submitReview/reviewSectionHtml`、前台评分区块与提交表单、`POST /shop/review`、后台「评价」管理页（列表/状态筛选/通过/拒绝/删除）+ 导航入口、MCP 评价 5 工具；`shop_products_test` 190 passed、`elementor_mcp_test` 146 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S16 相关推荐/交叉销售 已交付**（change `shop-related`，1.3.065）：迁移 `054_shop_related.sql`（`shop_products.related_ids`）、`Shop::cleanRelated/relatedIds/related/relatedHtml`（手动优先、同分类补足、不含自身）、详情页推荐区块、`[[shop:related]]`、后台推荐 id 字段、MCP `related`；`shop_products_test` 186 passed、`elementor_mcp_test` 138 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S17 客户订单邮件 已交付**（change `shop-order-email`，1.3.066）：`shop_email` 渠道类型（收件人取 `order.buyer_email`，走系统级 SMTP）、事件 `shop.order.refunded`、`checkout`/`setOrderStatus(shipped)`/`createRefund` 携带买家上下文并门控 `shop_settings.shop_email_enabled`、后台「买家邮件」开关 + 渠道类型选项 + MCP kind 扩展；`notifications_test` 58 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S18 销售报表 已交付**（change `shop-sales-report`，1.3.067）：`Shop::salesReport`（KPI 仅计已收款/发货/退款 + 状态/网关拆分 + 商品 Top10 + 日/周/月趋势）、`salesReportCsv`、后台「销售报表」页（KPI 卡 + 内联柱状趋势 + 维度拆分 + 排行 + 导出按钮）、CSV 导出（UTF-8 BOM，`text/csv`）、导航「销售报表」+ 路由 `GET /shop/report` 与 `export.csv`；`shop_products_test` 194 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S19 批量导入导出 CSV 已交付**（change `shop-csv-io`，1.3.068）：`Shop::exportProductsCsv/importProductsCsv`（价格元、按 slug/sku 匹配更新，逐行 ok/skip/err + 首条错误）、`exportOrdersCsv`、后台商品页导出/导入/模板按钮 + 订单页导出（CSV UTF-8 BOM 附件下载，路由置于 `{id}` 通配前）、5MB/MIME 上传守卫；`shop_products_test` 201 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S21 多币种/市场 已交付**（change `shop-multicurrency`，1.3.070）：`shop_settings` 增 `market_currencies`/`fx_rates`（主币 + 市场外币 + 汇率）、`Shop::marketCurrencies/fxRate/convertCents`（主币基准换算，无汇率不换算，仅展示层不改下单/库存）、后台商城设置「市场货币 + 汇率」输入、MCP settings 暴露；`shop_products_test` 211 passed、`verify.sh` PASS 156 FAIL 0。
- 2026-12-30：**S26 客户账户 已交付**（change `shop-customer-accounts`，1.3.071）：迁移 `055_shop_customers.sql`（`shop_customers`/`shop_customer_sessions`/`shop_addresses`，独立于平台后台会话）、`Shop::registerCustomer/loginCustomer/logoutCustomer/currentCustomer/myOrders` + 地址簿 CRUD、前台 `/account`/`/account/login`/`/account/register`/`/account/orders`/`/account/addresses` 路由与视图、后台客户列表、MCP 客户 3 工具；`customer_account_test` 23 passed、`verify.sh` PASS 156 FAIL 0。
