# Tasks: shop-variants（S3）

- [x] 1. 迁移 `migrations/044_shop_variants.sql`：`options_json` + `shop_product_variants` + 订单行 `variant_id`/`variant_label`
- [x] 2. `Shop`：选项/变体清洗、矩阵、保存、按选项解析、起价；商品 create/update 接 options/variants
- [x] 3. 购物车：`variant_id` 定位、变体价/库存、`hydrate` 变体行、`cartAdd` 解析选项、`cartSetQty` 带变体
- [x] 4. 结算：原子扣变体库存、订单行快照变体、取消回补变体库存
- [x] 5. 前台：详情页选项下拉、起价、购物车/订单页变体标签
- [x] 6. 后台：商品编辑「选项 + 变体矩阵」区块 + `shopProductInput` 解析
- [x] 7. MCP：商品工具 `options`/`variants` + `shapeShopProduct` 返回
- [x] 8. 测试：`shop_products_test` 100 passed、`elementor_mcp_test` 111 passed
- [x] 9. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 10. 交付：主清单 S3 改「已交付」，spec 归档
