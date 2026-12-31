# shop-sales-report delta spec

## Requirements

### Requirement: 销售 KPI 统计
系统 SHALL 提供 `Shop::salesReport(siteId, range, groupBy)`，返回区间内销售额（仅 `paid`/`shipped`/`refunded`）、订单数、客单价、退款额、折扣额（整数分）；`range` 支持 `7d`/`30d`/`90d`/`all`。

#### Scenario: 销售额口径
- **WHEN** 区间内 1 笔 `paid` 订单（`total_cents=2000`）+ 1 笔 `pending` 订单
- **THEN** `kpi.revenue_cents=2000`、`kpi.orders=2`

### Requirement: 维度拆分与商品排行
系统 SHALL 返回状态拆分（各状态订单数）、支付网关拆分（按 `payment_json.gateway_name` 计数）与商品排行（按销售额 Top 10，含销量与销售额）。

#### Scenario: 商品排行
- **WHEN** 商品 X 在区间内售出 2 件（`line_total_cents` 合计 2000）
- **THEN** `top_products` 含 X，`qty=2`、`revenue_cents=2000`

### Requirement: 销售趋势
系统 SHALL 按 `groupBy`（`day`/`week`/`month`）聚合区间内已收款订单的销售额与订单数，返回时间序列。

#### Scenario: 按日趋势
- **WHEN** 3 笔已收款订单分布在不同日期
- **THEN** `trend` 含对应日期的 `revenue_cents` 与 `orders`

### Requirement: 后台报表页与 CSV 导出
系统 SHALL 在后台提供「销售报表」页（KPI 卡 + 趋势 + 维度拆分 + 商品排行）与 CSV 导出（UTF-8 BOM，`text/csv` 附件下载）。

#### Scenario: 报表页渲染
- **WHEN** 访问 `GET /admin/s/{site}/shop/report`
- **THEN** 页面含「销售报表」「商品排行」与 KPI

#### Scenario: CSV 导出
- **WHEN** 访问 `GET /admin/s/{site}/shop/report/export.csv`
- **THEN** 返回 `text/csv` 附件，含汇总与订单明细行
