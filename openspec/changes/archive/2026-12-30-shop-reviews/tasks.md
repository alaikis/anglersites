# Tasks: shop-reviews（S15）

- [x] 1. 迁移 `migrations/053_shop_reviews.sql`：`shop_reviews`
- [x] 2. `Shop`：`reviewStats`/`reviews`/`review`/`addReview`/`setReviewStatus`/`deleteReview`/`submitReview`/`reviewSectionHtml`
- [x] 3. 前台详情页评分区块 + 已通过评价 + 提交表单；`POST /shop/review`
- [x] 4. 后台「评价」管理页（列表/状态筛选/通过/拒绝/删除）+ 导航入口 + MCP 评价 5 工具
- [x] 5. 测试：`shop_products_test` 190 passed、`elementor_mcp_test` 146 passed
- [x] 6. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿（PASS 156 FAIL 0）
- [x] 7. 交付：主清单 S15 改「已交付」，spec 归档
