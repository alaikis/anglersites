# Proposal: shop-reviews（S15 商品评价与评分）

## Problem

商品无评分/评价，买家无法参考口碑；后台无评价管理。

## Goals

1. `shop_reviews` 表（订单行关联、评分、内容、状态：待审/通过/拒绝）。
2. `Shop::reviewStats`（均分/条数）、`reviews`、`addReview`、`setReviewStatus`、`deleteReview`、`submitReview`、`reviewSectionHtml`。
3. 前台详情页评分区块 + 已通过评价列表 + 提交表单（默认待审核）；`POST /shop/review`。
4. 后台「评价」管理页（列表/状态筛选/通过/拒绝/删除）+ 导航入口。
5. MCP 评价 5 工具。

## Non-Goals

- 不做举报/申诉流程。
- 不做图片评价（仅文字）。

## Scope

- `migrations/053_shop_reviews.sql`：`shop_reviews`。
- `app/Shop.php`：评价领域方法。
- `public/index.php`：`POST /shop/review` 路由；详情页渲染评价区块。
- `app/Controllers/Admin.php` + `views/pages/shop_reviews.php` + `views/_nav.php`：管理页 + 导航。
- `app/Controllers/Mcp.php`：评价工具 schema + dispatch + 出参。
- 测试：`tests/shop_products_test.php`、`tests/elementor_mcp_test.php`。
