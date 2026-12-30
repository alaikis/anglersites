# Design: shop-shipping-zones（S7 运费分区与按重量计费）

## 数据模型

`shop_shipping_zones`：`id / site_id / name / cities（逗号分隔，空=默认区）/ mode / flat_cents / per_item_cents / per_kg_cents / free_threshold_cents / sort_order / enabled / created_at / updated_at / deleted_at`。

## 领域层（`app/Shop.php`）

- `cleanCities()`：逗号（中英文）分隔、去空去重。
- `shippingZones()` / `shippingZone()` / `createShippingZone()` / `updateShippingZone()` / `toggleShippingZone()` / `deleteShippingZone()`。
- `resolveShippingZone($siteId, $city)`：按 `sort_order` 遍历启用分区；城市列表非空且与城市互相包含 → 命中；否则记录第一个城市列表为空的默认区；都不命中返回默认区或 null。
- `shippingCents($siteId, $itemsTotal, $itemCount, $weightGrams, $city)`：分区存在 → 按分区算；否则按站点全局设置（含 `weight` 模式）。
- `zoneShippingCents()`：
  - `free` → 0
  - `per_item` → 单件 × 件数
  - `weight` → `round(weightGrams/1000 × per_kg)`；重量 ≤ 0 → 固定运费
  - `threshold_free` → 门槛内固定运费，达标 0
  - 默认 `flat`
- `checkout()`：`weightGrams = Σ line.weight_g × qty`；`shipping = shippingCents(..., $city)`；`threshold_free` 用折后小计复算。

## 后台

- 「运费分区」列表 + 新建/编辑/启停/删除；金额输入元 → 分。
- 商城设置：运费策略新增「按重量」；新增「按重量运费（元/公斤）」。
- 导航商城组新增「运费」。

## MCP

- `shop_shipping_zones_list` / `shop_shipping_zone_create` / `shop_shipping_zone_update` / `shop_shipping_zone_toggle` / `shop_shipping_zone_delete`（金额单位分）。
- `shop_settings_get/set` 增 `shipping_weight_per_kg_cents` / `shipping_weight_per_kg_yuan`。

## 测试

- `shop_products_test`：全局按重量、分区按城市匹配 + 默认区回落、分区按重量、下单按分区+重量计运费、后台分区页与保存（元→分）。
- `elementor_mcp_test`：分区 5 工具 + 设置按重量运费。
