# Tasks: shop-seo（S14）

- [x] 1. 迁移 `migrations/052_shop_seo.sql`：`meta_title`/`meta_description`
- [x] 2. `Shop`：`productMeta` / `metaHeadHtml`；create/update 接字段
- [x] 3. `PublicSiteShell::page` 注入 head；`/shop`/分类/详情页传 SEO head
- [x] 4. 后台商品编辑 SEO 字段 + MCP 商品工具 `meta_title`/`meta_description`
- [x] 5. 测试：`shop_products_test` 181 passed、`elementor_mcp_test` 138 passed
- [x] 6. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 7. 交付：主清单 S14 改「已交付」，spec 归档
