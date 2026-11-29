-- 渔夫建站 · 初始 schema（SQLite / WAL）
-- 约定的三条硬规则：
--   1) 所有业务表带 site_id（多站点地基），查询一律带 site_id；
--   2) 时间统一 TEXT（ISO 8601 本地时区串，来自 Str::now()）；
--   3) 逻辑删除用 deleted_at，不物理删内容。

PRAGMA journal_mode = WAL;
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS users (
  id            TEXT PRIMARY KEY,
  email         TEXT NOT NULL,
  name          TEXT,
  password_hash TEXT NOT NULL,
  role          TEXT NOT NULL DEFAULT 'owner',
  status        TEXT NOT NULL DEFAULT 'active',
  created_at    TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_users_email ON users(lower(email));

CREATE TABLE IF NOT EXISTS sites (
  id                TEXT PRIMARY KEY,
  name              TEXT NOT NULL,
  slug              TEXT NOT NULL,
  owner_id          TEXT NOT NULL,
  status            TEXT NOT NULL DEFAULT 'active',
  locale            TEXT NOT NULL DEFAULT 'zh-CN',
  quota_media_bytes INTEGER NOT NULL DEFAULT 1073741824,
  created_at        TEXT NOT NULL,
  updated_at        TEXT NOT NULL,
  deleted_at        TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_sites_slug ON sites(slug) WHERE deleted_at IS NULL;

CREATE TABLE IF NOT EXISTS site_members (
  site_id   TEXT NOT NULL,
  user_id   TEXT NOT NULL,
  role      TEXT NOT NULL DEFAULT 'owner',
  created_at TEXT NOT NULL,
  PRIMARY KEY (site_id, user_id)
);

CREATE TABLE IF NOT EXISTS sessions (
  id         TEXT PRIMARY KEY,
  user_id    TEXT NOT NULL,
  token_hash TEXT NOT NULL,
  ip_hash    TEXT,
  ua_hash    TEXT,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_sessions_token ON sessions(token_hash);

CREATE TABLE IF NOT EXISTS api_tokens (
  id          TEXT PRIMARY KEY,
  user_id     TEXT NOT NULL,
  site_id     TEXT NOT NULL,
  name        TEXT NOT NULL,
  token_hash  TEXT NOT NULL,
  scopes_json TEXT NOT NULL,
  created_at  TEXT NOT NULL,
  expires_at  TEXT,
  last_used_at TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_tokens_hash ON api_tokens(token_hash);
CREATE INDEX IF NOT EXISTS ix_tokens_site ON api_tokens(site_id);

CREATE TABLE IF NOT EXISTS collections (
  id           TEXT PRIMARY KEY,
  site_id      TEXT NOT NULL,
  slug         TEXT NOT NULL,
  name         TEXT NOT NULL,
  kind         TEXT NOT NULL DEFAULT 'collection',
  url_pattern  TEXT,
  supports_json TEXT,
  draft        INTEGER NOT NULL DEFAULT 1,
  revisions    INTEGER NOT NULL DEFAULT 1,
  sort         INTEGER NOT NULL DEFAULT 0,
  created_at   TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_collections_slug ON collections(site_id, slug);

CREATE TABLE IF NOT EXISTS fields (
  id            TEXT PRIMARY KEY,
  collection_id TEXT NOT NULL,
  slug          TEXT NOT NULL,
  label         TEXT NOT NULL,
  type          TEXT NOT NULL,
  required      INTEGER NOT NULL DEFAULT 0,
  indexed       INTEGER NOT NULL DEFAULT 1,
  options_json  TEXT NOT NULL DEFAULT '{}',
  sort          INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_fields_slug ON fields(collection_id, slug);

CREATE TABLE IF NOT EXISTS entries (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  collection_id TEXT NOT NULL,
  slug          TEXT NOT NULL,
  status        TEXT NOT NULL DEFAULT 'draft',
  locale        TEXT,
  data_json     TEXT NOT NULL DEFAULT '{}',
  draft_json    TEXT,
  rev           INTEGER NOT NULL DEFAULT 0,
  published_at  TEXT,
  created_at    TEXT NOT NULL,
  updated_at    TEXT NOT NULL,
  deleted_at    TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_entries_slug ON entries(site_id, collection_id, slug) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_entries_list ON entries(site_id, collection_id, status, updated_at);
CREATE INDEX IF NOT EXISTS ix_entries_pub ON entries(site_id, collection_id, published_at);

CREATE TABLE IF NOT EXISTS entry_revisions (
  id         TEXT PRIMARY KEY,
  entry_id   TEXT NOT NULL,
  rev        INTEGER NOT NULL,
  status     TEXT NOT NULL,
  data_json  TEXT NOT NULL,
  actor_id   TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_rev_entry ON entry_revisions(entry_id, rev DESC);

CREATE TABLE IF NOT EXISTS media (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  key        TEXT NOT NULL,
  filename   TEXT NOT NULL,
  mime       TEXT NOT NULL,
  size       INTEGER NOT NULL,
  sha256     TEXT,
  width      INTEGER,
  height     INTEGER,
  status     TEXT NOT NULL DEFAULT 'pending',
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_media_site ON media(site_id, status, created_at DESC);
CREATE INDEX IF NOT EXISTS ix_media_sha ON media(site_id, sha256);

CREATE TABLE IF NOT EXISTS domains (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  hostname   TEXT NOT NULL,
  is_primary INTEGER NOT NULL DEFAULT 0,
  role       TEXT NOT NULL DEFAULT 'alias',
  cf_status  TEXT NOT NULL DEFAULT 'pending',
  ssl_status TEXT NOT NULL DEFAULT 'pending',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_domains_host ON domains(hostname);
CREATE UNIQUE INDEX IF NOT EXISTS ux_domains_primary ON domains(site_id) WHERE is_primary = 1;

CREATE TABLE IF NOT EXISTS settings (
  id         TEXT PRIMARY KEY,
  site_id    TEXT NOT NULL,
  key        TEXT NOT NULL,
  value_json TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_settings_key ON settings(site_id, key);

CREATE TABLE IF NOT EXISTS audit_logs (
  id          TEXT PRIMARY KEY,
  ts          TEXT NOT NULL,
  request_id  TEXT NOT NULL,
  actor_id    TEXT,
  site_id     TEXT,
  action      TEXT NOT NULL,
  target_type TEXT,
  target_id   TEXT,
  diff_json   TEXT,
  result      TEXT NOT NULL DEFAULT 'ok',
  ip_hash     TEXT
);
CREATE INDEX IF NOT EXISTS ix_audit_site ON audit_logs(site_id, ts DESC);

CREATE TABLE IF NOT EXISTS analytics_events (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  ts            TEXT NOT NULL,
  day           TEXT NOT NULL,
  path          TEXT NOT NULL,
  status        INTEGER NOT NULL DEFAULT 200,
  referrer_host TEXT,
  utm_source    TEXT,
  device        TEXT,
  os            TEXT,
  browser       TEXT,
  country       TEXT,
  region        TEXT,
  is_bot        INTEGER NOT NULL DEFAULT 0,
  session_hash  TEXT,
  duration_ms   INTEGER,
  request_id    TEXT
);
CREATE INDEX IF NOT EXISTS ix_events_site_day ON analytics_events(site_id, day, path);

CREATE TABLE IF NOT EXISTS analytics_daily (
  site_id      TEXT NOT NULL,
  day          TEXT NOT NULL,
  path         TEXT NOT NULL,
  pv           INTEGER NOT NULL DEFAULT 0,
  uv           INTEGER NOT NULL DEFAULT 0,
  sessions     INTEGER NOT NULL DEFAULT 0,
  avg_duration INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, day, path)
);

CREATE TABLE IF NOT EXISTS analytics_sessions (
  site_id      TEXT NOT NULL,
  day          TEXT NOT NULL,
  session_hash TEXT NOT NULL,
  PRIMARY KEY (site_id, day, session_hash)
);

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket       TEXT NOT NULL,
  window_start INTEGER NOT NULL,
  count        INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket, window_start)
);
