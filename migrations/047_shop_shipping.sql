-- 047: 商城运费分区（按城市匹配）+ 按重量计费
-- cities 为空 = 默认区（未匹配到具体城市时回落）；sort_order 小先匹配。
-- mode: free | flat | per_item | weight | threshold_free
CREATE TABLE IF NOT EXISTS shop_shipping_zones (
  id                   TEXT PRIMARY KEY,
  site_id              TEXT NOT NULL,
  name                 TEXT NOT NULL,
  cities               TEXT NOT NULL DEFAULT '',
  mode                 TEXT NOT NULL DEFAULT 'flat',
  flat_cents           INTEGER NOT NULL DEFAULT 0,
  per_item_cents       INTEGER NOT NULL DEFAULT 0,
  per_kg_cents         INTEGER NOT NULL DEFAULT 0,
  free_threshold_cents INTEGER NOT NULL DEFAULT 0,
  sort_order           INTEGER NOT NULL DEFAULT 0,
  enabled              INTEGER NOT NULL DEFAULT 1,
  created_at           TEXT NOT NULL,
  updated_at           TEXT NOT NULL,
  deleted_at           TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_shipping_zones_site ON shop_shipping_zones (site_id, enabled, sort_order);
