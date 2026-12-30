# Proposal: shop-seo（S14 商品 SEO）

## Problem

商品详情页无 meta 标题/描述、canonical、结构化数据，搜索快照质量差。

## Goals

1. `shop_products.meta_title` / `meta_description`（空则回退商品标题/摘要）。
2. `Shop::productMeta` / `metaHeadHtml` 生成 meta + canonical + JSON-LD Product。
3. `PublicSiteShell::page` 注入 head（新增 `$headHtml` 参数）。
4. 前台 `/shop`、分类页、商品详情页渲染 SEO head。
5. 后台商品编辑「SEO 标题/描述」字段；MCP 商品工具支持 `meta_title`/`meta_description`。

## Non-Goals

- 不改 sitemap/robots。
- 不做批量 SEO 改写。

## Scope

- `migrations/052_shop_seo.sql`：`meta_title`/`meta_description`。
- `app/Shop.php`：`productMeta` / `metaHeadHtml`；create/update 接字段；详情 HTML 用 meta。
- `app/PublicSiteShell.php`：`page()` 增 `$headHtml`。
- `public/index.php`：`/shop`/分类/详情页传 SEO head。
- `app/Controllers/Admin.php` + `views/pages/shop_product_edit.php`：SEO 字段。
- `app/Controllers/Mcp.php`：schema + 出参。
- 测试：`tests/shop_products_test.php`。
