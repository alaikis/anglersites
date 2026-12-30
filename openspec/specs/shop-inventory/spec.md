# shop-inventory delta spec

## Requirements

### Requirement: 低库存预警
系统 SHALL 在 `shop_products` 保存 `low_stock_threshold`（0=不预警），
`Shop::lowStockProducts()` 返回阈值内且库存非负的商品；后台商品列表标记低库存并在页头显示预警计数。

#### Scenario: 识别低库存
- **WHEN** 商品库存 2、阈值 5
- **THEN** 该商品出现在 `lowStockProducts()` 中

### Requirement: 库存调整与流水
系统 SHALL 提供 `Shop::adjustStock()` 调整商品或变体库存并写 `shop_inventory_logs`；`delta=0` 抛 `SHOP_STOCK_DELTA_INVALID`。

#### Scenario: 调整库存
- **WHEN** `adjustStock($siteId, $productId, 10, '采购入库', 'admin@x')`
- **THEN** 库存 +10，写入一条流水（含原因与操作人）

#### Scenario: 变动量为 0
- **WHEN** `delta=0`
- **THEN** 抛 `SHOP_STOCK_DELTA_INVALID`

### Requirement: 缺货下单（backorder）
系统 SHALL 在商品 `allow_backorder=1` 时跳过库存不足拦截，允许下单并把库存扣为负数。

#### Scenario: 缺货可订
- **WHEN** 商品库存 0、allow_backorder=1，下单 3 件
- **THEN** 订单创建成功，库存变为 -3

### Requirement: MCP 库存
系统 SHALL 提供 `shop_inventory_adjust` 工具，商品工具接受/返回 `low_stock_threshold` 与 `allow_backorder`。

#### Scenario: MCP 调整库存
- **WHEN** MCP `shop_inventory_adjust` 传 `product_id` 与 `delta`
- **THEN** 返回 `stock_after` 与 `target`
