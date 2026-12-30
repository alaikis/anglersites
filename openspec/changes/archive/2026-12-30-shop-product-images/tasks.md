# Tasks: shop-product-images（S1）

- [x] 1. 迁移 `migrations/042_shop_media.sql`：`shop_products.images_json`（幂等护栏）
- [x] 2. `Shop::images()` / `Shop::cleanImages()`；`create()` / `update()` 支持 `images`
- [x] 3. 前台：`productsListHtml()` 主图、`productDetailHtml()` 画廊 + 缩略图
- [x] 4. 后台：`Admin::shopProductInput()` 图片处理 + 编辑页图片区块（上传/媒体 ID/alt/排序/删除）
- [x] 5. MCP：`shop_product_create` / `shop_product_update` schema + dispatch + `shapeShopProduct` / `shop_products_list` 补 `images`
- [x] 6. 测试：`tests/shop_products_test.php` + `tests/elementor_mcp_test.php` 新增图片断言
- [x] 7. 验证：`php -l`、`php bin/migrate.php`、`scripts/verify.sh` 全绿
- [x] 8. 交付：主清单 S1 状态改「已交付」，delta spec 归档
