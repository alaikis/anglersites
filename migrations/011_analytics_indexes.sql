-- analytics 去重与查询兜底
-- 老库的 analytics_sessions 可能没有 (site_id, day, session_hash) 唯一约束，
-- 没约束时 INSERT OR IGNORE 起不到作用，UV 会退化成 PV，所以这里显式补唯一索引。

DELETE FROM analytics_sessions
 WHERE rowid NOT IN (
   SELECT MIN(rowid) FROM analytics_sessions GROUP BY site_id, day, session_hash
 );

CREATE UNIQUE INDEX IF NOT EXISTS ux_analytics_sessions_site_day_session
  ON analytics_sessions(site_id, day, session_hash);

CREATE INDEX IF NOT EXISTS ix_analytics_events_site_day
  ON analytics_events(site_id, day);

CREATE INDEX IF NOT EXISTS ix_analytics_daily_site_day
  ON analytics_daily(site_id, day);
