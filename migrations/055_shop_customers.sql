-- 客户账户（前台购物客户，区别于平台后台 users）
CREATE TABLE IF NOT EXISTS shop_customers (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  email         TEXT NOT NULL,
  name          TEXT NOT NULL DEFAULT '',
  phone         TEXT NOT NULL DEFAULT '',
  password_hash TEXT NOT NULL,
  status        TEXT NOT NULL DEFAULT 'active',
  created_at    TEXT NOT NULL,
  updated_at    TEXT NOT NULL,
  deleted_at    TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_shop_customers_site_email ON shop_customers(site_id, lower(email)) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_shop_customers_site ON shop_customers(site_id);

-- 客户会话（独立于平台 ac_session）
CREATE TABLE IF NOT EXISTS shop_customer_sessions (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  customer_id TEXT NOT NULL,
  token_hash TEXT NOT NULL,
  ip_hash    TEXT NOT NULL DEFAULT '',
  ua_hash    TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_shop_cust_sess_token ON shop_customer_sessions(token_hash);
CREATE INDEX IF NOT EXISTS ix_shop_cust_sess_site ON shop_customer_sessions(site_id, customer_id);

-- 地址簿
CREATE TABLE IF NOT EXISTS shop_addresses (
  id           TEXT PRIMARY KEY,
  site_id      TEXT NOT NULL,
  customer_id  TEXT NOT NULL,
  recipient    TEXT NOT NULL DEFAULT '',
  phone        TEXT NOT NULL DEFAULT '',
  address      TEXT NOT NULL DEFAULT '',
  city         TEXT NOT NULL DEFAULT '',
  postcode     TEXT NOT NULL DEFAULT '',
  note         TEXT NOT NULL DEFAULT '',
  is_default   INTEGER NOT NULL DEFAULT 0,
  created_at   TEXT NOT NULL,
  updated_at   TEXT NOT NULL,
  deleted_at   TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_addresses_site_cust ON shop_addresses(site_id, customer_id) WHERE deleted_at IS NULL;
