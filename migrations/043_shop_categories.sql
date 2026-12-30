-- 043: 商城商品分类（树形）+ 商品归属（单分类）
-- shop_categories：站点内分类树（parent_id 为空=顶级）；shop_products.category_id 归属分类（空=未分类）。
-- 幂等：Migrator::guardAlterColumns 对重复加列/建索引自动跳过。
CREATE TABLE IF NOT EXISTS shop_categories (
  id          TEXT PRIMARY KEY,
  site_id     TEXT NOT NULL,
  parent_id   TEXT NOT NULL DEFAULT '',
  slug        TEXT NOT NULL,
  name        TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  sort_order  INTEGER NOT NULL DEFAULT 0,
  enabled     INTEGER NOT NULL DEFAULT 1,
  created_at  TEXT NOT NULL,
  updated_at  TEXT NOT NULL,
  deleted_at  TEXT
);
CREATE INDEX IF NOT EXISTS ix_shop_categories_site ON shop_categories (site_id, enabled, sort_order);
CREATE UNIQUE INDEX IF NOT EXISTS ix_shop_categories_site_slug ON shop_categories (site_id, slug, deleted_at);
ALTER TABLE shop_products ADD COLUMN category_id TEXT NOT NULL DEFAULT '';
