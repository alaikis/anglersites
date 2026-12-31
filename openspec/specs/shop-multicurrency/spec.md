# shop-multicurrency delta spec

## Requirements

### Requirement: 市场货币
系统 SHALL 在 `shop_settings` 存 `market_currencies`（市场外币 JSON 数组，不含主币）与主币 `currency`；`Shop::marketCurrencies(siteId)` 返回 主币 + 市场外币 + 已配汇率币种（去重）。

#### Scenario: 市场货币列表
- **WHEN** 主币 USD，`market_currencies=["EUR","CNY"]`
- **THEN** `marketCurrencies` 含 USD/EUR/CNY

### Requirement: 汇率换算（展示层）
系统 SHALL 提供 `Shop::fxRate(siteId, to)`（主币→to 汇率，未配/主币自身返回 1.0）与 `Shop::convertCents(siteId, cents, from, to)`（主币基准换算；任一侧无汇率则原样返回）；换算仅用于展示/报表，不改下单与库存。

#### Scenario: 主币→外币
- **WHEN** `fx_rates={"EUR":0.9}`，主币 USD
- **THEN** `convertCents(10000, USD, EUR) = 9000`

#### Scenario: 外币→主币
- **WHEN** 同上
- **THEN** `convertCents(10000, EUR, USD) = 11111`

#### Scenario: 无汇率不换算
- **WHEN** 未配 JPY 汇率
- **THEN** `convertCents(10000, JPY, USD) = 10000`

### Requirement: 后台与 MCP 配置
系统 SHALL 在后台商城设置提供「市场货币」+「汇率」输入并持久化 `market_currencies`/`fx_rates`；MCP `shop_settings_get`/`set` 暴露/更新二者。

#### Scenario: 设置保存
- **WHEN** 保存 `market_currencies=EUR,CNY` + `fx_EUR=0.85`
- **THEN** `Shop::settings` 的 `market_currencies=["EUR","CNY"]`、`fx_rates["EUR"]=0.85`

### Requirement: 展示按主币
系统 SHALL 在销售报表/CSV/前台价格展示使用站点主币（`shop_settings.currency`）为基准；`salesReport` 返回 `currency` 即主币。

#### Scenario: 报表币种
- **WHEN** 主币 USD
- **THEN** `salesReport` 的 `currency` 为 `USD`
