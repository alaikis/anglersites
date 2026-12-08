-- 021_analytics_bot.sql
-- 访问事件补上机器 / 爬虫观测列，供「全站统计」使用。
--
-- 边界（与 008 一致）：这些列是**只读观测数据**，只用于统计剔除与排查，
-- 永远不参与 Responder / Doppelganger / Variants 的内容选择，也不在 Conditions 白名单里。
-- 判定能「看见机器」，但不能「对机器说另一套话」——那是 cloaking。

ALTER TABLE analytics_events ADD COLUMN bot_kind TEXT NOT NULL DEFAULT '';
ALTER TABLE analytics_events ADD COLUMN bot_platform TEXT NOT NULL DEFAULT '';
ALTER TABLE analytics_events ADD COLUMN bot_score INTEGER NOT NULL DEFAULT 0;
ALTER TABLE analytics_events ADD COLUMN crawl_kind TEXT NOT NULL DEFAULT '';
ALTER TABLE analytics_events ADD COLUMN official_crawler INTEGER NOT NULL DEFAULT 0;

CREATE INDEX IF NOT EXISTS ix_analytics_events_bot ON analytics_events(site_id, day, crawl_kind);
