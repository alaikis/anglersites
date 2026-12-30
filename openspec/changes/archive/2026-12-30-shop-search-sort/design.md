# Design: shop-search-sort（S5 前台搜索/筛选/排序）

## 领域层（`app/Shop.php`）

- `list(..., array $filters)` 新增：
  - `min_price_cents` / `max_price_cents`：按 `effectivePriceCents()` 过滤。
  - `sort`：`price_asc` / `price_desc`（同价按 `sort_order`）、`newest`（`created_at` 倒序）、`name`（名称）。
- `effectivePriceCents(array $product)`：有选项时取启用变体的最低价（`price_cents=-1` 继承商品价），否则商品价。
- `productsListHtml()`：接受 `q` / `min`（元）/ `max`（元）/ `min_price_cents` / `max_price_cents` / `sort`；
  `controls=1` 时渲染 GET 表单（搜索框 + 最低/最高价 + 排序下拉），保留 category/tag/vendor/type 隐藏域。

## 前台

- `/shop` 路由读取 `q` / `min` / `max` / `sort` 并传 `controls=1`。
- 模板标签 `[[shop:products q=... sort=... min=... max=...]]` 参数直接透传。

## MCP

- `shop_products_list` 增加 `sort` / `min_price_cents` / `max_price_cents` 参数，内部走同一 `Shop::list()`。

## 测试

- `shop_products_test`：价格升序/降序、价格区间、控件渲染、按价格降序渲染、模板参数元→分区间。
- `elementor_mcp_test`：MCP 列表按价格区间 + 排序过滤。
