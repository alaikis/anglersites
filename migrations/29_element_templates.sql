-- 29_element_templates.sql：Elementor 编辑器体系（模板库/主题模板 + 通用修订快照）
-- 仅新增表与索引，不改现有 entries / page_designs / templates 表与数据。
-- 全部使用 IF NOT EXISTS，迁移器记录版本，重复执行幂等。

CREATE TABLE IF NOT EXISTS element_templates (
  id              TEXT PRIMARY KEY,
  site_id         TEXT NOT NULL,
  kind            TEXT NOT NULL DEFAULT 'library',
  type            TEXT NOT NULL,
  name            TEXT NOT NULL DEFAULT '',
  doc_json        TEXT NOT NULL DEFAULT '{}',
  settings_json   TEXT NOT NULL DEFAULT '{}',
  conditions_json TEXT NOT NULL DEFAULT '{}',
  status          TEXT NOT NULL DEFAULT 'draft',
  priority        INTEGER NOT NULL DEFAULT 100,
  _rev            INTEGER NOT NULL DEFAULT 1,
  created_at      TEXT NOT NULL,
  updated_at      TEXT NOT NULL,
  deleted_at      TEXT
);

CREATE INDEX IF NOT EXISTS ix_element_templates_site ON element_templates(site_id, kind, type, status);
CREATE INDEX IF NOT EXISTS ix_element_templates_updated ON element_templates(site_id, updated_at);

CREATE TABLE IF NOT EXISTS element_revisions (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  target_type   TEXT NOT NULL,
  target_id     TEXT NOT NULL,
  rev           INTEGER NOT NULL,
  label         TEXT NOT NULL DEFAULT '',
  doc_json      TEXT NOT NULL DEFAULT '{}',
  settings_json TEXT NOT NULL DEFAULT '{}',
  created_at    TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS ix_element_revisions_target ON element_revisions(site_id, target_type, target_id, rev);
