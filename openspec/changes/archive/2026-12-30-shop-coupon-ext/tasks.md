# Tasks: shop-coupon-ext（S11）

- [x] 1. 迁移 `migrations/049_shop_coupon_ext.sql`：`applies_to` / `applies_ids` / `per_customer_limit` / `auto`
- [x] 2. `Shop`：`COUPON_TYPES`、`cleanCouponScope`、`couponEligibleCents`、`evalCoupon`、`validateCoupon(ctx)`、`autoCoupon`
- [x] 3. `createCoupon/updateCoupon` 支持新字段（auto 生成内部码；free_shipping value=0）
- [x] 4. `checkout()` 集成（先算运费再校验券；未输码用自动折扣；免邮归零）+ `checkoutHtml()` 提示
- [x] 5. 修复 `Shop::add()` 多商品加购丢弃其他行
- [x] 6. 后台优惠券编辑页 + `shopCouponInput`；MCP schema + `shapeShopCoupon`
- [x] 7. 测试：`shop_products_test` 159 passed、`elementor_mcp_test` 135 passed
- [x] 8. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 9. 交付：主清单 S11 改「已交付」，spec 归档
