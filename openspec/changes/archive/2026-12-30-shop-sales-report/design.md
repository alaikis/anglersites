# Design: shop-sales-report（S18 销售报表）

## 决策

### 数据口径
- 销售额 KPI 只统计「已收款及以后」状态（`paid`/`shipped`/`refunded`），`pending`/`cancelled` 不计入 revenue，但计入订单数。
- `avg_cents` = revenue / orders（整数分除，向下取整）。
- 金额一律整数分，展示时 `/100` 配 `number_format(…, 2)`；货币取 `shop_settings.currency`（默认 CNY）。
- 退款额 = `SUM(refunded_cents)`（部分+全额）。

### 趋势聚合
- `groupBy`：`day`/`week`/`month`，用 SQLite `strftime` 分桶；周用 `%Y-W%W`，月用 `%Y-%m`，日用 `%Y-%m-%d`。
- 趋势只统计已收款及以后状态（与 KPI 一致）。
- 前端用内联 `<div>` 柱状图（flex + 高度百分比），不引第三方 JS。

### 维度拆分
- 状态拆分：`GROUP BY status` 计数。
- 网关拆分：从 `payment_json` 提取 `gateway_name` 分组计数（JSON 在应用层解码后按名聚合，避免 SQLite JSON 函数依赖）。

### 商品排行
- `shop_order_items JOIN shop_orders`，按 `SUM(line_total_cents)` 倒序 Top 10；只统计区间内订单的明细行。

### CSV 导出
- 无现成 CSV 机制，新建：`Res::header` 设 `Content-Type: text/csv; charset=utf-8` + `Content-Disposition`，写 UTF-8 BOM（`\uFEFF`）让 Excel 正确识别中文，`fputcsv` 到 `php://output`，最后 `exit`。
- 行结构：表头 + 汇总行 + 趋势行 + 排行行 + 订单明细行（用首列标签 `销售报表/趋势/top/order` 区分类型）。
- 不使用 `Res::html`（它会强制 `text/html`）。

### 区间
- `range`：`7d`/`30d`/`90d`/`all`，由 `rangeFrom` 转 UTC 起始 `Y-m-d H:i:s`（`all` 为 null 不过滤）。

## 非目标
- 不做跨站汇总、不做实时 WebSocket 刷新。
- 不做图表主题/导出图片。
