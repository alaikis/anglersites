-- 051: 商城库存增强（低库存阈值 / 缺货下单 / 库存调整流水）
-- low_stock_threshold：0=不预警；allow_backorder=1 允许缺货下单（库存可为负）。
ALTER TABLE shop_products ADD COLUMN low_stock_threshold INTEGER NOT NULL DEFAULT 0;
ALTER TABLE shop_products ADD COLUMN allow_backorder INTEGER NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS shop_inventory_logs (
  id          TEXT PRIMARY KEY,
  site_id     TEXT NOT NULL,
  product_id  TEXT NOT NULL,
  variant_id  TEXT NOT NULL DEFAULT '',
  delta       INTEGER NOT NULL DEFAULT 0,
  stock_after INTEGER NOT NULL DEFAULT 0,
  reason      TEXT NOT NULL DEFAULT '',
  created_by  TEXT NOT NULL DEFAULT '',
  created_at  TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_shop_inventory_logs_product ON shop_inventory_logs (site_id, product_id, created_at);
