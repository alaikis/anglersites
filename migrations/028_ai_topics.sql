-- 028: 选题库（橙篇式：存选题，一键成文）
-- 站点级隔离；选题 → 一键 AI 生成长文（大纲+正文块）直接落条目
CREATE TABLE IF NOT EXISTS ai_topics (
    id TEXT PRIMARY KEY,
    site_id TEXT NULL,
    title TEXT NOT NULL,
    notes TEXT NOT NULL DEFAULT '',
    language TEXT NOT NULL DEFAULT '',
    tone TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'active',
    last_run_at TEXT NULL,
    run_count INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_topics_site ON ai_topics(site_id, status);