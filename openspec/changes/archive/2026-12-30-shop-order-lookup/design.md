# Design: shop-order-lookup（S8 游客订单查询）

## 领域层（`app/Shop.php`）

- `orderStatusLabel($status)`：pending 待付款 / paid 已付款 / shipped 已发货 / cancelled 已取消 / refunded 已退款。
- `orderLookup($siteId, $orderNo, $email)`：`SELECT * FROM shop_orders WHERE site_id=? AND (order_no=? OR id=?) AND lower(buyer_email)=? AND deleted_at IS NULL`；
  命中则返回 `order($siteId, id)`（含 items），否则 null。
- `orderLookupFormHtml($site, $err)`：GET/POST 表单（订单号 + 邮箱）。
- `orderLookupHtml($site, $order)`：状态、下单时间、物流单号、商品行（含变体标签）、金额拆分（小计/折扣/运费/税费/合计）、收货信息。
- `orderPlacedHtml`：追加「查询订单」链接 `/order-lookup?order={order_no}`。

## 路由（`public/index.php`）

- `GET /order-lookup` → 查询表单。
- `POST /order-lookup` → 校验订单号 + 邮箱；命中渲染详情，否则表单带错误提示。
- `GET /order-lookup?order=NO&email=...` → 带参查询（命中渲染详情，否则提示）。

## 测试

- `shop_products_test`：订单号+邮箱匹配、邮箱不匹配 null、订单号不存在 null、结果页渲染、表单渲染、下单页查询链接、HTTP GET/POST 命中与不匹配提示。
