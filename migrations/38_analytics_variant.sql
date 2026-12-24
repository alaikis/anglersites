-- 38: 访问日志记「这次访客拿到的是本体还是分身、命中哪条规则」
--
-- variant_role：origin=本体 / derivative=分身（动态响应） / variant=内容变体
-- variant_source：variant=命中变体 / conditional=响应组条件命中 / fallback=兜底 / none=未命中
-- rule_key：受众条件组 id、响应组 key 或 fallback
-- rule_text：人能读的规则摘要（受众条件组名 / 组 key / 条件表达式，≤255 字符）

ALTER TABLE analytics_events ADD COLUMN variant_id TEXT;
ALTER TABLE analytics_events ADD COLUMN variant_name TEXT;
ALTER TABLE analytics_events ADD COLUMN variant_role TEXT;
ALTER TABLE analytics_events ADD COLUMN variant_source TEXT;
ALTER TABLE analytics_events ADD COLUMN rule_key TEXT;
ALTER TABLE analytics_events ADD COLUMN rule_text TEXT;

CREATE INDEX IF NOT EXISTS ix_an_variant ON analytics_events(site_id, variant_role, day);
