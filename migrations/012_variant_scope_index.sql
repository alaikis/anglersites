-- 012：分身目标归一 + 条件源唯一（灵魂统一配置）
--
-- 1) 目标索引：variants 支持 entry / block / tag / field 四类挂载点，
--    tag 分身按 target_ref 直接定位（field.title、media.cover、token.accent 这类表现内容），
--    索引让 forTag() 一类查询不必全表扫。
-- 2) 条件源唯一：已经引用灵魂的分身，条件由灵魂唯一提供。
--    历史行里同存的条件本来就不生效（effectiveConditions 灵魂优先），
--    这里统一清成空表达式，避免后台看着像有两套条件。
--    注意：清空的是"不生效的条件"，不是"正在生效的条件"，上线不会改变分流结果。

CREATE INDEX IF NOT EXISTS idx_variant_target ON variants(site_id, target, target_ref);

UPDATE variants
   SET conditions_json = '{"all":[]}'
 WHERE soul_id IS NOT NULL
   AND soul_id <> ''
   AND conditions_json <> '{"all":[]}';
