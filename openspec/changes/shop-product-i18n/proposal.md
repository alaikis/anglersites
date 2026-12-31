# Proposal: shop-product-i18n（S22 商品多语言翻译）

## Problem

站点 i18n 框架已存在（entries/media 有 locale 版本），但商品（`shop_products`）未接多语言：name/summary/meta_* 单语言。

## Goals

1. 翻译表 `shop_product_translations`（site+product+locale → name/summary/meta_title/meta_description），基表为默认语言版。
2. 前台按访客语言展示：请求语言 → 默认语言回退（`Shop::localizedProduct` / `applyTranslation`）。
3. 后台商品编辑多语言区块（按站点已注册语言逐字段填）。
4. MCP 商品工具接受/返回 `translations`；CSV 导出/导入加翻译列。

## Non-Goals

- 不翻译 body_html / 图片 alt / 选项 / 变体（仅 name/summary/meta_title/meta_description）。
- 不做自动机翻（人工录入）。
- 不改 slug（slug 仍单语言，URL 不变）。

## Scope

- `migrations/056_shop_product_i18n.sql`：`shop_product_translations`。
- `app/Shop.php`：`translations`/`saveTranslations`/`localizedProduct`/`applyTranslation`；`create`/`update` 接 `translations`；`productMeta` 用本地化字段；`priceFromLabel` 本地化「起」。
- `public/index.php`：`/shop`/`/shop/category`/`/shop/{slug}` 解析访客语言并传入 `Shop::*Html`。
- `app/Controllers/Admin.php` + `views/pages/shop_product_edit.php`：多语言编辑区块。
- `app/Controllers/Mcp.php`：`translations` 进 schema/patch/shape。
- `Shop::exportProductsCsv`/`importProductsCsv`/`PRODUCT_CSV_COLUMNS`：翻译列。
- 测试：`tests/shop_products_test.php`（翻译 CRUD + 按语言回退 + MCP + CSV）。
