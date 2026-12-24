-- 39: 第三方扩展（插件）启停状态
-- 扩展代码在 extensions/<vendor>/<name>/，本表只存启用状态与最近一次加载错误。

CREATE TABLE IF NOT EXISTS plugins (
  id           TEXT PRIMARY KEY,          -- vendor/name
  version      TEXT NOT NULL DEFAULT '',
  enabled      INTEGER NOT NULL DEFAULT 0,
  error        TEXT,
  installed_at TEXT NOT NULL,
  updated_at   TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_plugins_enabled ON plugins(enabled);
