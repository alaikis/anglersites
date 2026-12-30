# Proposal: shop-search-sort（S5 前台搜索/筛选/排序）

## Problem

前台 `/shop` 只能按分类/标签/品牌/类型过滤，没有关键词搜索、价格区间与排序；商品多时无法快速找到目标商品。

## Goals

1. `Shop::list()` 支持 `sort`（default/newest/price_asc/price_desc/name）与价格区间 `min_price_cents`/`max_price_cents`。
2. `Shop::effectivePriceCents()`：变体商品取最低启用变体价（继承=商品价），用于价格过滤与排序。
3. 前台 `/shop` 支持 `?q=`（关键词）、`?min=`/`?max=`（元）、`?sort=`，列表页渲染搜索框 + 价格区间 + 排序下拉（GET 表单，无 JS）。
4. `[[shop:products q=... sort=... min=... max=...]]` 参数透传。
5. MCP `shop_products_list` 支持 `sort` / `min_price_cents` / `max_price_cents`。

## Non-Goals

- 不做搜索建议/自动补全（JS）。
- 不做相关性排序（FTS）。

## Scope

- `app/Shop.php`：`list()` 过滤与排序、`effectivePriceCents()`、`productsListHtml()` 控件渲染。
- `public/index.php`：`/shop` 查询参数。
- `app/TemplateTags.php`：文档条目。
- `app/Controllers/Mcp.php`：`shop_products_list` 过滤参数。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
