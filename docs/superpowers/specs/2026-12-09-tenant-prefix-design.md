---
impetus_change: tenant-prefix
role: technical-design
canonical_spec: openspec
---

# 设计文档：tenant-prefix（路径前缀多租户）

## 背景

单机 SaaS 多租户：N 个租户共享一份代码 + 单库，需路径前缀 + 租户实体 + 后台管理，替代 N 个域名的重成本。依赖 app-isolation 的 APP_ID 目录隔离（C 已做）。

## 方案

### 1. 迁移 23_tenants.sql

```sql
CREATE TABLE IF NOT EXISTS tenants (
    id TEXT PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'active',
    created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
ALTER TABLE sites ADD COLUMN tenant_id TEXT;  -- nullable，NULL=无租户单站
CREATE INDEX IF NOT EXISTS ix_sites_tenant ON sites(tenant_id);
CREATE INDEX IF NOT EXISTS ix_tenants_slug ON tenants(slug);
```

幂等：`CREATE TABLE IF NOT EXISTS` + `ALTER ADD COLUMN`（迁移器护栏）+ `CREATE INDEX IF NOT EXISTS`。

### 2. Tenants 类（Repo.php）

```php
final class Tenants {
    public static function all(): array
    public static function get(string $id): array        // 404 TENANT_NOT_FOUND
    public static function bySlug(string $slug): ?array
    public static function create(string $slug, string $name): array  // slug 唯一校验
    public static function update(string $id, array $data): array    // name/status
    public static function setStatus(string $id, string $status): array
}
```

`Sites::ofTenant(string $tenantId): array` 返回该租户下 active 站点。

### 3. 路由 /tenant/{slug}/**

`public/index.php` 在 `$reserved` 前加 `/tenant` 保留前缀：

```php
if (preg_match('#^/tenant/([a-z0-9-]+)(/.*)?$#', $path, $m)) {
    $tenant = Tenants::bySlug($m[1]);
    if (!$tenant || $tenant['status'] !== 'active') { Res::html('租户不存在或已停用', 404); exit; }
    $rest = $m[2] ?? '/';
    if (str_starts_with($rest, '/admin')) {
        Admin::tenantDispatch($tenant, $rest);  // 租户后台
        exit;
    }
    PublicSite::renderInTenant($tenant, $rest); // 租户前台
    exit;
}
```

`SiteContext::byHost` 增强：请求带 `/tenant/{slug}` 前缀时优先 `sites.tenant_id = ?`，否则域名（兼容）。

### 4. 后台租户管理

- 路由 `/admin/tenants`（列表）/ `/admin/tenants/new`（建）/ `/admin/tenants/{id}`（编/停用）
- `views/pages/tenants.php`：列表（slug/name/status/站点数）+ 表单
- `Auth::isTenantAdmin($userId, $tenantId)`：该用户在 `site_members` 是该租户任一站点 owner

### 5. 数据隔离

`Repo` 各查询经 site_id 时，若租户上下文（`/tenant/` 前缀或 `X-Tenant-Id` 头）加 `AND s.tenant_id = ?`；NULL 上下文行为不变。

## 兼容矩阵

| 场景 | sites.tenant_id | 访问 | 行为 |
|---|---|---|---|
| 无租户单站 | NULL | 域名 / /p/x | 原 byHost（零回归） |
| 租户站 | tenant_id | /tenant/acme/p/x | 租户内站点定位 |
| 租户站 | tenant_id | 域名（备用） | byHost 命中（若 domains 表有该站） |

## 风险

| 风险 | 缓解 |
|---|---|
| tenant_id NULL 兼容 | NULL = 无租户单站，走原 byHost，零回归 |
| 跨租户泄露 | Repo 统一 tenant_id 过滤，测试覆盖 |
| 站点 slug 叫 tenant | `/tenant` 保留前缀，slug 校验拒绝 `tenant` |
| 存量批量归租户 | 手工 UPDATE（Non-Goal 不做工具） |

## 测试

`tests/tenant_test.php`：
1. Tenants CRUD（create/get/bySlug/update/setStatus）
2. `/tenant/acme/admin` 解析租户 + 该租户站点
3. sites.tenant_id NULL 站点仍按域名访问（兼容）
4. 跨租户数据不可见（ofTenant 只返本租户）
5. 停用租户 → /tenant/x/ 404
6. 迁移 23 幂等（重复 ALTER 护栏）
