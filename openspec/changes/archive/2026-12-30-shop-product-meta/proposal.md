# Proposal: shop-product-meta（S4 商品类型/标签/品牌）

## Problem

商品缺少类型（product_type）、标签（tags）与品牌/厂商（vendor）字段：前台无法按这些维度过滤，
后台无法维护，MCP 也无法读写。Shopify 的 product type / tags / vendor 是商品组织与筛选的基础。

## Goals

1. `shop_products` 增 `product_type` / `tags_json` / `vendor`（迁移 `045_shop_meta.sql`）。
2. `Shop::cleanTags()` / `tags()`；`create/update` 支持三字段。
3. `Shop::list()` 支持 `tag` / `vendor` / `type` / `q` 过滤（PHP 层，大小写不敏感）。
4. 前台：`/shop?tag=&vendor=&type=&q=` 过滤、列表卡片与详情页显示品牌/类型/标签、模板标签参数透传。
5. 后台：商品编辑类型/品牌/标签字段；商品列表显示并支持筛选。
6. MCP：商品工具支持 `product_type` / `tags` / `vendor`，`shop_products_list` 支持 `tag`/`vendor`/`type` 过滤。

## Non-Goals

- 不做标签管理页/品牌表（纯文本字段）。
- 不做标签云聚合统计。

## Scope

- `migrations/045_shop_meta.sql`。
- `app/Shop.php`：清洗/读取/过滤/渲染。
- `public/index.php`：`/shop` 查询参数透传。
- `app/Controllers/Admin.php` + `views/pages/shop_products.php`、`shop_product_edit.php`。
- `app/TemplateTags.php`：文档条目。
- `app/Controllers/Mcp.php`：schema + dispatch + 出参。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
