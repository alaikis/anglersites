-- 008_bot_observation.sql
-- 机器流量观测：把"这次访问是谁"的判定结果落到事件流水里，只用于统计剔除与排查。
--
-- 边界（重要）：
--   这几列是**只读观测数据**，永远不参与 Responder / Doppelganger 的内容选择，
--   也不在 Conditions 白名单里（见 app/Conditions.php 的 MACHINE_FIELDS）。
--   判定能"看见"机器，但不能"对机器说另一套话"——那是 cloaking，会直接踩广告平台红线。
--
-- 字段含义：
--   bot_kind     判定档位：human / verified_bot / search_bot / preview_bot / declared_bot / suspect_bot
--   bot_score    置信分 0-99，分越高越像机器
--   bot_reason   命中的信号，逗号分隔（ua:googlebot, ptr:crawl-66-249.googlebot.com ...）
--   bot_platform 抓取方标识（google/bing/meta/...），用于看"哪个平台什么时候来过"
--
-- 统计口径：
--   WHERE bot_kind = 'human'          => 只看真人流量（默认报表口径）
--   WHERE bot_kind <> 'human'         => 只看机器流量
--   GROUP BY bot_kind                 => 流量构成

ALTER TABLE response_events ADD COLUMN bot_kind TEXT NOT NULL DEFAULT '';
ALTER TABLE response_events ADD COLUMN bot_score INTEGER NOT NULL DEFAULT 0;
ALTER TABLE response_events ADD COLUMN bot_reason TEXT NOT NULL DEFAULT '';
ALTER TABLE response_events ADD COLUMN bot_platform TEXT NOT NULL DEFAULT '';

-- 报表按 (站点, 日期, 档位) 聚合，走这条索引
CREATE INDEX IF NOT EXISTS idx_response_events_bot ON response_events (site_id, day, bot_kind);
