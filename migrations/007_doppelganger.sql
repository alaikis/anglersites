-- 007: 影分身（池内调度 + 粘性绑定 + 健康熔断）
-- 命名口径（后台与对外文案统一）：
--   响应槽 slot  →  分身池 group  →  分身 response
--   分身 parent_id 为空 = 本体；非空 = 替身（默认继承本体载荷，只覆盖差异）
-- 设计要点：
--   1) policy：分身池内怎么挑人。weighted 按权重稳定分流 / failover 按优先级主备 / least_fail 优先失败少的 / random 纯随机（仅测试，不稳定）。
--   2) seed_json：槽级分流种子维度。防飘第一来源是粘性 cookie(dfid)，只有 dfid 缺席才按维度重算。
--   3) doppel_sticky：同一 dfid 在同一槽内恒定同一分身。权重调整后老访客不跳，这是"不飘"的最终保障。
--   4) 健康熔断：连续失败达阈值即挂起到 degraded_until，冷却结束自动回升，不需要人工恢复。

ALTER TABLE responses ADD COLUMN parent_id TEXT NOT NULL DEFAULT '';
ALTER TABLE responses ADD COLUMN fail_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE responses ADD COLUMN fail_streak INTEGER NOT NULL DEFAULT 0;
ALTER TABLE responses ADD COLUMN degraded_until TEXT;
ALTER TABLE responses ADD COLUMN last_ok_at TEXT;

ALTER TABLE response_groups ADD COLUMN policy TEXT NOT NULL DEFAULT 'weighted';
ALTER TABLE response_slots ADD COLUMN seed_json TEXT NOT NULL DEFAULT '["cookie"]';

CREATE INDEX IF NOT EXISTS idx_responses_parent ON responses(site_id, parent_id);
CREATE INDEX IF NOT EXISTS idx_responses_health ON responses(slot_id, status, degraded_until);

CREATE TABLE IF NOT EXISTS doppel_sticky (
    id          TEXT PRIMARY KEY,
    site_id     TEXT NOT NULL,
    slot_id     TEXT NOT NULL,
    sticky_key  TEXT NOT NULL,
    response_id TEXT NOT NULL,
    created_at  TEXT NOT NULL,
    updated_at  TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_doppel_sticky ON doppel_sticky(slot_id, sticky_key);
CREATE INDEX IF NOT EXISTS ix_doppel_sticky_resp ON doppel_sticky(response_id);
CREATE INDEX IF NOT EXISTS ix_doppel_sticky_age ON doppel_sticky(updated_at);
