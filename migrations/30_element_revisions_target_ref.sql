-- 30_element_revisions_target_ref.sql
-- 为 element_revisions 增加 target_ref 列，支持模块级快照（blk_/col_/sec_/el_ 等节点 ID）。
-- 列默认空串 = 全量快照（旧数据语义不变）。索引幂等（IF NOT EXISTS）。

ALTER TABLE element_revisions ADD COLUMN target_ref TEXT NOT NULL DEFAULT '';

CREATE INDEX IF NOT EXISTS ix_element_revisions_target_ref ON element_revisions(site_id, target_type, target_id, target_ref, rev);
