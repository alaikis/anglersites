# Proposal: shop-variants（S3 商品变体）

## Problem

商品只有单一价格/库存/SKU，`attrs_json` 只是展示用键值；无法像 Shopify 那样用选项
（颜色/尺码）生成变体矩阵并让每个变体有独立价格、SKU、库存、重量，也无法按变体加购与扣库存。

## Goals

1. 选项定义（`shop_products.options_json`，≤3 项）与变体表（`shop_product_variants`）。
2. 变体矩阵（选项笛卡尔积）：每变体价格（-1=继承商品价）、SKU、库存（-1=不限）、重量、启用。
3. 购物车行带 `variant_id`：加购/改量/删除按商品+变体定位；按变体价计价、按变体库存校验。
4. 下单原子扣变体库存；取消订单回补变体库存；订单行快照 `variant_id` + `variant_label`。
5. 前台：详情页按选项渲染下拉（无 JS）；列表/详情价格显示「起价」；购物车/订单页显示变体标签。
6. 后台：商品编辑页「选项 + 变体矩阵」区块（价格元→分，留空=继承）。
7. MCP：`shop_product_create/update` 支持 `options` / `variants`；`shop_product_get` 返回。

## Non-Goals

- 不做变体级图片、变体级分类、库存多地点。
- 不做选项组合的实时联动（JS 层）。

## Scope

- `migrations/044_shop_variants.sql`：`shop_products.options_json` + `shop_product_variants` + 订单行 `variant_id`/`variant_label`。
- `app/Shop.php`：`cleanOptions/options/variantLabel/optionSig/variants/variant/variantByOptions/variantMatrix/saveVariants/priceFromLabel`；商品 create/update 接 options/variants；购物车/结算/取消/渲染接变体。
- `app/Controllers/Admin.php` + `views/pages/shop_product_edit.php`：选项 + 变体矩阵。
- `public/index.php`：加购/改量透传 `option` / `variant_id`。
- `app/Controllers/Mcp.php`：商品工具 `options`/`variants`。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
