-- 34_analytics_log_tag.sql：访问日志默认标签（bot / paid / default），供统计页筛选与展示
ALTER TABLE analytics_events ADD COLUMN log_tag TEXT NOT NULL DEFAULT 'default';
CREATE INDEX IF NOT EXISTS ix_analytics_events_logtag ON analytics_events(site_id, log_tag, ts);
