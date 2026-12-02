-- 002：可视化模板（站点主题）与模板文件
-- 模板保存 token（颜色/字号/圆角/布局）与自定义 CSS，站点通过 settings.template.active 选择生效模板。

CREATE TABLE IF NOT EXISTS templates (
  id TEXT PRIMARY KEY,
  site_id TEXT NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
  key TEXT NOT NULL,
  name TEXT NOT NULL,
  tokens_json TEXT NOT NULL DEFAULT '{}',
  css TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_templates_site_key ON templates(site_id, key);
CREATE INDEX IF NOT EXISTS idx_templates_site ON templates(site_id);
