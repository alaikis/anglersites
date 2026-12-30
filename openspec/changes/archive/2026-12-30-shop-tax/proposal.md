# Proposal: shop-tax（S6 税费）

## Problem

结算没有税费：`shop_orders` 无税额字段，`checkout()` 不计算税，设置页无税率配置，
无法满足含税/不含税两种定价场景。

## Goals

1. 商城设置增 `tax_enabled` / `tax_rate`（百分比）/ `tax_inclusive`（价内税开关）。
2. `Shop::taxCents()`：不含税模式按折后小计外加；含税模式从价内拆出；未启用返回 0。
3. `Shop::orderTotalCents()` 统一合计口径；`checkout()` 写入 `shop_orders.tax_cents`。
4. 前台结算页/下单成功页、后台订单详情显示税额；后台商城设置增税费配置。
5. MCP `shop_settings_get/set` 支持三字段；订单出参含 `tax_cents`。

## Non-Goals

- 不做多税率/按地区/按分类税率。
- 不做税号/免税证书。

## Scope

- `migrations/046_shop_tax.sql`：`shop_orders.tax_cents`。
- `app/Shop.php`：settings 默认值、`taxRate/taxCents/taxInclusive/orderTotalCents`、`checkout()`、`checkoutHtml()`、`orderPlacedHtml()`。
- `app/Controllers/Admin.php` + `views/pages/shop_settings.php` + `views/pages/shop_order_edit.php`。
- `app/Controllers/Mcp.php`：settings get/set + `shapeShopOrder`。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
