# Proposal: shop-csv-io（S19 批量导入导出 CSV）

## Problem

商品无批量导入/导出，运营需逐个手填；订单无法批量导出。

## Goals

1. 商品导出 CSV（16 列：slug/name/price_yuan/sku/stock/category/product_type/tags/vendor/meta/enabled 等）。
2. 商品导入 CSV：模板下载 + 上传解析 + 按 `slug`/`sku` 匹配更新、否则新建 + 逐行 ok/skip/err 报告。
3. 订单导出 CSV（全字段 + 状态筛选）。
4. 后台商品页/订单页按钮，CSV 附件下载（UTF-8 BOM）。

## Non-Goals

- 不做图片/媒体上传导入（仅字段级）。
- 不做增量/断点续传。
- 不做 MCP 导入导出（本期仅后台）。

## Scope

- `app/Shop.php`：`PRODUCT_CSV_COLUMNS` / `exportProductsCsv` / `importProductsCsv` / `productCsvRow` / `exportOrdersCsv`。
- `app/Controllers/Admin.php`：`shopProductsExportCsv` / `shopProductsTemplate` / `shopProductsImport` / `shopOrdersExportCsv` + `alignCsvRow`。
- `public/index.php`：导出/模板/导入/订单导出路由（置于 `{id}` 通配前）。
- `views/pages/shop_products.php`：模板/导出/导入按钮；`views/pages/shop_orders.php`：导出按钮。
- 测试：`tests/shop_products_test.php`（导出/导入/订单导出断言）。
