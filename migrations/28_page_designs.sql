CREATE TABLE IF NOT EXISTS page_designs (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  slug          TEXT NOT NULL,
  name          TEXT NOT NULL DEFAULT '',
  blocks_json   TEXT NOT NULL DEFAULT '{}',
  settings_json TEXT NOT NULL DEFAULT '{}',
  status        TEXT NOT NULL DEFAULT 'draft',
  _rev          INTEGER NOT NULL DEFAULT 1,
  created_at    TEXT NOT NULL,
  updated_at    TEXT NOT NULL,
  deleted_at    TEXT
);

CREATE INDEX IF NOT EXISTS ix_page_designs_site ON page_designs(site_id);
CREATE UNIQUE INDEX IF NOT EXISTS ux_page_designs_slug ON page_designs(site_id, slug) WHERE deleted_at IS NULL;
