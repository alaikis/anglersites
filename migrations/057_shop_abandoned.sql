-- 弃单挽回：购物车补买家邮箱 + 挽回状态追踪
ALTER TABLE shop_carts ADD COLUMN buyer_email TEXT NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS shop_cart_reminders (
  id           TEXT PRIMARY KEY,
  site_id      TEXT NOT NULL,
  cart_id      TEXT NOT NULL,
  status       TEXT NOT NULL DEFAULT 'new',
  reminded_at  TEXT,
  converted_at TEXT,
  ignored_at   TEXT,
  created_at   TEXT NOT NULL,
  updated_at   TEXT NOT NULL,
  deleted_at   TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_shop_cart_reminders_cart ON shop_cart_reminders(site_id, cart_id) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_shop_cart_reminders_site ON shop_cart_reminders(site_id, status);
