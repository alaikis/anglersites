# Tasks: shop-categories（S2）

- [x] 1. 迁移 `migrations/043_shop_categories.sql`：`shop_categories` 表 + `shop_products.category_id`
- [x] 2. `Shop`：分类 CRUD / `categoryFlat` / `categoryDescendants` / `cleanCategoryId`；商品 `create/update/list` 接分类
- [x] 3. 前台：`productsListHtml` 分类过滤 + 分类链接、`categoryPageHtml`、`categoriesHtml`、路由 `/shop?category=` 与 `/shop/category/{slug}`
- [x] 4. 模板标签：`[[shop:categories]]`、`[[shop:products category=slug]]`
- [x] 5. 后台：分类管理页（列表/新建/编辑/启停/删除）+ 商品编辑分类下拉 + 商品列表分类列与筛选 + 导航「分类」
- [x] 6. MCP：分类 5 工具 + 商品 `category`
- [x] 7. 测试：`shop_products_test` 83 passed、`elementor_mcp_test` 107 passed
- [x] 8. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 9. 交付：主清单 S2 改「已交付」，spec 归档
