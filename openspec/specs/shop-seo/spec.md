# shop-seo delta spec

## Requirements

### Requirement: 商品 SEO 元数据
系统 SHALL 在 `shop_products.meta_title`/`meta_description` 保存 SEO 文案（空则回退标题/摘要）。

#### Scenario: 回退
- **WHEN** 商品未填 `meta_title`
- **THEN** `productMeta` 返回标题作为 meta 标题

### Requirement: SEO Head 输出
系统 SHALL 在商品详情/`/shop`/分类页输出 meta、canonical 与 JSON-LD Product（`Shop::metaHeadHtml`）。

#### Scenario: 详情页 JSON-LD
- **WHEN** 访问商品详情页
- **THEN** head 含 `application/ld+json` 的 Product 与 canonical

### Requirement: 后台与 MCP
系统 SHALL 在后台商品编辑页维护 SEO 字段；MCP 商品工具接受并返回 `meta_title`/`meta_description`。

#### Scenario: MCP 设置
- **WHEN** 通过 MCP 创建商品并设 `meta_title`
- **THEN** 返回的 `meta_title` 为所填值
