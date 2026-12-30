# shop-search-sort delta spec

## Requirements

### Requirement: 商品排序
系统 SHALL 支持按 `default` / `newest` / `price_asc` / `price_desc` / `name` 排序商品。
价格排序基于 `effectivePriceCents()`（变体商品取最低启用变体价，继承=商品价）。

#### Scenario: 价格升序
- **WHEN** `Shop::list($siteId, false, true, '', ['sort' => 'price_asc'])`
- **THEN** 结果按有效价升序（同价按 `sort_order`）

#### Scenario: 价格降序
- **WHEN** `sort=price_desc`
- **THEN** 结果按有效价降序

### Requirement: 价格区间过滤
系统 SHALL 支持 `min_price_cents` / `max_price_cents` 过滤商品（按有效价）。

#### Scenario: 区间过滤
- **WHEN** `min_price_cents=500` 且 `max_price_cents=1000`
- **THEN** 只返回有效价在区间内的商品

### Requirement: 前台搜索与排序控件
系统 SHALL 在 `/shop` 提供 GET 表单：关键词 `q`、最低/最高价 `min`/`max`（元）、排序 `sort`；
并保留 category/tag/vendor/type 过滤条件。模板标签 `[[shop:products q=... sort=... min=... max=...]]` 同样生效。

#### Scenario: 前台渲染控件
- **WHEN** `/shop` 页面渲染（`controls=1`）
- **THEN** 输出含 `name="q"`、`name="min"`、`name="max"`、`name="sort"` 的表单

#### Scenario: 模板参数价格区间（元）
- **WHEN** `[[shop:products min=5 max=10]]`
- **THEN** 仅返回有效价 5~10 元的商品

### Requirement: MCP 搜索排序
系统 SHALL 在 `shop_products_list` 支持 `sort` / `min_price_cents` / `max_price_cents`。

#### Scenario: MCP 区间过滤
- **WHEN** `shop_products_list` 传 `min_price_cents` 与 `max_price_cents`
- **THEN** 返回区间内商品
