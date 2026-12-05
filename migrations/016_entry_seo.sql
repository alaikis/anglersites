-- 016: 条目级 SEO 覆盖（附加列，默认空=回退站点默认）
ALTER TABLE entries ADD COLUMN seo_json TEXT;
