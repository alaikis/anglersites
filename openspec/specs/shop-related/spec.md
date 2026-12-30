# shop-related delta spec

## Requirements

### Requirement: 商品推荐关系
系统 SHALL 在 `shop_products.related_ids` 保存手动推荐的商品 id 列表（去重，≤12）。
`Shop::related()` 优先返回手动推荐（仅上架且不含自身），不足时按同分类补足。

#### Scenario: 手动推荐优先
- **WHEN** 商品 A 手动推荐 C，且 A、C 同分类
- **THEN** `related(A)` 首项为 C

#### Scenario: 同分类补足
- **WHEN** 手动推荐数量不足 `limit`
- **THEN** 用同分类其他上架商品补足，且不含自身

### Requirement: 相关推荐展示
系统 SHALL 在商品详情页渲染「相关推荐」区块（商品名/起价/链接），并提供模板标签 `[[shop:related product=slug list=N]]`。

#### Scenario: 详情页区块
- **WHEN** 商品存在相关推荐
- **THEN** 详情页含 `shop-related` 区块与推荐商品

#### Scenario: 模板标签
- **WHEN** 模板使用 `[[shop:related product=<slug>]]`
- **THEN** 渲染相关推荐区块

### Requirement: 后台与 MCP
系统 SHALL 在后台商品编辑页维护推荐 id 列表；MCP 商品工具接受并返回 `related`。

#### Scenario: MCP 读取推荐
- **WHEN** 通过 MCP 创建商品并设 `related`
- **THEN** 返回的 `related` 为对应 id 列表
