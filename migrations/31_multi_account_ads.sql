-- 31_multi_account_ads.sql：多账户广告投放 + 完整同意审计 + 事件日志增强
-- 幂等：可重复执行（Migrator 对 ALTER ADD COLUMN / CREATE INDEX 有护栏，其余用 IF NOT EXISTS）。

-- 1) 站点广告账户：同一站点、同一平台可挂 N 个账户（Meta Pixel / GA4 / Google Ads），fan-out 共用 event_id 去重
CREATE TABLE IF NOT EXISTS site_ad_accounts (
    id               TEXT PRIMARY KEY,
    site_id          TEXT NOT NULL,
    platform         TEXT NOT NULL,             -- meta | ga4 | google_ads
    label            TEXT NOT NULL DEFAULT '',  -- 账户/像素名称
    account_key      TEXT NOT NULL,              -- 平台内唯一去重键：pixel_id / ga4_id / aw-client+label
    config_json      TEXT NOT NULL DEFAULT '{}', -- 平台专属配置：{pixel_id,capi_token,capi_enabled,test_event_code} / {ga4_id,api_secret} / {customer_id,conversion_label}
    enabled          INTEGER NOT NULL DEFAULT 1,
    priority         INTEGER NOT NULL DEFAULT 100,
    created_at       TEXT NOT NULL,
    updated_at       TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_site_ad_accounts_site ON site_ad_accounts(site_id, platform, enabled);

-- 2) 同意状态机审计：none/granted/denied/withdrawn/expired，每次变更落一条
CREATE TABLE IF NOT EXISTS consent_log (
    id            TEXT PRIMARY KEY,
    site_id       TEXT NOT NULL,
    visitor_hash  TEXT NOT NULL,                -- 访客标识（IP hash + session hash，不明文存 IP）
    from_state    TEXT NOT NULL DEFAULT '',      -- none | granted | denied | withdrawn | expired
    to_state      TEXT NOT NULL,                 -- none | granted | denied | withdrawn | expired
    source        TEXT NOT NULL DEFAULT '',      -- banner | api | consent | auto
    decision_at   TEXT NOT NULL,
    expires_at    TEXT,
    created_at    TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_consent_log_site ON consent_log(site_id, visitor_hash, created_at);

-- 3) ads_events 增强列：账户归属 + log 标签 + referer + 快照关联
ALTER TABLE ads_events ADD COLUMN account_id TEXT;
ALTER TABLE ads_events ADD COLUMN log_tag TEXT NOT NULL DEFAULT '';
ALTER TABLE ads_events ADD COLUMN referer TEXT;
ALTER TABLE ads_events ADD COLUMN is_snapshot INTEGER NOT NULL DEFAULT 0;
ALTER TABLE ads_events ADD COLUMN snapshot_id TEXT;
ALTER TABLE ads_events ADD COLUMN snapshot_type TEXT;
CREATE INDEX IF NOT EXISTS ix_ads_events_account ON ads_events(site_id, account_id, created_at);
CREATE INDEX IF NOT EXISTS ix_ads_events_tag ON ads_events(site_id, log_tag, created_at);

-- 4) response_events 增强列：log 标签 + referer + 快照关联
ALTER TABLE response_events ADD COLUMN log_tag TEXT NOT NULL DEFAULT '';
ALTER TABLE response_events ADD COLUMN referer TEXT;
ALTER TABLE response_events ADD COLUMN is_snapshot INTEGER NOT NULL DEFAULT 0;
ALTER TABLE response_events ADD COLUMN snapshot_id TEXT;
ALTER TABLE response_events ADD COLUMN snapshot_type TEXT;
