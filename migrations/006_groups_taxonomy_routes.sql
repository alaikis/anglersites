-- 006: 响应分组 + 分类法（taxonomy）+ slug 路由
-- 设计要点：
--   1) responses.group_key：一个响应槽里可以有多个"条件过滤池"，同组内是候选（OR），组之间按优先级先到先得。
--   2) response_groups：组级元信息与组级门禁条件，未登记 group_key 的组视为无害默认组。
--   3) terms / entry_terms：分类法，taxonomy='category' 走树状层级，taxonomy='tag' 走扁平标签。
--   4) routes：slug 绑定任意资源（slot / asset / entry / redirect / html），由路由匹配后动态渲染。

ALTER TABLE responses ADD COLUMN group_key TEXT NOT NULL DEFAULT '';

CREATE INDEX IF NOT EXISTS idx_responses_group ON responses(slot_id, group_key, status, priority);

CREATE TABLE IF NOT EXISTS response_groups (
    id              TEXT PRIMARY KEY,
    site_id         TEXT NOT NULL,
    slot_id         TEXT NOT NULL,
    group_key       TEXT NOT NULL,
    name            TEXT NOT NULL,
    priority        INTEGER NOT NULL DEFAULT 100,
    conditions_json TEXT NOT NULL DEFAULT '{"all":[]}',
    status          TEXT NOT NULL DEFAULT 'active',
    note            TEXT,
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL,
    deleted_at      TEXT
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_response_groups_key ON response_groups(slot_id, group_key) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_response_groups_site ON response_groups(site_id, status, priority);

CREATE TABLE IF NOT EXISTS terms (
    id          TEXT PRIMARY KEY,
    site_id     TEXT NOT NULL,
    taxonomy    TEXT NOT NULL DEFAULT 'category',
    parent_id   TEXT,
    name        TEXT NOT NULL,
    slug        TEXT NOT NULL,
    description TEXT,
    sort        INTEGER NOT NULL DEFAULT 0,
    status      TEXT NOT NULL DEFAULT 'active',
    entry_count INTEGER NOT NULL DEFAULT 0,
    created_at  TEXT NOT NULL,
    updated_at  TEXT NOT NULL,
    deleted_at  TEXT
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_terms_slug ON terms(site_id, taxonomy, slug) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_terms_parent ON terms(site_id, taxonomy, parent_id, sort);
CREATE INDEX IF NOT EXISTS ix_terms_site ON terms(site_id, taxonomy, status);

CREATE TABLE IF NOT EXISTS entry_terms (
    site_id    TEXT NOT NULL,
    entry_id   TEXT NOT NULL,
    term_id    TEXT NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (entry_id, term_id)
);

CREATE INDEX IF NOT EXISTS ix_entry_terms_term ON entry_terms(term_id);
CREATE INDEX IF NOT EXISTS ix_entry_terms_site ON entry_terms(site_id, entry_id);

CREATE TABLE IF NOT EXISTS routes (
    id              TEXT PRIMARY KEY,
    site_id         TEXT NOT NULL,
    slug            TEXT NOT NULL,
    target_type     TEXT NOT NULL DEFAULT 'slot',
    target_ref      TEXT NOT NULL,
    status          TEXT NOT NULL DEFAULT 'active',
    priority        INTEGER NOT NULL DEFAULT 100,
    conditions_json TEXT NOT NULL DEFAULT '{"all":[]}',
    hit_count       INTEGER NOT NULL DEFAULT 0,
    note            TEXT,
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL,
    deleted_at      TEXT
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_routes_slug ON routes(site_id, slug) WHERE deleted_at IS NULL;
CREATE INDEX IF NOT EXISTS ix_routes_site ON routes(site_id, status, priority);
CREATE INDEX IF NOT EXISTS ix_routes_target ON routes(site_id, target_type, target_ref);
