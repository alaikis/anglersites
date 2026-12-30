# Proposal: shop-related（S16 相关推荐/交叉销售）

## Problem

商品详情页没有「猜你喜欢/相关推荐」，无法做交叉销售；后台也没有维护推荐关系。

## Goals

1. `shop_products.related_ids`（JSON 数组）保存手动推荐的商品 id 列表（≤12）。
2. `Shop::related($siteId, $product, $limit)`：手动推荐优先（按 id 顺序、仅上架且非自身），不足时按同分类补足。
3. 前台商品详情页「相关推荐」区块；模板标签 `[[shop:related product=slug list=N]]`。
4. 后台商品编辑页可维护推荐 id 列表。
5. MCP 商品工具支持 `related` 字段并返回。

## Non-Goals

- 不做基于购买行为的个性化推荐。
- 不做推荐权重/算法（仅手动 + 同分类补足）。

## Scope

- `migrations/054_shop_related.sql`：`shop_products.related_ids`。
- `app/Shop.php`：`cleanRelated` / `relatedIds` / `related` / `relatedHtml`；create/update 接 `related`；`productDetailHtml` 渲染相关推荐。
- `app/TemplateTags.php`：`[[shop:related]]`。
- `app/Controllers/Admin.php` + `views/pages/shop_product_edit.php`：推荐 id 字段。
- `app/Controllers/Mcp.php`：schema + dispatch + 出参。
- 测试：`tests/shop_products_test.php`。
