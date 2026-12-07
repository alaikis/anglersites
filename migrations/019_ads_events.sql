-- 019_ads_events.sql：广告转化事件持久化（客户端像素 + 服务端 CAPI/MP 双通道，event_id 去重）
-- 幂等：可重复执行。

CREATE TABLE IF NOT EXISTS ads_events (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  platform      TEXT NOT NULL,             -- meta | ga4 | google_ads
  event_name    TEXT NOT NULL,
  event_id      TEXT NOT NULL,             -- 客户端/服务端共用，平台据此去重
  payload_json  TEXT NOT NULL DEFAULT '{}',
  user_json     TEXT NOT NULL DEFAULT '{}', -- 已哈希的 user_data
  status        TEXT NOT NULL DEFAULT 'pending', -- pending | sent | failed
  response_code INTEGER,
  response_body TEXT,
  attempts      INTEGER NOT NULL DEFAULT 0,
  created_at    TEXT NOT NULL,
  sent_at       TEXT
);
CREATE INDEX IF NOT EXISTS ix_ads_events_site ON ads_events(site_id, status, created_at);
CREATE INDEX IF NOT EXISTS ix_ads_events_event ON ads_events(site_id, event_id);
