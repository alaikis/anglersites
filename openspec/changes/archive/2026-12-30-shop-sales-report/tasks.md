# Tasks: shop-sales-report（S18）

- [x] 1. `Shop::salesReport(siteId, range, groupBy)`（KPI/状态拆分/网关拆分/商品 Top/趋势）+ `salesTrend` + `rangeFrom`（纯读聚合，金额整数分）
- [x] 2. `Shop::salesReportCsv(siteId, range)`（表头 + 汇总 + 趋势 + 排行 + 订单明细）
- [x] 3. `Admin::shopReport` / `Admin::shopReportCsv`（`Views::admin('shop_report')` + CSV 流式导出，UTF-8 BOM，`Res::header` + `fputcsv`）
- [x] 4. 路由 `GET /admin/s/{site}/shop/report` 与 `GET .../shop/report/export.csv` + 导航「销售报表」（chart 图标）
- [x] 5. 视图 `views/pages/shop_report.php`：KPI 卡 + 内联 SVG 柱状趋势 + 状态/网关维度拆分 + 商品排行 Top + 导出按钮
- [x] 6. 测试：`shop_products_test` 194 passed（+8：KPI/状态/排行/趋势/CSV/报表页/CSV 导出）、`verify.sh` PASS 156 FAIL 0
- [x] 7. 交付：主清单 S18 改「已交付」，spec 归档
