-- 018_languages.sql：多语言一等公民
-- 幂等：可重复执行。启用既有的 entries.locale（001_init.sql:102）作为「条目语言版本」维度。

-- 站点语言注册表
CREATE TABLE IF NOT EXISTS languages (
  id          TEXT PRIMARY KEY,
  site_id     TEXT NOT NULL,
  tag         TEXT NOT NULL,
  label       TEXT,
  is_default  INTEGER NOT NULL DEFAULT 0,
  created_at  TEXT NOT NULL,
  updated_at  TEXT NOT NULL,
  deleted_at  TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_languages_tag ON languages(site_id, tag) WHERE deleted_at IS NULL;
-- 每个站点至多一个默认语言（部分唯一索引）
CREATE UNIQUE INDEX IF NOT EXISTS ux_languages_default ON languages(site_id) WHERE is_default = 1 AND deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_languages_site ON languages(site_id, tag) WHERE deleted_at IS NULL;

-- 条目按语言多版本：同 (site, collection, slug) 下各 locale 唯一。
-- 001 的 ux_entries_slug 是 (site,collection,slug) 非语言维度；多语言下必须放开为按 locale 维度。
DROP INDEX IF EXISTS ux_entries_slug;
CREATE UNIQUE INDEX IF NOT EXISTS ux_entries_locale
  ON entries(site_id, collection_id, slug, COALESCE(locale, ''))
  WHERE deleted_at IS NULL;
