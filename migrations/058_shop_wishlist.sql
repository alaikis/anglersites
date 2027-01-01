-- 心愿单（site + 客户(customer_id) 或 游客(buyer_email) + 商品，去重）
CREATE TABLE IF NOT EXISTS shop_wishlist (
  id             TEXT PRIMARY KEY,
  site_id        TEXT NOT NULL,
  customer_id    TEXT NOT NULL DEFAULT '',
  buyer_email    TEXT NOT NULL DEFAULT '',
  product_id     TEXT NOT NULL,
  price_cents    INTEGER NOT NULL DEFAULT 0,
  added_price_cents INTEGER NOT NULL DEFAULT 0,
  status         TEXT NOT NULL DEFAULT 'new',
  reminded_at    TEXT,
  converted_at   TEXT,
  created_at     TEXT NOT NULL,
  updated_at     TEXT NOT NULL,
  deleted_at     TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_shop_wishlist_key ON shop_wishlist(site_id, customer_id, buyer_email, product_id) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_shop_wishlist_site_product ON shop_wishlist(site_id, product_id) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_shop_wishlist_owner ON shop_wishlist(site_id, customer_id, buyer_email) WHERE deleted_at IS NULL;
