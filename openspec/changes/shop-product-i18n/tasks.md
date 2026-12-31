# Tasks: shop-product-i18n（S22）

- [x] 1. 迁移 `migrations/056_shop_product_i18n.sql`：`shop_product_translations`
- [x] 2. `Shop`：`PRODUCT_I18N_FIELDS` + `translations/saveTranslations/localizedProduct/visitorLocale`；`create`/`update` 接 `translations`；`priceFromLabel` 本地化「起」
- [x] 3. 前台 `/shop`/`/shop/category`/`/shop/{slug}` 解析访客语言（`?lang` 优先）并传入 `locale`，详情页 title/meta 用本地化商品
- [x] 4. 后台 `shopProductInput.collectTranslations` + `shop_product_edit` 多语言区块（按 `Sites::languages`）+ 控制器传 `languages`/`translations`
- [x] 5. MCP `shop_product_create/update` 接 `translations` + `shapeShopProduct` 出参；CSV `PRODUCT_CSV_COLUMNS` 加 `translations` 列 + 导出/导入/`parseTranslationsCsv`
- [x] 6. 测试：`shop_products_test` 220 passed（+8：翻译 CRUD/按语言取/回退/详情/列表/前台 ?lang/出参）、`verify.sh` PASS 156 FAIL 0
- [x] 7. 交付：主清单 S22 改「已交付」，spec 归档
