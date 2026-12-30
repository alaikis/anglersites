-- 041: 商城订单结算（WooCommerce 式）— 订单 / 订单商品行 / 支付流水（预留）/ 订单号序列
-- 依赖 040_shop.sql。幂等可重复执行（ALTER 用 DO block 防重复加列）。

CREATE TABLE IF NOT EXISTS shop_orders (
  id               TEXT PRIMARY KEY,
  site_id          TEXT NOT NULL,
  order_no         TEXT NOT NULL,
  cart_id          TEXT,
  buyer_name       TEXT NOT NULL DEFAULT '',
  buyer_email      TEXT NOT NULL DEFAULT '',
  buyer_phone      TEXT NOT NULL DEFAULT '',
  ship_address     TEXT NOT NULL DEFAULT '',
  ship_city        TEXT NOT NULL DEFAULT '',
  ship_postcode    TEXT NOT NULL DEFAULT '',
  ship_note        TEXT NOT NULL DEFAULT '',
  coupon_code      TEXT NOT NULL DEFAULT '',
  items_total_cents INTEGER NOT NULL DEFAULT 0,
  discount_cents   INTEGER NOT NULL DEFAULT 0,
  shipping_cents   INTEGER NOT NULL DEFAULT 0,
  total_cents      INTEGER NOT NULL DEFAULT 0,
  status           TEXT NOT NULL DEFAULT 'pending',
  payment_json     TEXT NOT NULL DEFAULT '{}',
  tracking_no      TEXT NOT NULL DEFAULT '',
  created_at       TEXT NOT NULL,
  updated_at       TEXT NOT NULL,
  deleted_at       TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ix_shop_orders_no ON shop_orders (site_id, order_no, deleted_at);
CREATE INDEX IF NOT EXISTS ix_shop_orders_site ON shop_orders (site_id, status, created_at);
CREATE INDEX IF NOT EXISTS ix_shop_orders_cart ON shop_orders (cart_id);

CREATE TABLE IF NOT EXISTS shop_order_items (
  id               TEXT PRIMARY KEY,
  order_id         TEXT NOT NULL,
  site_id          TEXT NOT NULL,
  product_id       TEXT,
  product_name     TEXT NOT NULL,
  sku              TEXT NOT NULL DEFAULT '',
  unit_price_cents INTEGER NOT NULL DEFAULT 0,
  qty              INTEGER NOT NULL DEFAULT 1,
  line_total_cents INTEGER NOT NULL DEFAULT 0,
  attrs_json       TEXT NOT NULL DEFAULT '{}',
  created_at       TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_shop_order_items_order ON shop_order_items (order_id);

-- 在线支付网关预留流水（首期手动收款保持空表；gateway=manual）
CREATE TABLE IF NOT EXISTS shop_payments (
  id           TEXT PRIMARY KEY,
  site_id      TEXT NOT NULL,
  order_id     TEXT NOT NULL,
  gateway      TEXT NOT NULL DEFAULT 'manual',
  status       TEXT NOT NULL DEFAULT 'succeeded',
  ref          TEXT NOT NULL DEFAULT '',
  amount_cents INTEGER NOT NULL DEFAULT 0,
  payload_json TEXT NOT NULL DEFAULT '{}',
  created_at   TEXT NOT NULL,
  paid_at      TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_payments_order ON shop_payments (order_id);
CREATE INDEX IF NOT EXISTS ix_shop_payments_site ON shop_payments (site_id, gateway, status);

-- 订单号序列（SO + 自增）
CREATE TABLE IF NOT EXISTS shop_seq (
  site_id TEXT PRIMARY KEY,
  last_no INTEGER NOT NULL DEFAULT 0
);
