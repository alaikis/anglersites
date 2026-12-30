# Design: shop-categories（S2 商品分类/集合）

## 数据模型

`shop_categories`：`id / site_id / parent_id(空=顶级) / slug / name / description / sort_order / enabled / created_at / updated_at / deleted_at`；
唯一索引 `(site_id, slug, deleted_at)`。`shop_products.category_id`（空=未分类）。

## 领域层（`app/Shop.php`）

- `categories(siteId, onlyEnabled)` 平铺列表；`category(siteId, idOrSlug)`；`categoryBySlug(siteId, slug, enabledOnly)`。
- `categoryFlat(siteId, onlyEnabled)`：树展平（父子顺序 + `depth`；孤儿兜底 depth 0）。
- `categoryDescendants(siteId, id)`：自身 + 全部子孙 id（按分类过滤含子分类）。
- `cleanCategoryId(siteId, raw)`：空/不存在 → `''`；存在 → 规范化 id（接受 id 或 slug）。
- `createCategory / updateCategory / toggleCategory / deleteCategory`：
  - slug 由名称生成（`Str::slug`），冲突自动加序号；更新时 slug 冲突报 `SHOP_CATEGORY_SLUG_EXISTS`。
  - 父级校验：不存在/是自己/是子孙 → `SHOP_CATEGORY_PARENT_INVALID`。
  - 删除：子分类 `parent_id` 上移为被删节点的父级；该分类下商品 `category_id=''`。
- 商品：`create/update` 接受 `category_id`；`list(..., string $categoryId='')` 按分类（含子分类）过滤。

## 前台

- `productsListHtml(site, ['category' => slug|id])`：按分类过滤；卡片显示分类链接；空分类给提示。
- `categoryPageHtml(site, slug)`：分类名 + 描述 + 商品列表。
- `categoriesHtml(site)`：启用分类树展平导航。
- 路由：`/shop?category=slug`（标题取分类名）、`/shop/category/{slug}`。
- 模板标签：`[[shop:categories]]`、`[[shop:products category=slug]]`。

## 后台

- 路由：`/admin/s/{site}/shop/categories`（列表）、`/new`、`/{id}`（编辑）、`/{id}/toggle`、`/{id}/delete`。
- 视图：`shop_categories.php`、`shop_category_edit.php`（父级下拉按 depth 缩进）；`_nav.php` 商城组加「分类」。
- 商品列表：分类列 + `?category=` 筛选；商品编辑页：分类下拉。

## MCP

- 新增 5 个分类工具（read/write scope + `Audit::log`）；`shapeShopCategory` 出参。
- 商品工具：`shop_product_create/update` 接受 `category`（id/slug，空串=未分类）；`shapeShopProduct` 与 `shop_products_list` 返回 `category_id`。

## 测试

- `tests/shop_products_test.php`：分类树/深度/slug 冲突/商品归属/按分类过滤（含子分类）/列表与分类页与导航渲染/详情分类链接/启停/环检测/删除语义 + 后台 HTTP 分类 CRUD。
- `tests/elementor_mcp_test.php`：分类工具 5 项 + 商品 `category` 设置/清空。
