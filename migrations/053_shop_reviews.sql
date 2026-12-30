-- 053: 商城商品评价（评分 + 审核）
-- status: pending | approved | rejected；前台仅展示 approved。
CREATE TABLE IF NOT EXISTS shop_reviews (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  product_id TEXT NOT NULL,
  buyer_name TEXT NOT NULL DEFAULT '',
  rating     INTEGER NOT NULL DEFAULT 5,
  content    TEXT NOT NULL DEFAULT '',
  status     TEXT NOT NULL DEFAULT 'pending',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  deleted_at TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_reviews_product ON shop_reviews (site_id, product_id, status, created_at);
