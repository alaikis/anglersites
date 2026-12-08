-- 020_domain_health.sql
-- 域名健康巡检：DNS 解析 / HTTPS 连通 / 证书有效期。
--
-- 用途边界（写死）：
--   这是「可用性与到期监控」，服务于容灾、证书续期告警、上线自检；
--   不是「规避平台红标/封禁」的工具。域名健康与否只做观测与告警，
--   不用于按域名轮换规避平台拦截（那属于封禁规避，平台政策禁止）。
--
-- 字段：
--   dns_status        ok / pending        解析是否已指向本站
--   last_http_status  最近一次 HTTPS 响应码（0 = 未探测/连接失败）
--   ssl_expires_at    证书到期日（Y-m-d，空 = 无证书或未取到）
--   last_checked_at   最近一次巡检时间

ALTER TABLE domains ADD COLUMN dns_status TEXT NOT NULL DEFAULT 'pending';
ALTER TABLE domains ADD COLUMN last_http_status INTEGER NOT NULL DEFAULT 0;
ALTER TABLE domains ADD COLUMN ssl_expires_at TEXT;
ALTER TABLE domains ADD COLUMN last_checked_at TEXT;
