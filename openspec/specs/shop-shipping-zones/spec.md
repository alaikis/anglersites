# shop-shipping-zones delta spec

## Requirements

### Requirement: 运费分区
系统 SHALL 维护 `shop_shipping_zones`：名称、城市列表（逗号分隔，空=默认区）、模式（free/flat/per_item/weight/threshold_free）、
固定/单件/每公斤运费、免邮门槛、排序、启用、软删。

#### Scenario: 按城市匹配
- **WHEN** 存在城市「浙江,上海」的分区与城市列表为空的默认区
- **THEN** 城市「浙江杭州」命中该分区；城市「北京」回落默认区

#### Scenario: 默认区回落
- **WHEN** 无任何城市分区命中
- **THEN** 使用城市列表为空的默认区；若也没有则回落站点全局运费设置

### Requirement: 按重量计费
系统 SHALL 支持 `weight` 模式：运费 = `round(订单总重量(克)/1000 × 每公斤运费)`；
订单总重量 = Σ（变体重量或商品重量）× 数量；无重量时回落固定运费。

#### Scenario: 全局按重量
- **WHEN** 站点模式为 `weight`、每公斤 10 元、订单重量 1500 克
- **THEN** 运费 15 元

#### Scenario: 分区按重量
- **WHEN** 城市命中按重量分区（每公斤 20 元）、订单重量 2500 克
- **THEN** 运费 50 元

### Requirement: 结算按分区计运费
系统 SHALL 在 `checkout()` 传入收件城市与订单总重量计算运费，并写入订单 `shipping_cents`；
`threshold_free` 模式按折后小计复算是否免邮。

#### Scenario: 下单按分区+重量
- **WHEN** 城市命中按重量分区（每公斤 20 元）、商品重 1500 克
- **THEN** 订单 `shipping_cents = 3000`

### Requirement: 后台运费分区管理
系统 SHALL 提供后台运费分区列表/新建/编辑/启停/删除（金额元→分）与设置页按重量运费配置。

#### Scenario: 后台保存分区
- **WHEN** 后台提交分区表单 `flat_yuan=4.5`
- **THEN** 分区 `flat_cents=450`

### Requirement: MCP 运费分区
系统 SHALL 提供 `shop_shipping_zones_list` / `shop_shipping_zone_create` / `shop_shipping_zone_update` /
`shop_shipping_zone_toggle` / `shop_shipping_zone_delete`，并在 `shop_settings_set` 支持 `shipping_weight_per_kg_yuan`。

#### Scenario: MCP 创建并更新分区
- **WHEN** MCP 创建分区并更新为按重量模式
- **THEN** 分区返回 `mode=weight` 与对应 `per_kg_cents`
