# shop-product-meta delta spec

## Requirements

### Requirement: 商品元信息字段
系统 SHALL 在 `shop_products` 保存 `product_type`、`tags_json`（标签数组）、`vendor`。
`Shop::cleanTags` 接受数组或逗号分隔字符串，去重，最多 20 个，每个 ≤40 字。

#### Scenario: 创建商品带元信息
- **WHEN** `Shop::create` 传入 `product_type`、`tags`、`vendor`
- **THEN** 商品行保存对应值，`Shop::tags()` 返回去重后的标签

#### Scenario: 更新元信息
- **WHEN** `Shop::update` 传入 `tags` / `vendor` / `product_type`
- **THEN** 对应字段被更新，未传字段保持不变

### Requirement: 按元信息过滤商品
系统 SHALL 支持按 `tag`、`vendor`、`type`、`q` 过滤商品（大小写不敏感；`q` 匹配名称/SKU/摘要）。

#### Scenario: 按标签过滤
- **WHEN** `Shop::list($siteId, false, false, '', ['tag' => '清仓'])`
- **THEN** 只返回带该标签的商品

#### Scenario: 组合过滤
- **WHEN** 同时传 `vendor` 与 `type`
- **THEN** 两个条件同时满足才返回

### Requirement: 前台元信息展示与过滤
系统 SHALL 在 `/shop` 支持 `?tag=&vendor=&type=&q=` 过滤，在列表卡片与详情页显示「品牌 · 类型 · #标签」，
并允许模板标签 `[[shop:products tag=... vendor=... type=... q=...]]` 透传。

#### Scenario: 前台按标签过滤
- **WHEN** 访问 `/shop?tag=清仓`
- **THEN** 只渲染带该标签的商品

### Requirement: 后台元信息管理
系统 SHALL 在商品编辑页提供品牌/类型/标签字段，在商品列表显示并支持筛选。

#### Scenario: 后台保存元信息
- **WHEN** 后台提交 `product_type` / `vendor` / `tags`
- **THEN** 商品元信息持久化

### Requirement: MCP 元信息
系统 SHALL 在商品工具接受/返回 `product_type` / `tags` / `vendor`，`shop_products_list` 支持 `tag`/`vendor`/`type` 过滤。

#### Scenario: MCP 过滤
- **WHEN** `shop_products_list` 传 `tag`/`vendor`/`type`
- **THEN** 返回匹配商品
