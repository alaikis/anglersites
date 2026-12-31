# Design: shop-product-i18n（S22 商品多语言翻译）

## 决策

### 存储（迁移 056）
- 独立表 `shop_product_translations`（site+product+lower(locale) 唯一）：name/summary/meta_title/meta_description。
- **基表 `shop_products` 即默认语言版**（与 entries/media 的「默认版 = NULL/基表」约定一致）；翻译行按 locale 小写存储。
- 不翻译 body_html / 图片 alt / 选项 / 变体 / slug（URL 不变）。

### 领域（`Shop`）
- `translations(siteId, productId)`：locale → 字段 map。
- `saveTranslations(siteId, productId, [locale=>fields])`：upsert；仅保留非空字段；全空则软删该行。
- `localizedProduct(siteId, product, locale)`：命中则覆盖 4 个可翻译字段 + 打 `display_locale`，未命中原样返回（回退默认语言）。
- `visitorLocale(siteId, site)`：cookie `lang_pref` → Accept-Language 首标签 → 站点默认（`Sites::defaultTag`）。
- `create`/`update` 接 `translations` 入参 → `saveTranslations`。
- `priceFromLabel`：价格「起」按 `display_locale` 本地化（未指定语言保留「起」；非 CJK 用 "from"）。

### 前台（`public/index.php` `/shop*`）
- `/shop`、`/shop/category/{slug}`、`/shop/{slug}` 解析访客语言（`?lang` 优先），传入 `productsListHtml/categoryPageHtml/productDetailHtml` 的 `locale`；详情页 title/meta 用 `localizedProduct`。

### 后台（`shop_product_edit` + `shopProductInput`）
- 按 `Sites::languages` 渲染「多语言翻译」区块（每语言 name/summary/meta_title/meta_description），`collectTranslations` 收 `translations[<loc>][<field>]`。

### MCP / CSV
- `shop_product_create`/`update` schema + dispatch 接 `translations`；`shapeShopProduct` 出 `translations`。
- `PRODUCT_CSV_COLUMNS` 增 `translations`（JSON 列）；导出写 JSON、导入 `parseTranslationsCsv` 解析。

## 非目标
- 不自动机翻；不翻译 body_html/图片 alt/变体/选项；不改 slug。
