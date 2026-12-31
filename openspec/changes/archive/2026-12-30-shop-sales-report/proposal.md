# Proposal: shop-sales-report（S18 销售报表）

## Problem

后台无销售统计/报表：看不到销售额、订单数、客单价、趋势、商品排行；无法导出。

## Goals

1. 后台「销售报表」页：时间范围内 KPI（销售额/订单数/客单价/退款额）、按日/周/月销售趋势、商品排行（销量/销售额 Top N）、维度拆分（状态/支付网关）。
2. 数据接口 `Shop::salesReport(siteId, range, groupBy)`（纯读，不影响下单）与 `Shop::salesReportCsv(siteId, range)`。
3. CSV 导出（报表 + 订单明细），UTF-8 BOM，`text/csv` 下载。
4. 导航「销售报表」入口 + 路由。

## Non-Goals

- 不做实时图表库（用内联 SVG 趋势条/柱状图，无第三方 JS）。
- 不做跨站汇总（单站报表）。

## Scope

- `app/Shop.php`：`salesReport` / `salesReportCsv` / `salesTrend`。
- `app/Controllers/Admin.php`：`shopReport` / `shopReportCsv`。
- `public/index.php`：`GET /admin/s/{site}/shop/report` 与 `GET .../shop/report/export.csv`。
- `views/pages/shop_report.php`：KPI 卡 + 趋势 + 排行 + 维度拆分 + 导出按钮。
- `views/_nav.php`：销售报表入口。
- 测试：`tests/shop_products_test.php`（`salesReport` 断言）。
