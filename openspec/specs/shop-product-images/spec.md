# shop-product-images delta spec

## Requirements

### Requirement: 商品可配置多张图片（首张为主图）
系统 SHALL 在 `shop_products.images_json` 保存商品图片列表（JSON 数组 `[{id, alt}]`，数组顺序即展示顺序，首张为主图）；
`id` 必须是媒体库 id（`^[A-Za-z0-9]{6,40}$`）；去重；`alt` 截断 200 字；最多 20 张；非法 id 静默丢弃。

#### Scenario: 新建商品带图
- **WHEN** 调用 `Shop::create` 传入 `images`
- **THEN** `Shop::images($product)` 按传入顺序返回 `[{id, alt}]`
- **AND** 首张为主图

#### Scenario: 更新商品替换图片
- **WHEN** 调用 `Shop::update` 传入 `images`
- **THEN** 整个图片列表被替换
- **AND** 非法 id 被丢弃、重复 id 只保留首条
- **AND** 未传 `images` 时原图片保持不变

### Requirement: 前台渲染商品图片
系统 SHALL 在 `/shop` 列表卡片渲染主图缩略图，在 `/shop/{slug}` 详情页渲染主图 + 缩略图行（多图时）；
无图商品不渲染任何 `<img>`；图片地址一律走 `/media/{id}` 代理。

#### Scenario: 列表卡片主图
- **WHEN** 商品有图片且上架
- **THEN** `Shop::productsListHtml` 输出 `src="/media/{首图id}"`

#### Scenario: 详情页画廊
- **WHEN** 商品有 2 张及以上图片
- **THEN** `Shop::productDetailHtml` 输出 `shop-gallery` 区块，含主图与缩略图
- **AND** 无图商品输出不含 `<img`

### Requirement: 后台商品图片管理
系统 SHALL 在后台商品编辑页提供图片区块：现有图可改 alt、改排序、删除；可填媒体库 ID（逗号分隔）添加；可上传新图（`Media::storeFromPath` 落媒体库）。
保存时按排序值升序、过滤被删行、追加新增图，最终经 `Shop::cleanImages` 归一。

#### Scenario: 按媒体 ID 添加
- **WHEN** 后台提交 `images_add=id1, id2` 并保存
- **THEN** 商品图片列表追加这两张

#### Scenario: 上传新图
- **WHEN** 后台以 multipart 提交 `images_upload[]`
- **THEN** 图片落入媒体库（`media.status=ready`）并追加到商品图片列表

#### Scenario: 删除与排序
- **WHEN** 某行带 `images[i][remove]=1` 提交
- **THEN** 该图从列表移除
- **WHEN** 多行带不同 `images[i][sort]`
- **THEN** 保存后按 `sort` 升序排列

### Requirement: MCP 支持商品图片
系统 SHALL 在 `shop_product_create` / `shop_product_update` 接受 `images`（媒体 id 字符串或 `{id, alt}` 对象数组），
并在 `shop_product_get`、`shop_products_list` 返回 `images`。

#### Scenario: MCP 设置与读取
- **WHEN** MCP 调用 `shop_product_update` 传 `images`
- **THEN** `shop_product_get` 与 `shop_products_list` 返回相同的 `images`
