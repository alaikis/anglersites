-- 010 灵魂：可复用的分身条件组
--
-- 背景：004 已经有 variants（条件变体），conditions_json 直接写在每个变体上。
-- 实际运营里同一组条件（例如「西语区 + 移动端」）会被十几条内容的分身复用，
-- 每处各抄一遍迟早抄错，所以把条件抽成独立的「灵魂」，变体通过 soul_id 引用。
--
-- 语义：
--   - 变体带 soul_id 且灵魂处于 active → 用灵魂的条件；灵魂暂停/删除 → 回落到变体自己的 conditions_json，不做任何静默放宽。
--   - 灵魂只是条件组的容器，不改内容，也不参与机器识别字段（Conditions 白名单照旧）。

CREATE TABLE IF NOT EXISTS variant_souls (
    id              TEXT PRIMARY KEY,
    site_id         TEXT NOT NULL,
    name            TEXT NOT NULL,
    conditions_json TEXT NOT NULL DEFAULT '{"all":[]}',
    note            TEXT,
    status          TEXT NOT NULL DEFAULT 'active',
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL,
    deleted_at      TEXT
);

CREATE INDEX IF NOT EXISTS idx_variant_souls_site ON variant_souls(site_id, status);

ALTER TABLE variants ADD COLUMN soul_id TEXT;
