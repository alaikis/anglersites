# Design: shop-related（S16 相关推荐/交叉销售）

## 数据模型

`shop_products.related_ids`（JSON 数组，商品 id，去重，≤12）。

## 领域层（`app/Shop.php`）

- `cleanRelated(mixed)`：数组或逗号分隔 → 去重、截断 12。
- `relatedIds(array $product)`：解码 `related_ids`。
- `related($siteId, $product, $limit)`：先按手动 id 取（跳过自身/下架），再用同分类（`category_id`）补足；只取上架商品；返回最多 `$limit` 个。
- `relatedHtml(array $site, string $slug, array $args)`：渲染「相关推荐」卡片网格（商品名 + 起价 + 链接）。
- `create()` / `update()` 接受 `related`；`productDetailHtml` 在评价区块后追加相关推荐。

## 模板标签

- `[[shop:related product=slug list=4]]`（或裸 `[[shop:related <slug>]]`）→ `Shop::relatedHtml`。

## 后台 / MCP

- 商品编辑页「相关推荐 id」字段（逗号分隔，留空=自动同分类推荐）。
- MCP 商品工具接受/返回 `related`（id 数组）。

## 测试

- `shop_products_test`：手动推荐优先、同分类补足且不含自身、区块渲染、详情页含区块、模板标签。
