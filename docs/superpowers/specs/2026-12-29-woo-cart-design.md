# 电商能力（WooCommerce 式）— anglercms 设计

## 目标
给渔夫建站（anglercms）增加通用电商能力：商品目录、购物车、结算下单、订单与收款管理、优惠券、运费与库存。首期不做在线支付网关，收款走「手动核销」，但预留可插拔的支付网关接口。

## 范围（首期）
- **做**：商品模型（SKU/价格/库存/规格）、商品后台管理、前台商品列表页与商品页（模板标签 + 标签块）、游客/会话购物车、结算下单（收件信息 + 优惠券 + 运费 + 库存扣减）、订单状态机与后台订单管理、通知事件（新订单/付款成功/发货）、MCP 与 REST 只读接口、模板标签（商品/购物车/结算）。
- **不做（首期）**：在线支付网关实现（只留接口与 `payments` 预留表）、多币种、数字商品/虚拟发货、会员账户与登录购物车（游客购物车为默认）。
- **明确反对**：不在站点模板/插件里写死品牌或商品；商品数据全部在站点库内，按 `site_id` 隔离。

## 数据模型（新迁移 `040_shop.sql`）
- `shop_products`：站点商品（slug、名称、摘要、图文正文、价格分、库存、`attrs_json` 规格键值、上下架、`deleted_at`）
- `shop_orders`：订单（`order_no` 唯一、买家信息、收货地址、金额拆分：商品/折扣/运费/合计、状态 `pending/paid/fulfilled/cancelled`、`payment_json`、发货单号）
- `shop_order_items`：订单商品行（商品快照名/价、数量、行小计）
- `shop_coupons`：优惠券（代码、类型 `percent/fixed`、值、最低消费、有效期、限次、已用数）
- `shop_settings`：站点电商开关（启用、默认货币、运费策略、下单通知开关）

铁律沿用现有：所有查询带 `site_id`；金额一律整数分，避免浮点；迁移只增不改。

## 领域服务
新 `app/Shop.php`（单文件领域类，风格同 `Ads.php`/`Contact.php`）：
- 商品 CRUD / 列表 / 详情
- 购物车：游客用签名 cookie（`shop_cart` token）映射服务端存储（`shop_carts` 表或 `settings` 侧的 JSON 行，按站点隔离）；加/改量/删/取总价与运费
- 下单：校验库存与优惠券 → 原子扣库存 + 建订单（事务）→ 触发 `shop.order.created`
- 订单管理：列表/详情/改状态/手动核销（`pending → paid → fulfilled`，附发货单号）→ 触发 `shop.order.paid` / `shop.order.shipped`
- 优惠券校验（有效期/门槛/限次）
- 运费：站点级策略（固定/按金额免邮门槛/按件计），存 `shop_settings`

## 前台
- 路由：`/shop` 商品列表（可选分类过滤）、`/shop/{slug}` 商品详情（加购按钮 + 数量 + 规格选择）
- 购物车页 `/cart`（列表、改量、合计、去结算）
- 结算页 `/checkout`（收件表单 + 优惠券 + 运费 → 提交生成订单，落地页 `/order/{order_no}`）
- 模板标签：`[[shop:products list=8]]`、`[[shop:product <slug>]]`、`[[shop:cart]]`、`[[shop:checkout]]`，走 `TemplateTags` 分发（正文与模板统一）
- 加购/改量走 AJAX（`/shop/cart/add` 等），无登录门槛

## 后台（Admin + views/pages）
- 新菜单组「商城」：`/admin/s/{site}/shop`（商品列表 + 新建/编辑抽屉）、`/shop/orders`（订单列表 + 详情 + 核销/发货 + 取消）、`/shop/coupons`、`/shop/settings`（开关/货币/运费）
- 复用现有抽屉 + 表单 + TDesign 风格；写操作统一 `Auth::assertCsrf()` + PRG

## 支付网关预留
`PaymentGateway` 接口（`charge(order, payload): string` + `webhook(...)`）与 `payments` 表结构预留；首期实现 `ManualGateway`（后台核销即付款成功），Stripe/支付宝接入留待下一期，接口与状态机不变。

## 通知
复用 `Notifications::dispatch`，新增事件 `shop.order.created` / `shop.order.paid` / `shop.order.shipped`。

## 测试
纯 PHP 断言脚本 `tests/shop_test.php`：商品 CRUD、加购/改量/总价、优惠券边界、库存扣减（并发下单不超卖：事务 + 行锁 `UPDATE ... WHERE stock >= qty`）、下单幂等、订单状态机、运费计算、`/shop` 路由 200、标签渲染。

## 明确不做（首期）
- 在线支付网关的真实对接（无 API key 商户配置）
- 会员账户体系与登录购物车合并
- 多币种/多语言商品（沿用站点 i18n 框架即可）
- 批量导入导出商品（CSV）
- 物流轨迹跟踪（只记发货单号）

## 交付拆分（逐项确认用）
1. 数据层 + 商品 CRUD + 后台商品管理
2. 购物车（前台 + AJAX + 标签）
3. 结算下单 + 订单 + 库存 + 优惠券 + 运费
4. 后台订单/优惠券/设置 + 通知事件
5. 前台模板标签与商品页/列表页
6. MCP/REST 只读接口 + 测试补齐

## 交付记录
- 2026-12-30 交付全部 6 项（1.3.048）：
  1. `migrations/040_shop.sql` + `migrations/041_shop_orders.sql`（shop_payments 预留、shop_seq 订单号序列）+ `app/Shop.php`（商品 CRUD / 购物车 / 优惠券校验 / 运费策略）
  2. 购物车：`Shop::add/setQty/remove/clear/cartOf` + cookie（`ac_shop_cart`，HttpOnly/SameSite=Lax/30d）；`Shop::putItems` 统一落库
  3. 结算下单：`Shop::checkout()` 事务原子扣库存（`UPDATE ... WHERE stock = -1 OR stock >= ?`，rows=0 判超卖）、优惠券核销、订单号序列 `SO+n`、`shop_orders`/`shop_order_items`；幂等防重复（同 cart+email 1h 内 pending 直接返回）；`Shop::setOrderStatus()` 状态机 `pending→paid→shipped→refunded` / `pending→cancelled`（取消回补库存）；`Shop::validateCoupon/redeemCoupon/createCoupon/updateCoupon/toggleCoupon/deleteCoupon`；`Shop::shippingCents`（free/flat/per_item/threshold_free）
  4. 后台：`Admin::shopProducts/shopProductNew/Store/Edit/Update/Toggle/Delete`、`shopOrders/shopOrderEdit/shopOrderStatus`、`shopCoupons/...`、`shopSettings/Save` + 视图 `views/pages/shop_*.php` + `_nav.php` 商城组（商品/订单/优惠券/设置）+ `_icons.php` 加 `shop` 图标
  5. 前台路由（`public/index.php` POST 拦截 + GET 路由）：`/shop` 列表、`/shop/{slug}` 详情（加购表单）、`/cart`、`/checkout`（收件+券+运费）、`/order-placed`；`PublicSiteShell::page()` 套站点主题；模板标签 `[[shop:products list=8]]` / `[[shop:product <slug>]]` / `[[shop:cart]]` / `[[shop:checkout]]` 走 `TemplateTags::shopTag`
  6. MCP 只读工具 `shop_products_list`（`site:read` scope）+ `tests/shop_products_test.php` 并入 `scripts/verify.sh`（1.3.048 新增 22 项断言）
  - 通知事件：`shop.order.created/paid/shipped` 已加入 `Notifications::EVENTS`
  - VERSION：1.3.047 → 1.3.048
