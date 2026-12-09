-- 23_tenants.sql：路径前缀多租户（/tenant/{slug}/**）
-- 租户实体 + 站点归属（sites.tenant_id，可空兼容无租户单站）+ 索引。
--
-- 幂等：CREATE TABLE IF NOT EXISTS + ALTER ADD COLUMN（迁移器护栏跳过重复列）+ CREATE INDEX IF NOT EXISTS。
-- 兼容：sites.tenant_id NULL = 无租户单站（走原 SiteContext::byHost 域名定位，零回归）。
-- 数据隔离：Repo 查询经 tenant_id 过滤（仅租户上下文 /tenant/ 前缀或 X-Tenant-Id 头时）。

CREATE TABLE IF NOT EXISTS tenants (
    id         TEXT PRIMARY KEY,
    slug       TEXT NOT NULL,
    name       TEXT NOT NULL,
    status     TEXT NOT NULL DEFAULT 'active',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_tenants_slug ON tenants(slug);

-- 站点归属租户（可空：NULL = 无租户单站）
ALTER TABLE sites ADD COLUMN tenant_id TEXT;
CREATE INDEX IF NOT EXISTS ix_sites_tenant ON sites(tenant_id);
