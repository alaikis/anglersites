-- 048: 商城退款记录 + 订单累计已退金额
-- shop_order_refunds：每次退款一条（金额/原因/是否回补库存/操作人）；shop_orders.refunded_cents 累计已退。
-- 幂等：Migrator::guardAlterColumns 对重复加列/建索引自动跳过。
CREATE TABLE IF NOT EXISTS shop_order_refunds (
  id           TEXT PRIMARY KEY,
  site_id      TEXT NOT NULL,
  order_id     TEXT NOT NULL,
  order_no     TEXT NOT NULL DEFAULT '',
  amount_cents INTEGER NOT NULL DEFAULT 0,
  reason       TEXT NOT NULL DEFAULT '',
  restock      INTEGER NOT NULL DEFAULT 0,
  created_by   TEXT NOT NULL DEFAULT '',
  created_at   TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_shop_order_refunds_order ON shop_order_refunds (site_id, order_id, created_at);
ALTER TABLE shop_orders ADD COLUMN refunded_cents INTEGER NOT NULL DEFAULT 0;
