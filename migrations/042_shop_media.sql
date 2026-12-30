-- 042: 商城商品图片（media 关联 + alt + 排序；首张为主图）
-- images_json 为 JSON 数组 [{id, alt}]，数组顺序即展示顺序；id 为媒体库 id（/media/{id}）。
-- 幂等：Migrator::guardAlterColumns 对重复加列自动跳过。
ALTER TABLE shop_products ADD COLUMN images_json TEXT NOT NULL DEFAULT '[]';
