# Design: shop-multicurrency（S21 多币种/市场）

## 决策

### 存储（shop_settings，键值）
- `currency`：主币/基准币（已有，默认 CNY）。
- `market_currencies`：JSON 数组（市场外币，不含主币），例 `["EUR","CNY"]`。
- `fx_rates`：JSON 对象「基础币 → 各外币」汇率，例 `{"EUR":0.9,"CNY":7.1}`（1 主币 = 0.9 EUR）。
- 无新增迁移（`shop_settings` 已存在，键惰性 upsert）。

### 换算（展示层，不改下单）
- `Shop::marketCurrencies(siteId)`：主币 + 市场外币 + 已配汇率币种，去重。
- `Shop::fxRate(siteId, to)`：主币→to 汇率，未配/主币自身返回 1.0。
- `Shop::convertCents(siteId, cents, from, to)`：
  - 主币→外币：`cents × rate[to]`；
  - 外币→主币：`cents ÷ rate[from]`；
  - 非主币互转：from→主币→to；
  - 任一侧无汇率则原样返回（不换算），避免误算。
- 下单/库存仍以各商品自身币种落分，汇率仅用于展示、报表、CSV、MCP/REST 出参。

### 后台
- 商城设置页：主币（已有输入）+「市场货币」逗号输入 +「汇率」按市场外币逐行（`fx_<CODE>` 数字输入）。
- 保存走 `shopSettingsSave`，`market_currencies`/`fx_rates` 序列化入库。

### MCP / REST
- `shop_settings_get`/`set` 暴露 `market_currencies`（数组）与 `fx_rates`（对象）。
- 报表/CSV/订单已带 `currency` 列，本期无需改（主币即基准）。

## 非目标
- 不做多市场归属、不做实时汇率拉取、不做混币购物车逐行换算。
