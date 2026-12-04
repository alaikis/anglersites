-- 015: 后台访问控制（登录地区 / IP / 时段准入规则 + 一次性解锁码）
-- 说明：站点级隔离；规则只服务后台登录准入，与访客分身条件、机器判定字段无任何交集。

CREATE TABLE IF NOT EXISTS auth_rules (
    id TEXT PRIMARY KEY,
    site_id TEXT NOT NULL,
    scope TEXT NOT NULL DEFAULT 'site',
    user_id TEXT NULL,
    effect TEXT NOT NULL DEFAULT 'allow',
    country TEXT NULL,
    region TEXT NULL,
    city TEXT NULL,
    ip_cidr TEXT NULL,
    asn TEXT NULL,
    time_window_json TEXT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    note TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    deleted_at TEXT NULL
);
CREATE INDEX IF NOT EXISTS idx_auth_rules_site ON auth_rules(site_id, scope, enabled);
CREATE INDEX IF NOT EXISTS idx_auth_rules_user ON auth_rules(user_id, enabled);

CREATE TABLE IF NOT EXISTS auth_unlocks (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL,
    token_hash TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    used_at TEXT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_auth_unlocks_hash ON auth_unlocks(token_hash);
CREATE INDEX IF NOT EXISTS idx_auth_unlocks_user ON auth_unlocks(user_id, expires_at);
