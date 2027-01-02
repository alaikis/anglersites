-- 064: 订阅（周期扣费 + 生命周期；复用支付网关 + 订单）
CREATE TABLE IF NOT EXISTS shop_subscriptions (
  id              TEXT PRIMARY KEY,
  site_id         TEXT NOT NULL,
  product_id      TEXT NOT NULL,
  customer_email  TEXT NOT NULL DEFAULT '',
  customer_name   TEXT NOT NULL DEFAULT '',
  amount_cents    INTEGER NOT NULL DEFAULT 0,
  currency        TEXT NOT NULL DEFAULT 'CNY',
  interval        TEXT NOT NULL DEFAULT 'month',
  status          TEXT NOT NULL DEFAULT 'active',
  current_period_end TEXT,
  next_charge_at  TEXT,
  created_at      TEXT NOT NULL,
  updated_at      TEXT NOT NULL,
  deleted_at      TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_subscriptions_site ON shop_subscriptions(site_id, status) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_shop_subscriptions_next ON shop_subscriptions(next_charge_at) WHERE status = 'active';
