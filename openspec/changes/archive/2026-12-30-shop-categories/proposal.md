# Proposal: shop-categories（S2 商品分类/集合）

## Problem

商品模型没有分类：`/shop` 无法按分类过滤，后台无分类管理，前台无分类页与分类导航，
商品列表只能按 `sort_order` 平铺。Shopify 的集合/分类是店铺导航与筛选的基础。

## Goals

1. 分类树（`shop_categories`）：父子关系、slug 唯一、排序、启用/停用、软删；删分类时子分类上移父级、该分类下商品归未分类。
2. 商品单归属一个分类（`shop_products.category_id`，可空）；可按分类 id 或 slug 设置。
3. 后台：分类列表/新建/编辑/启停/删除；商品编辑页选分类；商品列表按分类筛选。
4. 前台：`/shop?category=slug` 过滤、`/shop/category/{slug}` 分类页、`[[shop:categories]]` 分类导航、`[[shop:products category=slug]]`。
5. MCP：`shop_categories_list` / `shop_category_create` / `shop_category_update` / `shop_category_toggle` / `shop_category_delete`；商品工具支持 `category`。

## Non-Goals

- 不做多对多集合（collections）与自动集合规则（后续 P1）。
- 不做分类图片/图标。

## Scope

- `migrations/043_shop_categories.sql`：`shop_categories` 表 + `shop_products.category_id`。
- `app/Shop.php`：分类 CRUD / `categoryFlat` / `categoryDescendants` / `cleanCategoryId` / `categoriesHtml` / `categoryPageHtml`；商品 `create/update/list` 接分类。
- `app/Controllers/Admin.php` + `views/pages/shop_categories.php`、`shop_category_edit.php`、`shop_products.php`、`shop_product_edit.php`、`views/_nav.php`。
- `public/index.php`：分类管理路由 + 前台分类页/过滤。
- `app/TemplateTags.php`：`[[shop:categories]]`、`[[shop:products category=...]]`。
- `app/Controllers/Mcp.php`：分类工具 + 商品 `category`。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
