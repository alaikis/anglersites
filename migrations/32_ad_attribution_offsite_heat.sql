-- 32_ad_attribution_offsite_heat.sql
-- 广告归因 + 站外下载效果统计 + 页面热点/点击事件。幂等（Migrator 对 ALTER ADD COLUMN 有护栏，建表用 IF NOT EXISTS）。

-- 1) 广告归因维度：analytics_events 补 utm_medium / utm_campaign / click_id 值 / source_platform
ALTER TABLE analytics_events ADD COLUMN utm_medium TEXT;
ALTER TABLE analytics_events ADD COLUMN utm_campaign TEXT;
ALTER TABLE analytics_events ADD COLUMN click_id TEXT;
ALTER TABLE analytics_events ADD COLUMN source_platform TEXT;
ALTER TABLE analytics_events ADD COLUMN traffic_type TEXT;
CREATE INDEX IF NOT EXISTS ix_analytics_events_attribution ON analytics_events(site_id, utm_campaign, source_platform, day);

-- 2) 响应/广告事件补广告归因 + 站外目标
ALTER TABLE response_events ADD COLUMN utm_medium TEXT;
ALTER TABLE response_events ADD COLUMN utm_campaign TEXT;
ALTER TABLE response_events ADD COLUMN click_id TEXT;
ALTER TABLE response_events ADD COLUMN source_platform TEXT;
ALTER TABLE response_events ADD COLUMN target_url TEXT;
CREATE INDEX IF NOT EXISTS ix_response_events_target ON response_events(site_id, target_url, day);

-- 3) 资产点击计数（站外下载效果）
ALTER TABLE media_assets ADD COLUMN click_count INTEGER NOT NULL DEFAULT 0;

-- 4) 交互事件（页面点击/滚动/停留），高频、30 天保留
CREATE TABLE IF NOT EXISTS interaction_events (
    id            TEXT PRIMARY KEY,
    site_id       TEXT NOT NULL,
    day           TEXT NOT NULL,
    ts            TEXT NOT NULL,
    session_hash  TEXT NOT NULL DEFAULT '',
    path          TEXT NOT NULL,
    entry_slug    TEXT,
    design_id     TEXT,
    el_id         TEXT NOT NULL DEFAULT '',   -- 点击/交互的稳定元素 id（data-el-id / data-blkref）
    el_type       TEXT,                       -- section / column / container / block / template_ref / other
    ev_type       TEXT NOT NULL,              -- click | scroll | dwell
    x_norm        REAL,                        -- 0..1 归一化坐标（点击位置）
    y_norm        REAL,
    scroll_depth  REAL,                        -- 0..1 滚动深度
    dwell_ms      INTEGER,
    device        TEXT,
    referer       TEXT
);
CREATE INDEX IF NOT EXISTS ix_interaction_site_day ON interaction_events(site_id, day, ev_type);
CREATE INDEX IF NOT EXISTS ix_interaction_site_el ON interaction_events(site_id, day, path, el_id);

-- 5) 页面热点聚合（热点值 = 点击密度 rollup，按 site/day/path/el_id）
CREATE TABLE IF NOT EXISTS page_heat (
    site_id      TEXT NOT NULL,
    day          TEXT NOT NULL,
    path         TEXT NOT NULL,
    el_id        TEXT NOT NULL DEFAULT '',
    clicks       INTEGER NOT NULL DEFAULT 0,
    scrolls      INTEGER NOT NULL DEFAULT 0,
    dwell_avg_ms INTEGER NOT NULL DEFAULT 0,
    pv           INTEGER NOT NULL DEFAULT 0,   -- 该页 PV，用于算热点密度
    PRIMARY KEY (site_id, day, path, el_id)
);
