# Proposal: shop-multicurrency（S21 多币种/市场）

## Problem

仅每商品 `currency` 字段 + 站点默认币（`shop_settings.currency`，默认 CNY），无市场货币概念、无汇率换算；混币购物车直接按分相加（潜在隐患）。

## Goals

1. 市场货币：后台商城设置选「市场货币」（主币 + 可选外币），商品 currency 可覆盖；结算/报表/CSV/前台按市场货币展示。
2. 汇率换算：`shop_settings.fx_rates`（基础币 → 各币 汇率）+ `Shop::convertCents(siteId, cents, from, to)` 工具；订单/商品跨币展示。
3. 不改库存/下单逻辑（汇率仅用于展示与报表换算，下单仍以各商品自身币种落分）。

## Non-Goals

- 不做多市场归属（商品归属多个区域/市场）——本期仅「主市场货币 + 汇率」。
- 不做实时汇率拉取（汇率由商家在设置里手工维护）。
- 不做混币购物车的逐行换算（本期仅展示层换算）。

## Scope

- `app/Shop.php`：`settings` 默认 `market_currencies`/`fx_rates`；`convertCents` / `fxRate` / `marketCurrencies` 工具。
- `app/Controllers/Admin.php` + `views/pages/shop_settings.php`：市场货币选择 + 汇率输入（`fx_<code>`）。
- 展示：报表/CSV/前台价格按市场货币（`priceLabel` 已支持 currency 参数，主要补报表/订单 CSV 货币列）。
- MCP `shop_settings_get`/`update` 暴露 `fx_rates`/`market_currencies`。
- 测试：`tests/shop_products_test.php`（`convertCents`/`fxRate`/`marketCurrencies` + 报表货币）。
