-- 017: 站点维度 markdown 报告（日报/文档）
CREATE TABLE IF NOT EXISTS reports (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  title      TEXT NOT NULL DEFAULT '',
  slug       TEXT NOT NULL,
  content_md TEXT NOT NULL,
  size       INTEGER NOT NULL DEFAULT 0,
  sha256     TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_reports_site_slug ON reports(site_id, slug);
CREATE INDEX IF NOT EXISTS ix_reports_site ON reports(site_id, created_at DESC);
