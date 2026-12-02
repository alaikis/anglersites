-- 004：条件变体内核（P1）
--
-- 一张表装三种变体：
--   target = 'entry'  条目整体内容变体（entry_id 必填）
--   target = 'block'  正文里某个块（block 占位）变体（entry_id + target_ref）
--   target = 'field'  单个字段变体（entry_id + target_ref = 字段 key）
--
-- 注意：
-- 1) 变体是「同一份内容的另一种呈现」，不是隐藏内容的容器。
--    分级与部署模式的硬校验仍然在 sites.rating / sites.deployment_mode 上，
--    受限内容不允许靠变体绕过（见 app/Compliance.php 的 Rating::assert）。
-- 2) conditions_json：{"all":[...]}，字段白名单见 app/Context.php。
-- 3) payload_json：{字段名: 值}，条目前台渲染时覆盖到 data 上；为空数组表示「不改内容」。
-- 4) hit_count 只做聚合计数，不落 IP、不落 UA。

CREATE TABLE IF NOT EXISTS variants (
    id              TEXT PRIMARY KEY,
    site_id         TEXT NOT NULL,
    entry_id        TEXT,
    collection_id   TEXT,
    target          TEXT NOT NULL DEFAULT 'entry',
    target_ref      TEXT,
    name            TEXT NOT NULL,
    priority        INTEGER NOT NULL DEFAULT 100,
    status          TEXT NOT NULL DEFAULT 'draft',
    is_fallback     INTEGER NOT NULL DEFAULT 0,
    conditions_json TEXT NOT NULL DEFAULT '{"all":[]}',
    payload_json    TEXT NOT NULL DEFAULT '{}',
    hit_count       INTEGER NOT NULL DEFAULT 0,
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL,
    deleted_at      TEXT
);

CREATE INDEX IF NOT EXISTS idx_variants_site     ON variants(site_id, status);
CREATE INDEX IF NOT EXISTS idx_variants_entry    ON variants(entry_id, target, status);
CREATE INDEX IF NOT EXISTS idx_variants_priority ON variants(site_id, entry_id, priority);
