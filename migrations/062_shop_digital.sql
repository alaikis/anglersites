-- 062: 数字商品（产品标记 + 可下载文件 + 订单行交付状态 + 限时下载链接）
ALTER TABLE shop_products ADD COLUMN digital TEXT NOT NULL DEFAULT '0';
ALTER TABLE shop_products ADD COLUMN digital_media_id TEXT NOT NULL DEFAULT '';
ALTER TABLE shop_products ADD COLUMN download_limit INTEGER NOT NULL DEFAULT 5;
ALTER TABLE shop_order_items ADD COLUMN delivered_at TEXT;
ALTER TABLE shop_order_items ADD COLUMN download_token TEXT NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS shop_download_logs (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  order_item_id TEXT NOT NULL,
  email      TEXT NOT NULL DEFAULT '',
  ip_hash    TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_shop_download_logs_item ON shop_download_logs(order_item_id);
