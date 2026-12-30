-- 044: 商城商品变体（选项定义 + 变体表 + 订单行变体快照）
-- shop_products.options_json：[{name, values[]}]，最多 3 个选项；无选项=普通商品。
-- shop_product_variants：变体行（选项值映射、标签、价格 -1=继承商品价、SKU、库存、重量、启用、排序）。
-- 幂等：Migrator::guardAlterColumns 对重复加列/建索引自动跳过。
ALTER TABLE shop_products ADD COLUMN options_json TEXT NOT NULL DEFAULT '[]';
CREATE TABLE IF NOT EXISTS shop_product_variants (
  id           TEXT PRIMARY KEY,
  site_id      TEXT NOT NULL,
  product_id   TEXT NOT NULL,
  options_json TEXT NOT NULL DEFAULT '{}',
  label        TEXT NOT NULL DEFAULT '',
  price_cents  INTEGER NOT NULL DEFAULT -1,
  sku          TEXT NOT NULL DEFAULT '',
  stock        INTEGER NOT NULL DEFAULT -1,
  weight_g     INTEGER NOT NULL DEFAULT 0,
  enabled      INTEGER NOT NULL DEFAULT 1,
  sort_order   INTEGER NOT NULL DEFAULT 0,
  created_at   TEXT NOT NULL,
  updated_at   TEXT NOT NULL,
  deleted_at   TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_variants_product ON shop_product_variants (site_id, product_id, sort_order);
ALTER TABLE shop_order_items ADD COLUMN variant_id TEXT NOT NULL DEFAULT '';
ALTER TABLE shop_order_items ADD COLUMN variant_label TEXT NOT NULL DEFAULT '';
