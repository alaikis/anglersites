# Proposal: shop-order-lookup（S8 游客订单查询）

## Problem

下单后买家只能看到 `/order-placed?order=NO`（不校验邮箱），没有「凭订单号 + 邮箱查询订单」的入口，
无法查看状态、商品行、金额与物流单号。

## Goals

1. `Shop::orderLookup($siteId, $orderNo, $email)`：按订单号/ID + 下单邮箱（大小写不敏感）校验；不匹配返回 null。
2. 前台 `/order-lookup`：GET 表单（订单号 + 邮箱）；POST 校验后渲染订单详情页（状态、时间、物流单号、商品行、金额拆分、收货信息）。
3. `/order-placed` 页给出查询链接（带订单号）。
4. 不匹配时统一提示「订单号或邮箱不匹配」，不泄露订单是否存在。

## Non-Goals

- 不做客户账户（注册/登录/地址簿/订单历史）——另立 P1 change。
- 不做订单修改/取消入口（前台只读）。

## Scope

- `app/Shop.php`：`orderStatusLabel` / `orderLookup` / `orderLookupFormHtml` / `orderLookupHtml`；`orderPlacedHtml` 加查询链接。
- `public/index.php`：`/order-lookup` 路由（GET 表单 / POST 查询 / GET 带参查询）。
- 测试：`tests/shop_products_test.php`。
