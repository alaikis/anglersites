# shop-product-i18n delta spec

## Requirements

### Requirement: 商品翻译存储
系统 SHALL 提供 `shop_product_translations`（site+product+locale，locale 小写唯一）保存 name/summary/meta_title/meta_description；基表 `shop_products` 为默认语言版；`Shop::saveTranslations` upsert（仅保留非空字段，全空则删行）。

#### Scenario: 保存与回读
- **WHEN** 给商品存 `en` 与 `ja` 翻译
- **THEN** `Shop::translations` 返回两语言 map

#### Scenario: 全空字段删行
- **WHEN** 某语言翻译全空
- **THEN** 该语言行被软删，不出现在 `translations`

### Requirement: 按语言展示（回退默认）
系统 SHALL 提供 `Shop::localizedProduct(siteId, product, locale)`：命中语言则覆盖 4 个可翻译字段并打 `display_locale`，未命中原样返回（回退默认语言）；前台 `/shop`/分类/详情页按访客语言（cookie `lang_pref` → Accept-Language → 站点默认，`?lang` 优先）渲染 name/summary/meta_*。

#### Scenario: 命中语言
- **WHEN** 商品有 `en` 翻译，访客语言 `en`
- **THEN** 详情/列表展示 `en` 版 name/summary/meta_title

#### Scenario: 无该语言回退
- **WHEN** 访客语言 `fr` 无翻译
- **THEN** 展示基表默认语言字段

### Requirement: 后台与 MCP 与 CSV
系统 SHALL 在后台商品编辑提供多语言区块（按站点已注册语言逐字段，`translations[<loc>][<field>]`）；MCP 商品工具接受/返回 `translations`；商品 CSV 导出/导入含 `translations`（JSON）列。

#### Scenario: MCP 出参
- **WHEN** 经 MCP 读商品
- **THEN** 出参含 `translations` map

#### Scenario: CSV 往返
- **WHEN** 导出再导入带 `translations` 列
- **THEN** 翻译被重新落库
