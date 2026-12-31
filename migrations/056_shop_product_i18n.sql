-- 商品多语言翻译（独立于基表；基表 name/summary/meta_* 为默认语言版）
CREATE TABLE IF NOT EXISTS shop_product_translations (
  id           TEXT PRIMARY KEY,
  site_id      TEXT NOT NULL,
  product_id   TEXT NOT NULL,
  locale       TEXT NOT NULL,
  name         TEXT NOT NULL DEFAULT '',
  summary      TEXT NOT NULL DEFAULT '',
  meta_title   TEXT NOT NULL DEFAULT '',
  meta_description TEXT NOT NULL DEFAULT '',
  created_at   TEXT NOT NULL,
  updated_at   TEXT NOT NULL,
  deleted_at   TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_shop_product_translations ON shop_product_translations(site_id, product_id, lower(locale)) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_shop_product_translations_product ON shop_product_translations(product_id) WHERE deleted_at IS NULL;
