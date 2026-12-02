-- 005: 媒体资产层（APK / 图片 / 视频 / 文件）+ 动态暗响应池
-- 设计要点：
--   1) media_assets 只管"发什么"，与 media 表（存字节）解耦：站内媒体填 media_id，外部资源填 external_url。
--   2) media_mirrors 是镜像池，同一资产可挂多个域名，按权重轮换，失败自动降级。
--   3) response_slots 是对外的"响应槽"，外部只认 ref，不认内部 id。
--   4) responses 一个槽里两类条目：is_fallback=1 兜底池（按权重轮换），is_fallback=0 条件池（按条件命中）。

CREATE TABLE IF NOT EXISTS media_assets (
    id            TEXT PRIMARY KEY,
    site_id       TEXT NOT NULL,
    entry_id      TEXT,
    ref           TEXT NOT NULL,
    kind          TEXT NOT NULL DEFAULT 'file',
    name          TEXT NOT NULL,
    media_id      TEXT,
    external_url  TEXT,
    mime          TEXT NOT NULL DEFAULT 'application/octet-stream',
    size          INTEGER NOT NULL DEFAULT 0,
    sha256        TEXT,
    version_label TEXT,
    status        TEXT NOT NULL DEFAULT 'active',
    created_at    TEXT NOT NULL,
    updated_at    TEXT NOT NULL,
    deleted_at    TEXT
);

CREATE INDEX IF NOT EXISTS ix_media_assets_site ON media_assets(site_id, ref, status);
CREATE INDEX IF NOT EXISTS ix_media_assets_kind ON media_assets(site_id, kind, status);

CREATE TABLE IF NOT EXISTS media_mirrors (
    id         TEXT PRIMARY KEY,
    site_id    TEXT NOT NULL,
    asset_id   TEXT NOT NULL,
    url        TEXT NOT NULL,
    weight     INTEGER NOT NULL DEFAULT 100,
    status     TEXT NOT NULL DEFAULT 'active',
    fail_count INTEGER NOT NULL DEFAULT 0,
    last_ok_at TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS ix_media_mirrors_asset ON media_mirrors(asset_id, status, weight);

CREATE TABLE IF NOT EXISTS response_slots (
    id         TEXT PRIMARY KEY,
    site_id    TEXT NOT NULL,
    ref        TEXT NOT NULL,
    name       TEXT NOT NULL,
    status     TEXT NOT NULL DEFAULT 'active',
    note       TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    deleted_at TEXT
);

CREATE INDEX IF NOT EXISTS ix_response_slots_site ON response_slots(site_id, status);
CREATE INDEX IF NOT EXISTS ix_response_slots_ref  ON response_slots(site_id, ref);

CREATE TABLE IF NOT EXISTS responses (
    id              TEXT PRIMARY KEY,
    site_id         TEXT NOT NULL,
    slot_id         TEXT NOT NULL,
    type            TEXT NOT NULL DEFAULT 'html',
    name            TEXT NOT NULL,
    priority        INTEGER NOT NULL DEFAULT 100,
    status          TEXT NOT NULL DEFAULT 'draft',
    is_fallback     INTEGER NOT NULL DEFAULT 0,
    weight          INTEGER NOT NULL DEFAULT 100,
    conditions_json TEXT NOT NULL DEFAULT '{"all":[]}',
    payload_json    TEXT NOT NULL DEFAULT '{}',
    hit_count       INTEGER NOT NULL DEFAULT 0,
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL,
    deleted_at      TEXT
);

CREATE INDEX IF NOT EXISTS idx_responses_slot     ON responses(site_id, slot_id, status);
CREATE INDEX IF NOT EXISTS idx_responses_priority ON responses(slot_id, priority);
CREATE INDEX IF NOT EXISTS idx_responses_fallback ON responses(slot_id, is_fallback, status);

CREATE TABLE IF NOT EXISTS response_events (
    id          TEXT PRIMARY KEY,
    site_id     TEXT NOT NULL,
    slot_id     TEXT,
    response_id TEXT,
    type        TEXT NOT NULL DEFAULT '',
    decision    TEXT NOT NULL DEFAULT 'none',
    status      INTEGER NOT NULL DEFAULT 0,
    path        TEXT,
    country     TEXT,
    region      TEXT,
    device      TEXT,
    browser_env TEXT,
    ip_hash     TEXT,
    day         TEXT NOT NULL,
    created_at  TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_response_events_site ON response_events(site_id, day, decision);
CREATE INDEX IF NOT EXISTS idx_response_events_slot ON response_events(slot_id, day);
