# Design: shop-tax（S6 税费）

## 设置项（`shop_settings`）

`tax_enabled`（0/1）、`tax_rate`（百分比，如 13）、`tax_inclusive`（0/1，价内税）。

## 计算（`app/Shop.php`）

- `taxRate($siteId)`：未启用返回 0。
- `taxCents($siteId, $baseCents)`：
  - 不含税：`round(base × rate / 100)`（外加）。
  - 含税：`round(base × rate / (100 + rate))`（从价内拆出）。
- `taxInclusive($siteId)`；`orderTotalCents()`：`base + (不含税?tax:0) + shipping`。
- `checkout()`：`$base = itemsTotal - discount`；`$tax = taxCents(base)`；`total = orderTotalCents(...)`；订单写入 `tax_cents`。

## 展示

- `checkoutHtml()`：运费行后加「税费（已含）/税费」行；合计按 `orderTotalCents` 口径预览。
- `orderPlacedHtml()`：有税额时显示「其中税费」。
- 后台订单详情：金额区加「税费」行。
- 后台商城设置：启用税费 / 税率 / 含税开关。

## MCP

- `shop_settings_get` / `shop_settings_set`：`tax_enabled` / `tax_rate` / `tax_inclusive`。
- `shapeShopOrder()`：返回 `tax_cents`。

## 测试

- `shop_products_test`：不含税/含税税额、未启用为 0、下单税额与合计、下单成功页/结算页显示税额。
- `elementor_mcp_test`：settings 税费读写、订单出参含 `tax_cents`。
