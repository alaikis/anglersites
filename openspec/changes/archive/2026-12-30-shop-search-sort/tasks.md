# Tasks: shop-search-sort（S5）

- [x] 1. `Shop::list()` 增 `sort` 与价格区间过滤；`effectivePriceCents()`
- [x] 2. `productsListHtml()` 支持 `q/min/max/sort` 与 `controls` 搜索排序表单
- [x] 3. `/shop` 路由读取 `q`/`min`/`max`/`sort` 并传 `controls=1`
- [x] 4. 模板标签文档条目 + 参数透传
- [x] 5. MCP `shop_products_list` 支持 `sort`/`min_price_cents`/`max_price_cents`
- [x] 6. 测试：`shop_products_test` 116 passed、`elementor_mcp_test` 116 passed
- [x] 7. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 8. 交付：主清单 S5 改「已交付」，spec 归档
