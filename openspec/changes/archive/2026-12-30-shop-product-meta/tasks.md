# Tasks: shop-product-meta（S4）

- [x] 1. 迁移 `migrations/045_shop_meta.sql`：`product_type` / `tags_json` / `vendor`
- [x] 2. `Shop`：`cleanTags` / `tags`；`create/update` 支持三字段；`list` 支持 tag/vendor/type/q 过滤
- [x] 3. 前台：`/shop` 查询参数、列表卡片与详情页显示品牌/类型/标签、模板标签参数透传
- [x] 4. 后台：商品编辑类型/品牌/标签字段 + 列表显示与筛选
- [x] 5. MCP：商品工具支持 `product_type`/`tags`/`vendor`，`shop_products_list` 支持过滤
- [x] 6. 测试：`shop_products_test` 110 passed、`elementor_mcp_test` 114 passed
- [x] 7. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 8. 交付：主清单 S4 改「已交付」，spec 归档
