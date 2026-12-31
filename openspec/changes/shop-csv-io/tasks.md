# Tasks: shop-csv-io（S19）

- [x] 1. `Shop::PRODUCT_CSV_COLUMNS`（16 列）+ `exportProductsCsv`（价格元、category→slug、tags 逗号）
- [x] 2. `Shop::importProductsCsv` + `productCsvRow`（首行表头检测、slug/sku 匹配更新否则新建、逐行 ok/skip/err）
- [x] 3. `Shop::exportOrdersCsv`（订单全字段 + 状态筛选，金额元）
- [x] 4. `Admin`：`shopProductsExportCsv`/`shopProductsTemplate`/`shopProductsImport`（上传守卫 + PRG）/`shopOrdersExportCsv`/`alignCsvRow`
- [x] 5. 路由（置于 `{id}` 通配前）+ 商品页/订单页按钮（导入 multipart + CSRF）
- [x] 6. 测试：`shop_products_test` 201 passed（+3：导出/导入新建更新跳过/订单导出/模板）、`verify.sh` PASS 156 FAIL 0
- [x] 7. 交付：主清单 S19 改「已交付」，spec 归档
