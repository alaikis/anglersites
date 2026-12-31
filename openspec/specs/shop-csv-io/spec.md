# shop-csv-io delta spec

## Requirements

### Requirement: 商品导出 CSV
系统 SHALL 提供 `Shop::exportProductsCsv(siteId)`，返回含 16 列表头的行数组；价格为元（`price_cents/100`）、`category` 为分类 slug、`tags` 逗号分隔、`enabled`/`allow_backorder` 为 `1`/`0`。

#### Scenario: 导出含数据行
- **WHEN** 站点存在商品
- **THEN** 返回首行表头 + 每个商品一行，价格列为元

### Requirement: 商品导入 CSV
系统 SHALL 提供 `Shop::importProductsCsv(siteId, rows)`，按 `slug` 精确 → `sku`（站点唯一）匹配更新、否则新建；`name` 缺失或单行 `HttpError` 记为跳过并返回 `errors[{row,message}]`；返回 `{created,updated,skipped,errors}`，不中断后续行。

#### Scenario: 新建 + 更新 + 跳过
- **WHEN** 3 行：新 slug、命中 sku 更新、空 name
- **THEN** `created=1`、`updated=1`、`skipped=1`，且新商品落库（价格/库存正确）

### Requirement: 订单导出 CSV
系统 SHALL 提供 `Shop::exportOrdersCsv(siteId, status)`，返回订单全字段（订单号/状态/买家/金额元/运费/税/折扣/退款/券/创建时间）+ 表头，支持按状态筛选。

#### Scenario: 订单导出
- **WHEN** 存在已付款订单
- **THEN** 返回行含 `order_no` 与 `total_yuan`

### Requirement: 后台导入导出 UI 与下载
系统 SHALL 在后台商品页提供「CSV 模板 / 导出 CSV / 导入 CSV」按钮、订单页提供「导出 CSV」按钮；导出为 `text/csv` 附件（UTF-8 BOM），导入走 `Auth::assertCsrf()` + 5MB 守卫 + PRG 回列表带统计。

#### Scenario: 路由不被 `{id}` 通配吞掉
- **WHEN** 访问 `GET /admin/s/{site}/shop/products/export.csv`
- **THEN** 命中导出处理器（非 `shopProductEdit`）
