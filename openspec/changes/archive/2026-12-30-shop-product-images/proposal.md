# Proposal: shop-product-images（S1 商品图片与画廊）

## Problem

商城商品模型（`migrations/040_shop.sql`）没有图片字段：后台无法上传/选择商品图，
前台 `/shop` 卡片与 `/shop/{slug}` 详情页只能纯文本展示，无法像 Shopify 那样用主图
和画廊驱动转化。媒体库（`media` 表 + `/media/{id}` 出口 + `Media::storeFromPath`）
已就绪，但商品未接入。

## Goals

1. 商品可配置 0..N 张图片（首张为主图），每张可带 alt 文本、可排序、可删除。
2. 后台商品编辑页支持：上传新图（复用媒体库）、填写媒体库 ID 添加、设主图（排序）、alt、删除。
3. 前台：`/shop` 列表卡片显示主图缩略图；`/shop/{slug}` 详情页显示主图画廊 + 缩略图。
4. MCP：`shop_product_create` / `shop_product_update` 支持 `images`；读取类工具返回 `images`。

## Non-Goals

- 不做变体级图片（变体见清单 S3）、不做图片裁剪/CDN 变换、不做图片水印。
- 不修改媒体库本身；只引用已有 media id（`/media/{id}` 代理）。

## Scope

- `migrations/042_shop_media.sql`：`shop_products.images_json`（JSON 数组 `[{id, alt}]`，数组序即展示序）。
- `app/Shop.php`：`images()` / `cleanImages()` / `create()` / `update()` 支持 images；前台两处渲染。
- `app/Controllers/Admin.php`：`shopProductInput()` 处理图片（现有行 + 上传 + 媒体 ID 添加），编辑页传 `images`。
- `views/pages/shop_product_edit.php`：图片区块（缩略图/alt/排序/删除/上传/媒体 ID）。
- `app/Controllers/Mcp.php`：schema + dispatch + `shapeShopProduct` 补 images。
- `tests/shop_products_test.php`、`tests/elementor_mcp_test.php`：新增断言。

## Risks

- 图片 id 不校验存在性（与全站媒体引用一致，格式 `[A-Za-z0-9]{6,40}`），前端坏链风险低。
- 迁移幂等由 `Migrator::guardAlterColumns` 保证（重复加列自动跳过）。
