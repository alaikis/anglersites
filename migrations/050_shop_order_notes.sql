-- 050: 商城订单备注 / 时间线
CREATE TABLE IF NOT EXISTS shop_order_notes (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  order_id   TEXT NOT NULL,
  order_no   TEXT NOT NULL DEFAULT '',
  note       TEXT NOT NULL DEFAULT '',
  created_by TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_shop_order_notes_order ON shop_order_notes (site_id, order_id, created_at);
