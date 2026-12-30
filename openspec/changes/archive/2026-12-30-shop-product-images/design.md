# Design: shop-product-images（S1 商品图片与画廊）

## 数据模型

`shop_products.images_json TEXT NOT NULL DEFAULT '[]'`

```json
[{"id": "aBcD123456", "alt": "红色款正面"}, {"id": "eFgH789012", "alt": ""}]
```

- 数组顺序 = 展示顺序，首张为主图。
- `id` 为媒体库 id，前端一律走 `/media/{id}` 代理。
- 清洗规则（`Shop::cleanImages`）：接受 `[{id, alt}]` 或 `["id", ...]`；`id` 必须匹配
  `^[A-Za-z0-9]{6,40}$`；去重；alt 截断 200；最多 20 张。

## 领域层（`app/Shop.php`）

- `Shop::images(array $product): array` — 解码 `images_json` → `[['id','alt'], ...]`。
- `Shop::cleanImages(mixed $in): array` — 入参规整（create/update/后台/MCP 共用）。
- `create()`：写入 `images_json`。
- `update()`：传了 `images` 键才替换（未传保持原值）。
- `productsListHtml()`：卡片顶部渲染主图（`<img src="/media/{id}" loading="lazy">`，alt 缺省用商品名）。
- `productDetailHtml()`：主图 + 缩略图行（多图时）；无图不渲染该区块。

## 后台（`Admin` + `views/pages/shop_product_edit.php`）

- 表单 `enctype="multipart/form-data"`。
- 图片区块：每张现有图一行（缩略图 + 隐藏 `images[i][id]` + `images[i][alt]` + `images[i][sort]` + `images[i][remove]`）。
- 新增：`images_upload[]` 多文件上传（`Media::storeFromPath`）+ `images_add` 逗号分隔媒体 ID。
- 保存时：过滤 `remove` → 按 `sort` 升序 → 追加新增 → `Shop::cleanImages` 归一。

## MCP（`app/Controllers/Mcp.php`）

- `shop_product_create` / `shop_product_update` 的 `inputSchema` 增加 `images`（数组，元素 `{id, alt}` 或字符串）。
- `shapeShopProduct()` 增加 `images`（`Shop::images`）；`shop_products_list` 每行同样带 `images`。

## 测试

- `tests/shop_products_test.php`：create 带图 → 读回；update 替换；非法 id 过滤/去重；
  列表页 HTML 含主图 `<img src="/media/...">`；详情页含画廊 + alt；无图商品不渲染 img。
- `tests/elementor_mcp_test.php`：MCP create 带 images → get 返回；update 改 images。
