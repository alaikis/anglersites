# Design: shop-coupon-ext（S11 优惠券扩展）

## 数据模型

`shop_coupons` 新增：`applies_to`（all/product/category）、`applies_ids`（JSON 数组）、`per_customer_limit`、`auto`。

## 领域层（`app/Shop.php`）

- `COUPON_TYPES = ['percent', 'fixed', 'free_shipping']`。
- `cleanCouponScope($to, $ids)`：规范化范围（all → 空数组；product/category → 去重截断 200）。
- `couponEligibleCents($coupon, $lines)`：all 全部行；product 按 `product_id`；category 按商品 `category_id`。
- `validateCoupon($siteId, $code, $itemsTotalCents, $ctx = [])` → `evalCoupon()`：
  - 时间窗 / 门槛 / 总限次 / 每客户限次（`per_customer_limit` 按下单邮箱统计非 cancelled 订单）；
  - `free_shipping`：`ok = shipping_cents > 0`，`discount_cents = 0`，`free_shipping = true`；
  - `percent`：`intdiv(eligible × value, 100)`；`fixed`：`min(value, eligible)`。
- `autoCoupon($siteId, $itemsTotalCents, $ctx)`：遍历 `auto=1` 的启用券，按 `discount_cents + (free_shipping ? shipping : 0)` 取最优。
- `createCoupon`：`auto=1` 且无 code → 生成 `AUTO-xxxxxxxx`；`free_shipping` 时 value 归零。
- `checkout()`：先算运费，再按 `coupon` 输入校验；未输入时取 `autoCoupon`；`free_shipping` → 运费归零；折扣计入 `discount_cents` 与 `coupon_code`。
- `checkoutHtml()`：显示「自动折扣已应用：CODE（-x.xx / 免运费）」。

## 后台 / MCP

- 优惠券编辑页：类型加「免邮」；适用范围下拉 + 范围 id；每客户限次；自动折扣勾选。
- `shopCouponInput()` 解析新字段（`applies_ids` 逗号分隔）。
- MCP：`shop_coupon_create/update` schema 增加 `type=free_shipping`、`applies_to`、`applies_ids`、`per_customer_limit`、`auto`；`shapeShopCoupon` 返回这些字段。

## 测试

- `shop_products_test`：免邮券免运费、按商品限定、按分类限定、每客户限次（首次可用/二次被拦）、自动折扣无需券码生效。
- `elementor_mcp_test`：MCP 创建免邮 + 自动 + 范围的券。
