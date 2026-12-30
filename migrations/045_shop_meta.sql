-- 045: 商城商品元信息（类型 / 标签 / 品牌）
-- product_type：商品类型（如 数码/服饰）；tags_json：[标签]；vendor：品牌/厂商。
-- 幂等：Migrator::guardAlterColumns 对重复加列自动跳过。
ALTER TABLE shop_products ADD COLUMN product_type TEXT NOT NULL DEFAULT '';
ALTER TABLE shop_products ADD COLUMN tags_json TEXT NOT NULL DEFAULT '[]';
ALTER TABLE shop_products ADD COLUMN vendor TEXT NOT NULL DEFAULT '';
