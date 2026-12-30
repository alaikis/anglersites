# Tasks: shop-related（S16）

- [x] 1. 迁移 `migrations/054_shop_related.sql`：`shop_products.related_ids`
- [x] 2. `Shop`：`cleanRelated` / `relatedIds` / `related` / `relatedHtml`；create/update 接 `related`；`productDetailHtml` 渲染
- [x] 3. 模板标签 `[[shop:related]]`
- [x] 4. 后台商品编辑「相关推荐 id」字段 + MCP 商品工具 `related`
- [x] 5. 测试：`shop_products_test` 186 passed、`elementor_mcp_test` 138 passed
- [x] 6. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 7. 交付：主清单 S16 改「已交付」，spec 归档
