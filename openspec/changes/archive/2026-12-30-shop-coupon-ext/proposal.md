# Proposal: shop-coupon-ext（S11 优惠券扩展）

## Problem

优惠券只有 percent / fixed 两种类型与全局门槛/限次：没有免邮券、不能限定商品/分类、
没有每客户限次，也不能做自动折扣（无需输入券码）。

## Goals

1. 新券类型 `free_shipping`（免邮券：折扣 = 运费，运费为 0 时不可用）。
2. 适用范围 `applies_to`（all / product / category）+ `applies_ids`（商品 id 或分类 id 数组）；折扣只按范围内商品小计计算。
3. 每客户限次 `per_customer_limit`（按 `buyer_email` 统计已用订单数，非 cancelled）。
4. 自动折扣 `auto=1`：无需券码，结算时自动匹配最优；`code` 可空（自动生成 `AUTO-` 内部码）。
5. 后台优惠券编辑页支持上述字段；MCP 优惠券工具支持新字段并返回。
6. 修复 `Shop::add()` 多商品加购时丢弃其他购物车行的缺陷（S11 暴露）。

## Non-Goals

- 不做买 X 赠 Y / 阶梯折扣。
- 不做优惠券与客户分群绑定（客户账户另立 S26）。

## Scope

- `migrations/049_shop_coupon_ext.sql`：`shop_coupons` 增 `applies_to` / `applies_ids` / `per_customer_limit` / `auto`。
- `app/Shop.php`：`COUPON_TYPES`、`cleanCouponScope`、`couponEligibleCents`、`evalCoupon`、`validateCoupon(ctx)`、`autoCoupon`、`createCoupon/updateCoupon`、`checkout()` 集成、`checkoutHtml()` 自动折扣提示、`add()` 修复。
- `app/Controllers/Admin.php` + `views/pages/shop_coupon_edit.php`。
- `app/Controllers/Mcp.php`：优惠券 schema + `shapeShopCoupon`。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
