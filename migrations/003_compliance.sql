-- 渔夫建站 · 003 合规底座（内容分级 / 部署模式 / 地理定向 / 决策审计）
-- 红线：本迁移只服务"合规定向分发"，不引入任何审核识别（无 UA 原文、无审核员标记）。
-- 约定沿用 001：业务表带 site_id、时间写 TEXT ISO 8601、逻辑删除用 deleted_at。

-- 内容分级：general / sensitive / restricted
ALTER TABLE sites ADD COLUMN rating TEXT NOT NULL DEFAULT 'general';
-- 部署模式：saas_shared / tenant_domain / self_hosted
ALTER TABLE sites ADD COLUMN deployment_mode TEXT NOT NULL DEFAULT 'saas_shared';
-- 地理策略：off（无规则即放行）/ allowlist（仅命中 allow 规则的地区放行）
ALTER TABLE sites ADD COLUMN geo_mode TEXT NOT NULL DEFAULT 'off';

-- 条目级分级：NULL 表示继承站点
ALTER TABLE entries ADD COLUMN rating TEXT;

-- 地理规则：allow（白名单放行）/ block（拒绝 451）/ age_gate（年龄门）/ notice（合规提示）
CREATE TABLE geo_rules (
    id TEXT PRIMARY KEY,
    site_id TEXT NOT NULL,
    entry_id TEXT,
    effect TEXT NOT NULL DEFAULT 'block',
    country TEXT NOT NULL DEFAULT '*',
    region TEXT,
    city TEXT,
    min_age INTEGER NOT NULL DEFAULT 0,
    title TEXT,
    message TEXT,
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    deleted_at TEXT
);

CREATE INDEX idx_geo_rules_site ON geo_rules (site_id, deleted_at);
CREATE INDEX idx_geo_rules_entry ON geo_rules (site_id, entry_id, deleted_at);

-- 合规决策审计：只存 HMAC 加盐 IP 摘要，不存明文 IP；month 用于按月归档（90 天保留）
CREATE TABLE compliance_log (
    id TEXT PRIMARY KEY,
    month TEXT NOT NULL,
    site_id TEXT NOT NULL,
    entry_id TEXT,
    decision TEXT NOT NULL,
    reason TEXT NOT NULL,
    rating TEXT,
    country TEXT,
    region TEXT,
    city TEXT,
    geo_source TEXT,
    rule_id TEXT,
    ip_hash TEXT,
    path TEXT,
    created_at TEXT NOT NULL
);

CREATE INDEX idx_compliance_log_site ON compliance_log (site_id, created_at);
CREATE INDEX idx_compliance_log_month ON compliance_log (month);
