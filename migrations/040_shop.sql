-- 040: 商城（WooCommerce 式）— 商品目录 / 购物车 / 优惠券 / 站点商城设置
-- 订单结算在 041_shop_orders.sql。幂等可重复执行。

CREATE TABLE IF NOT EXISTS shop_products (
  id           TEXT PRIMARY KEY,
  site_id      TEXT NOT NULL,
  slug         TEXT NOT NULL,
  name         TEXT NOT NULL,
  summary      TEXT NOT NULL DEFAULT '',
  body_html    TEXT NOT NULL DEFAULT '',
  price_cents  INTEGER NOT NULL DEFAULT 0,
  currency     TEXT NOT NULL DEFAULT 'CNY',
  sku          TEXT NOT NULL DEFAULT '',
  stock        INTEGER NOT NULL DEFAULT -1,
  weight_g     INTEGER NOT NULL DEFAULT 0,
  attrs_json   TEXT NOT NULL DEFAULT '{}',
  enabled      INTEGER NOT NULL DEFAULT 1,
  sort_order   INTEGER NOT NULL DEFAULT 0,
  created_at   TEXT NOT NULL,
  updated_at   TEXT NOT NULL,
  deleted_at   TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_products_site ON shop_products (site_id, enabled, sort_order, created_at);

CREATE TABLE IF NOT EXISTS shop_carts (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  items_json TEXT NOT NULL DEFAULT '[]',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  deleted_at TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_carts_site ON shop_carts (site_id, updated_at);

CREATE TABLE IF NOT EXISTS shop_coupons (
  id              TEXT PRIMARY KEY,
  site_id         TEXT NOT NULL,
  code            TEXT NOT NULL,
  type            TEXT NOT NULL DEFAULT 'fixed',
  value           INTEGER NOT NULL DEFAULT 0,
  min_total_cents INTEGER NOT NULL DEFAULT 0,
  max_uses        INTEGER NOT NULL DEFAULT 0,
  used_count      INTEGER NOT NULL DEFAULT 0,
  starts_at       TEXT,
  ends_at         TEXT,
  enabled         INTEGER NOT NULL DEFAULT 1,
  created_at      TEXT NOT NULL,
  updated_at      TEXT NOT NULL,
  deleted_at      TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ix_shop_coupons_site_code ON shop_coupons (site_id, code, deleted_at);

CREATE TABLE IF NOT EXISTS shop_settings (
  site_id    TEXT NOT NULL,
  key        TEXT NOT NULL,
  value      TEXT NOT NULL DEFAULT '',
  updated_at TEXT NOT NULL,
  PRIMARY KEY (site_id, key)
);
