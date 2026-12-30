# Proposal: shop-shipping-zones（S7 运费分区与按重量计费）

## Problem

运费只有站点级全局 4 种模式（free/flat/per_item/threshold_free），不支持按城市分区、
也不支持按重量计费；`weight_g` 已存但未参与计算。

## Goals

1. 新增 `shop_shipping_zones`（名称、城市列表、模式 free/flat/per_item/weight/threshold_free、费率、门槛、排序、启用）。
2. 站点设置增 `shipping_weight_per_kg_cents`，`shipping_mode` 支持 `weight`。
3. `Shop::shippingCents()` 增重量与城市参数：先按城市匹配分区（有城市列表的区），再回落默认区（城市列表为空），
   再回落站点全局设置；按重量模式按「订单总重量(克)/1000 × 每公斤运费」，无重量回落固定运费。
4. `checkout()` 传城市与订单总重量（Σ(变体或商品重量)×数量）；`threshold_free` 按折后小计复算。
5. 后台「运费分区」管理页（CRUD）；MCP 分区工具。

## Non-Goals

- 不做国家/省份级分区（当前地址仅城市/邮编/详细地址）。
- 不做承运商实时费率。

## Scope

- `migrations/047_shop_shipping.sql`：`shop_shipping_zones`。
- `app/Shop.php`：分区 CRUD、`cleanCities`、`resolveShippingZone`、`shippingCents`（重量/城市）、`checkout()`、`hydrate` 带 `weight_g`。
- `app/Controllers/Admin.php` + `views/pages/shop_shipping.php`、`shop_shipping_edit.php`、`shop_settings.php`、`views/_nav.php`。
- `public/index.php`：分区管理路由。
- `app/Controllers/Mcp.php`：分区 5 工具 + 设置按重量运费。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
