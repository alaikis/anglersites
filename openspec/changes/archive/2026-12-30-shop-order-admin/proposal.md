# Proposal: shop-order-admin（S12 订单管理增强）

## Problem

后台订单只能按状态过滤、最多列 100 条：没有搜索/分页、没有备注时间线、不能改收件信息、也没有可打印的发票。

## Goals

1. 订单备注/时间线：`shop_order_notes` 表 + `Shop::addOrderNote()` / `orderNotes()`；后台订单详情可添加并展示。
2. 订单列表搜索与分页：`Shop::ordersPage($siteId, $status, $q, $page, $perPage)`（`q` 匹配订单号/买家/邮箱），后台列表 `?q=` + `?page=`。
3. 订单编辑：`Shop::updateOrderShipping()` 改收件信息（收货人/邮箱/电话/城市/邮编/地址/备注）；后台表单保存。
4. 发票打印：`/admin/s/{site}/shop/orders/{id}/invoice` 独立打印友好页（商品行/金额/收货信息/物流单号）。

## Non-Goals

- 不做草稿订单（后台手工建单）。
- 不做订单商品行增删改价。

## Scope

- `migrations/050_shop_order_notes.sql`。
- `app/Shop.php`：`orderNotes` / `addOrderNote` / `updateOrderShipping` / `ordersPage`。
- `app/Controllers/Admin.php`：`shopOrders`（搜索分页）、`shopOrderEdit`（notes）、`shopOrderNote`、`shopOrderUpdateShipping`、`shopOrderInvoice`。
- `public/index.php`：路由。
- `views/pages/shop_orders.php`、`shop_order_edit.php`、`shop_order_invoice.php`。
- 测试：`tests/shop_products_test.php`。
