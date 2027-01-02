-- 063: 捆绑销售（主商品 + 子商品组合，组合价 + 成套校验）
CREATE TABLE IF NOT EXISTS shop_bundles (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  main_product_id TEXT NOT NULL,
  child_product_ids TEXT NOT NULL DEFAULT '[]',
  bundle_price_cents INTEGER NOT NULL DEFAULT 0,
  discount_cents   INTEGER NOT NULL DEFAULT 0,
  name          TEXT NOT NULL DEFAULT '',
  enabled       INTEGER NOT NULL DEFAULT 1,
  created_at    TEXT NOT NULL,
  updated_at    TEXT NOT NULL,
  deleted_at    TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_bundles_site ON shop_bundles(site_id) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_shop_bundles_main ON shop_bundles(site_id, main_product_id) WHERE deleted_at IS NULL;
