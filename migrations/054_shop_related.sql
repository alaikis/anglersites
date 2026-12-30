-- 054: 商品相关推荐（手动推荐 id 列表，JSON 数组）
ALTER TABLE shop_products ADD COLUMN related_ids TEXT NOT NULL DEFAULT '[]';
