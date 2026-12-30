# shop-coupon-ext delta spec

## Requirements

### Requirement: 免邮券
系统 SHALL 支持 `free_shipping` 券类型：结算时运费归零（运费为 0 时券不可用）。

#### Scenario: 免邮券免运费
- **WHEN** 使用 `free_shipping` 券结算且运费 800 分
- **THEN** 订单 `shipping_cents = 0`，`coupon_code` 为该券码

### Requirement: 券适用范围
系统 SHALL 支持 `applies_to`（all / product / category）+ `applies_ids`；折扣只按范围内商品小计计算。

#### Scenario: 按商品限定
- **WHEN** 券限定商品 A（10%），购物车含 A（1000 分）与 B（1000 分）
- **THEN** 折扣 = 100 分（仅 A 的 10%）

#### Scenario: 按分类限定
- **WHEN** 券限定分类 C（固定 500 分），购物车含 C 内商品与 C 外商品
- **THEN** 折扣 = min(500, C 内商品小计)

### Requirement: 每客户限次
系统 SHALL 支持 `per_customer_limit`：按 `buyer_email` 统计已用订单数（不含 cancelled），达到上限后券不可用。

#### Scenario: 限次一次
- **WHEN** 同一邮箱首次用该券下单
- **THEN** 成功
- **WHEN** 同一邮箱第二次用该券下单
- **THEN** 抛 `SHOP_COUPON_INVALID`

### Requirement: 自动折扣
系统 SHALL 支持 `auto=1` 的券：无需输入券码，结算时自动匹配最优（折扣或免邮价值最高者）；
`code` 为空时自动生成 `AUTO-` 内部码。

#### Scenario: 自动折扣生效
- **WHEN** 存在 5% 自动折扣且结算未输入券码
- **THEN** 订单 `discount_cents` 为 5% 小计，`coupon_code` 为自动券码

### Requirement: 后台与 MCP
系统 SHALL 在优惠券编辑页支持上述字段；MCP 优惠券工具接受并返回 `type=free_shipping`、`applies_to`、`applies_ids`、`per_customer_limit`、`auto`。

#### Scenario: MCP 创建免邮自动折扣
- **WHEN** MCP `shop_coupon_create` 传 `type=free_shipping`、`auto=true`、`applies_to=category`
- **THEN** 返回券 `type=free_shipping`、`auto=true`、`applies_to=category`、`code` 以 `AUTO-` 开头
