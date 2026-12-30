-- 052: 商品 SEO（meta 标题 / 描述）
ALTER TABLE shop_products ADD COLUMN meta_title TEXT NOT NULL DEFAULT '';
ALTER TABLE shop_products ADD COLUMN meta_description TEXT NOT NULL DEFAULT '';
