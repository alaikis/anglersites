# Design: shop-product-meta（S4 商品类型/标签/品牌）

## 数据模型

`shop_products` 新增：`product_type TEXT`（≤40）、`tags_json TEXT`（`[标签]`，≤20 个、每个 ≤40 字）、`vendor TEXT`（≤60）。

## 领域层（`app/Shop.php`）

- `cleanTags(mixed)`：接受数组或逗号分隔字符串，去重，最多 20 个，每个 ≤40 字。
- `tags(array $product)`：解码 `tags_json`。
- `create()` / `update()`：写入/更新 `product_type` / `tags_json` / `vendor`。
- `list(..., array $filters = [])`：支持 `tag`（大小写不敏感匹配标签）、`vendor`、`type`、`q`（名称/SKU/摘要包含）。

## 前台

- `productsListHtml(site, args)`：透传 `tag` / `vendor` / `type` / `q` 过滤；卡片显示「品牌 · 类型 · #标签」。
- `productDetailHtml`：标题下显示「品牌 · 类型 · #标签」。
- `/shop` 路由：读取 `tag`/`vendor`/`type`/`q` 查询参数并设置页面标题。
- 模板标签 `[[shop:products tag=... vendor=... type=... q=...]]` 参数直接透传。

## 后台

- 商品编辑页：品牌/厂商、商品类型、标签（逗号分隔）三个字段。
- 商品列表：商品单元格显示「品牌 · 类型 · #标签」；筛选表单支持分类/品牌/类型/标签/关键词。

## MCP

- `shop_product_create/update`：接受 `product_type`、`tags`（数组）、`vendor`。
- `shop_products_list`：支持 `tag` / `vendor` / `type` 过滤（与 `q` 共用 `Shop::list` 过滤器）。
- `shapeShopProduct` 与 `shop_products_list` 行返回 `product_type` / `tags` / `vendor`。

## 测试

- `shop_products_test`：元信息落库与标签去重、update、按 tag/vendor/type/q 过滤、列表/详情渲染、后台保存与字段渲染。
- `elementor_mcp_test`：MCP 创建带元信息、list 过滤、update 改元信息。
