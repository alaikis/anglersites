-- 009_risk_score.sql
-- 风险分：把「这次访问有多可疑」压成一个数，落到事件流水里。
--
-- 边界（和 008 一致，重要）：
--   这几列是**只读观测数据**，永远不参与 Responder / Doppelganger 的内容选择，
--   也不在 Conditions 白名单里（见 app/Conditions.php 的 MACHINE_FIELDS）。
--   分高只能"被看见"，不能"被换一套内容"。
--
-- 字段含义：
--   risk_score  0-100，越高越可疑
--   risk_band   low(<30) / medium(30-64) / high(>=65)
--   risk_parts  分项构成（JSON），排查时能说清"分是怎么加上去的"
--   fp_weak     服务端弱指纹（UA+语言+编码+客户端提示+IP/24 的 HMAC 摘要），非浏览器端 JS 指纹
--
-- 统计口径：
--   WHERE risk_band = 'high'                 => 高风险流量（排查）
--   WHERE risk_band = 'low' AND bot_kind='human'  => 干净流量（报表主口径）
--   GROUP BY risk_band                       => 风险构成

ALTER TABLE response_events ADD COLUMN risk_score INTEGER NOT NULL DEFAULT 0;
ALTER TABLE response_events ADD COLUMN risk_band TEXT NOT NULL DEFAULT '';
ALTER TABLE response_events ADD COLUMN risk_parts TEXT NOT NULL DEFAULT '';
ALTER TABLE response_events ADD COLUMN fp_weak TEXT NOT NULL DEFAULT '';

-- 报表按 (站点, 日期, 档位) 聚合，走这条索引
CREATE INDEX IF NOT EXISTS idx_response_events_risk ON response_events (site_id, day, risk_band);

-- 行为层要按 IP 摘要查最近 10 分钟，弱指层要按 fp_weak 查最近 1 小时
CREATE INDEX IF NOT EXISTS idx_response_events_ip ON response_events (ip_hash, created_at);
CREATE INDEX IF NOT EXISTS idx_response_events_fp ON response_events (fp_weak, created_at);
