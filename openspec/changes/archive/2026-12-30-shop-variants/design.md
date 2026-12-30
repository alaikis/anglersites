# Design: shop-variants（S3 商品变体）

## 数据模型

- `shop_products.options_json`：`[{name, values[]}]`，≤3 个选项，每选项 ≤10 个值。
- `shop_product_variants`：`id / site_id / product_id / options_json({选项:值}) / label / price_cents(-1=继承) / sku / stock(-1=不限) / weight_g / enabled / sort_order / created_at / updated_at / deleted_at`。
- `shop_order_items.variant_id` + `variant_label`（订单快照）。

## 领域层（`app/Shop.php`）

- `cleanOptions()` / `options()`：选项定义清洗与读取。
- `variantLabel()`：按选项定义顺序拼「红 / S」；`optionSig()`：选项签名用于匹配。
- `variants()` / `variant()` / `variantByOptions()`：读取与按选项解析（仅启用变体）。
- `variantMatrix()`：笛卡尔积生成矩阵并合并已存变体（按签名匹配）。
- `saveVariants()`：按 id upsert；未提交的旧变体软删；只接受选项定义内的键且需覆盖全部选项。
- `priceFromLabel()`：最低变体价（继承按商品价）→「¥x 起」。
- 商品 `create/update` 接受 `options` / `variants`。

## 购物车 / 结算

- 车项 `{product_id, variant_id, qty}`；`add/setQty/remove` 按商品+变体定位。
- `hydrate`：变体不存在/停用 → 剔除该行；单价 = 变体价 ≥0 ? 变体价 : 商品价；行带 `variant_label`。
- `checkout`：变体行 `UPDATE shop_product_variants SET stock = stock - ? ... WHERE (stock = -1 OR stock >= ?)` 原子扣减；订单行写 `variant_id`/`variant_label`。
- `setOrderStatus('cancelled')`：变体行回补变体库存，普通行回补商品库存。

## 前台

- `productDetailHtml`：有选项且有启用变体 → 渲染 `option[选项名]` 下拉；价格用「起价」。
- `cartAdd`：传 `option` 时 `variantByOptions` 解析，解析失败回商品页；无变体的商品走原逻辑。
- `cartHtml`：行显示变体标签，改量表单带隐藏 `variant_id`。
- `orderPlacedHtml`：行显示「商品（变体）× 数量」。

## 后台

- 商品编辑页新增「选项 / 变体」区块：3 个选项槽（名称 + 逗号分隔值）；保存后 GET 渲染矩阵（每行：变体标签、价格元（留空=继承）、SKU、库存、重量、启用、删除）。
- `shopProductInput` 解析 `options[i][name|values]` 与 `variants[i][...]`（价格元→分，空=-1）。

## MCP

- `shop_product_create` / `shop_product_update` 接受 `options` / `variants`。
- `shapeShopProduct` 返回 `options` + `variants`（含 label/price_cents/sku/stock/weight_g/enabled）。

## 测试

- `shop_products_test`：选项落库、矩阵笛卡尔积、变体保存/解析/未启用过滤/起价、详情选项下拉、加购按变体价、同变体合并、改量、购物车标签、下单扣变体库存、订单行快照、取消回补、后台选项/矩阵保存与渲染。
- `elementor_mcp_test`：MCP 带 options/variants 创建、读取、替换。
