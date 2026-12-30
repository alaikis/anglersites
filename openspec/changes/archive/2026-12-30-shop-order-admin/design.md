# Design: shop-order-admin（S12 订单管理增强）

## 数据模型

`shop_order_notes`：`id / site_id / order_id / order_no / note / created_by / created_at`。

## 领域层（`app/Shop.php`）

- `orderNotes($siteId, $orderId)`：按创建时间倒序。
- `addOrderNote($siteId, $orderId, $note, $createdBy)`：空备注抛 `SHOP_NOTE_EMPTY`；截断 500 字。
- `updateOrderShipping($siteId, $orderId, $in)`：可改 `buyer_name/buyer_email/buyer_phone/ship_city/ship_postcode/ship_address/ship_note`。
- `ordersPage($siteId, $status, $q, $page, $perPage)`：`q` 匹配 `order_no / buyer_name / buyer_email`（LIKE）；返回 `items/total/page/pages`（page 夹在 1..pages）。

## 后台

- 订单列表：搜索框 `?q=` + 分页链接；显示总数。
- 订单详情：顶部「打印发票」链接；「备注 / 时间线」卡片（表单 + 列表）；「编辑收件信息」卡片。
- 发票页：独立 HTML（`Views::render('pages/shop_order_invoice')`），含商品行、金额拆分、收货信息、物流单号与打印按钮。

## 路由

- `POST /admin/s/{site}/shop/orders/{id}/note`
- `POST /admin/s/{site}/shop/orders/{id}/shipping`
- `GET /admin/s/{site}/shop/orders/{id}/invoice`

## 测试

- `shop_products_test`：添加/列出/空备注校验、改收件信息、搜索命中、状态筛选、后台备注与收件信息 PRG、发票页 200 含商品行与合计、后台订单列表搜索。
