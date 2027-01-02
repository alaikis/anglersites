-- 061: 礼品卡（储值抵扣；site 隔离，码唯一，余额分）
CREATE TABLE IF NOT EXISTS shop_gift_cards (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  code          TEXT NOT NULL,
  balance_cents INTEGER NOT NULL DEFAULT 0,
  initial_cents INTEGER NOT NULL DEFAULT 0,
  status        TEXT NOT NULL DEFAULT 'active',
  issued_by     TEXT NOT NULL DEFAULT '',
  owner_email   TEXT NOT NULL DEFAULT '',
  notes         TEXT NOT NULL DEFAULT '',
  expires_at    TEXT,
  created_at    TEXT NOT NULL,
  updated_at    TEXT NOT NULL,
  deleted_at    TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_shop_gift_cards_site_code ON shop_gift_cards(site_id, upper(code)) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_shop_gift_cards_site ON shop_gift_cards(site_id) WHERE deleted_at IS NULL;

-- 订单落礼品卡码（0 或 1 张）
ALTER TABLE shop_orders ADD COLUMN gift_card_code TEXT NOT NULL DEFAULT '';
