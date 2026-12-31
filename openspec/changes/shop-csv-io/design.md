# Design: shop-csv-io（S19 批量导入导出 CSV）

## 决策

### CSV 字段（`PRODUCT_CSV_COLUMNS`，16 列）
`slug, name, summary, price_yuan, currency, sku, stock, category, product_type, tags, vendor, low_stock_threshold, allow_backorder, meta_title, meta_description, enabled`

- 价格用**元**（`price_cents/100` 导出、`yuanToCents` 导入），与后台表单一致。
- `category` 存分类 **slug**（导入时按 slug 映射回 `category_id`，缺失则置空），而非内部 id，便于人工填写。
- `tags` 逗号分隔字符串；`enabled`/`allow_backorder` 为 `1`/`0`。
- 图片/变体矩阵不在 CSV（复杂嵌套），仅字段级导入；`options`/`variants` 走后台表单维护。

### 导入匹配策略（`importProductsCsv`）
1. 首行若为表头（`slug`/`name`/`price_yuan`/`sku`）自动跳过。
2. 匹配键优先级：**slug 精确** → **sku（非空且站点唯一）** → **新建**。
   - `Shop::create` 会 `strtoupper` sku，故匹配索引键统一大写。
   - 命中 → `Shop::update`（update 不接受 `slug`，剥离后传入）；未命中 → `Shop::create`。
3. `name` 为空 → 跳过该行并记 err。
4. 返回 `{created, updated, skipped, errors[{row,message}]}`；错误取 `HttpError` message，不中断后续行。
5. 每次 create/update 后回写本地 `bySlug`/`bySku` 索引，支持同文件内重复行去重。

### 上传守卫
- `$_FILES['csv']`，`error===UPLOAD_ERR_OK`，≤5MB；读 `tmp_name` 去 BOM，按行 `str_getcsv`，`alignCsvRow` 把记录对齐到固定 16 列（缺列补空、多余忽略）。
- `Auth::assertCsrf()` 保护（POST）；PRG 回 `/shop/products`，flash 带「新增 X，更新 Y，跳过 Z」+ 首条错误。

### 路由顺序（关键坑）
- `/shop/products/{id}` 是 `{id}` 通配，会吞掉 `export.csv`/`template.csv`/`import` 字面段。
- 因此把 4 条字面路由**注册在 `{id}` 之前**（`public/index.php` 261 行前），`/shop/orders/export.csv` 同理置于订单字面段。
- CSV 下载走 `Res::header` + `fputcsv` + `exit`（UTF-8 BOM `\uFEFF`），不用 `Res::html`。

## 非目标
- 不导入图片/媒体、变体矩阵、选项。
- 不做跨站/全租户导出。
