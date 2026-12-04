-- 014: AI Agent 内核（Provider / Agent / Run / Step / 素材卡）
-- 说明：全部站点级隔离；api_key 只存密文，后台只展示尾号

CREATE TABLE IF NOT EXISTS ai_providers (
    id TEXT PRIMARY KEY,
    site_id TEXT NULL,
    name TEXT NOT NULL DEFAULT 'OpenAI 兼容',
    base_url TEXT NOT NULL,
    model TEXT NOT NULL,
    api_key_enc TEXT NOT NULL DEFAULT '',
    timeout INTEGER NOT NULL DEFAULT 60,
    json_mode INTEGER NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'active',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_providers_site ON ai_providers(site_id, status);

CREATE TABLE IF NOT EXISTS ai_agents (
    id TEXT PRIMARY KEY,
    site_id TEXT NULL,
    slug TEXT NOT NULL,
    name TEXT NOT NULL,
    system_prompt TEXT NOT NULL DEFAULT '',
    temperature REAL NOT NULL DEFAULT 0.6,
    max_tokens INTEGER NOT NULL DEFAULT 2048,
    tools_json TEXT NOT NULL DEFAULT '[]',
    output_schema_json TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'active',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_agents_site ON ai_agents(site_id, slug);

CREATE TABLE IF NOT EXISTS ai_runs (
    id TEXT PRIMARY KEY,
    site_id TEXT NOT NULL,
    agent_id TEXT NULL,
    agent_slug TEXT NOT NULL DEFAULT '',
    entry_id TEXT NULL,
    media_id TEXT NULL,
    user_id TEXT NULL,
    action TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'running',
    input_json TEXT NOT NULL DEFAULT '',
    output_text TEXT NOT NULL DEFAULT '',
    output_json TEXT NOT NULL DEFAULT '',
    target_ref TEXT NOT NULL DEFAULT '',
    tokens_in INTEGER NOT NULL DEFAULT 0,
    tokens_out INTEGER NOT NULL DEFAULT 0,
    cost_ms INTEGER NOT NULL DEFAULT 0,
    error TEXT NOT NULL DEFAULT '',
    applied_at TEXT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_runs_site ON ai_runs(site_id, created_at);
CREATE INDEX IF NOT EXISTS idx_ai_runs_entry ON ai_runs(site_id, entry_id, status);

CREATE TABLE IF NOT EXISTS ai_steps (
    id TEXT PRIMARY KEY,
    run_id TEXT NOT NULL,
    seq INTEGER NOT NULL DEFAULT 0,
    kind TEXT NOT NULL DEFAULT 'llm',
    tool_name TEXT NOT NULL DEFAULT '',
    args_json TEXT NOT NULL DEFAULT '',
    result_json TEXT NOT NULL DEFAULT '',
    note TEXT NOT NULL DEFAULT '',
    tokens INTEGER NOT NULL DEFAULT 0,
    cost_ms INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_steps_run ON ai_steps(run_id, seq);

CREATE TABLE IF NOT EXISTS ai_materials (
    id TEXT PRIMARY KEY,
    site_id TEXT NOT NULL,
    media_id TEXT NOT NULL,
    title TEXT NOT NULL DEFAULT '',
    kind TEXT NOT NULL DEFAULT '',
    chars INTEGER NOT NULL DEFAULT 0,
    summary TEXT NOT NULL DEFAULT '',
    outline_json TEXT NOT NULL DEFAULT '',
    text_path TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'ready',
    error TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_ai_materials_site ON ai_materials(site_id, created_at);
