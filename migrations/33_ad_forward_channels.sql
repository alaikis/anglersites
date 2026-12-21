-- 33_ad_forward_channels.sql
-- 广告转发渠道（DB 化）：站点级转发目标渠道表 + ads_events 渠道归属列。
-- 幂等：建表用 IF NOT EXISTS；Migrator 对 ALTER ADD COLUMN / CREATE INDEX 有幂等护栏。

-- 1) 转发渠道：official（直连平台 API）| app_proxy（转发到中央应用，如 sprites.ai）
CREATE TABLE IF NOT EXISTS ad_forward_channels (
    id           TEXT PRIMARY KEY,
    site_id      TEXT NOT NULL,
    name         TEXT NOT NULL,
    channel_type TEXT NOT NULL DEFAULT 'official',  -- official | app_proxy
    platform     TEXT NOT NULL DEFAULT 'meta',      -- meta | ga4 | google_ads | sprites_ai
    endpoint     TEXT,                              -- app_proxy 渠道的目标端点
    auth_header  TEXT,                               -- 凭据头（official 可空=用站点既有凭据；app_proxy 存代理令牌）
    payload_json TEXT,                               -- 灵活的载荷映射 JSON
    dedup_key    TEXT NOT NULL DEFAULT '',
    enabled      INTEGER NOT NULL DEFAULT 1,
    priority     INTEGER NOT NULL DEFAULT 100,
    status       TEXT NOT NULL DEFAULT 'active',
    created_at   TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at   TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE(site_id, platform, channel_type, dedup_key)
);
CREATE INDEX IF NOT EXISTS ix_ad_forward_channels_site ON ad_forward_channels(site_id, platform, channel_type, enabled);

-- 2) ads_events 补渠道归属列（Migrator 护栏：列已存在时自动跳过）
ALTER TABLE ads_events ADD COLUMN channel_id TEXT;
ALTER TABLE ads_events ADD COLUMN channel_type TEXT;
ALTER TABLE ads_events ADD COLUMN platform TEXT;
CREATE INDEX IF NOT EXISTS ix_ads_events_channel ON ads_events(site_id, channel_id, created_at);
