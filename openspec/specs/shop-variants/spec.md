# shop-variants delta spec

## Requirements

### Requirement: 商品选项定义
系统 SHALL 在 `shop_products.options_json` 保存选项定义 `[{name, values[]}]`（≤3 个选项，每选项 ≤10 个值，去重）。

#### Scenario: 保存选项定义
- **WHEN** `Shop::create` / `Shop::update` 传入 `options`
- **THEN** `Shop::options($product)` 返回清洗后的选项定义

### Requirement: 变体矩阵
系统 SHALL 维护 `shop_product_variants`：每变体有选项值映射、标签、价格（-1=继承商品价）、SKU、库存（-1=不限）、重量、启用、排序。
`variantMatrix()` 按选项定义笛卡尔积生成矩阵并合并已存变体（按选项签名匹配）。

#### Scenario: 矩阵笛卡尔积
- **WHEN** 选项为 颜色[红,蓝] × 尺码[S,M]
- **THEN** 矩阵为 4 行，标签依次为「红 / S」「红 / M」「蓝 / S」「蓝 / M」

#### Scenario: 保存变体
- **WHEN** `Shop::saveVariants` 提交若干变体
- **THEN** 按 id upsert；未出现在提交列表中的旧变体软删
- **AND** 仅接受选项定义内的键，且需覆盖全部选项

#### Scenario: 按选项解析
- **WHEN** `Shop::variantByOptions` 传入选项值映射
- **THEN** 返回匹配的启用变体；未启用或不存在返回 null

### Requirement: 变体计价与库存
系统 SHALL 在加购时按变体价（或继承商品价）计价，并按变体库存校验与扣减；取消订单时回补变体库存；订单行快照变体。

#### Scenario: 加购变体
- **WHEN** `Shop::add($siteId, $productId, $qty, $variantId)`
- **THEN** 购物车行单价为变体价，带 `variant_label`
- **AND** 同一商品不同变体为独立行

#### Scenario: 下单扣变体库存
- **WHEN** 含变体行的购物车结算
- **THEN** 变体库存按数量扣减（原子校验防超卖）
- **AND** 订单行写入 `variant_id` 与 `variant_label`

#### Scenario: 取消订单回补
- **WHEN** 变体订单被取消
- **THEN** 变体库存回补

### Requirement: 前台变体展示
系统 SHALL 在商品详情页按选项渲染下拉（无 JS）、列表与详情显示「起价」、购物车与订单页显示变体标签。

#### Scenario: 详情页选项下拉
- **WHEN** 商品有选项且存在启用变体
- **THEN** 详情页输出 `option[选项名]` 下拉与加购表单

### Requirement: 后台变体矩阵
系统 SHALL 在商品编辑页提供选项槽与变体矩阵（价格元→分、留空=继承、SKU/库存/重量/启用/删除）。

#### Scenario: 后台保存矩阵
- **WHEN** 后台提交 `options` 与 `variants`
- **THEN** 选项与变体持久化，价格元转换为分，留空为 -1

### Requirement: MCP 变体
系统 SHALL 在 `shop_product_create/update` 接受 `options`/`variants`，`shop_product_get` 返回 `options`/`variants`。

#### Scenario: MCP 创建变体商品
- **WHEN** MCP `shop_product_create` 传 `options` 与 `variants`
- **THEN** 返回商品的 `options` 与 `variants` 列表
