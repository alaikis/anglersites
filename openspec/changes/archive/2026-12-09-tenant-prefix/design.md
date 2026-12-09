# Design: tenant-prefix

## 现状

| 层 | 位置 | 行为 |
|---|---|---|
| 站点 | `sites`（id, slug, status, rating, deployment_mode, geo_mode...） | 按域名经 `domains` 表定位 |
| 解析 | `Auth.php:306 SiteContext::byHost` | `domains.hostname = ?` 命中 active 站点 |
| 后台 | `/admin/s/{site_slug}` | 按站点 slug 路由，`site_members` 校验成员 |
| 路由 | `public/index.php:372` | `$reserved` 前缀 + 站点 slug 路由 |

无 `tenants` 表，无 `sites.tenant_id`，无 `/tenant/` 前缀。

## 方案

### 1. 迁移 `23_tenants.sql`

```sql
CREATE TABLE IF NOT EXISTS tenants (
    id           TEXT PRIMARY KEY,
    slug         TEXT NOT NULL UNIQUE,
    name         TEXT NOT NULL,
    status       TEXT NOT NULL DEFAULT 'active',
    created_at   TEXT NOT NULL,
    updated_at   TEXT NOT NULL
);
ALTER TABLE sites ADD COLUMN tenant_id TEXT;   -- 可空，NULL = 无租户单站
CREATE INDEX IF NOT EXISTS ix_sites_tenant ON sites(tenant_id);
CREATE INDEX IF NOT EXISTS ix_tenants_slug ON tenants(slug);
```

幂等：`CREATE TABLE IF NOT EXISTS` + `ALTER ADD COLUMN`（迁移器护栏已覆盖重复列）+ `CREATE INDEX IF NOT EXISTS`。

### 2. `Repo` 加 `Tenants` 类

```php
final class Tenants {
    public static function all(): array          // 列表
    public static function get(string $id): array // 单个
    public static function bySlug(string $slug): ?array
    public static function create(string $slug, string $name): array
    public static function update(string $id, array $data): array
    public static function setStatus(string $id, string $status): array
}
```

`Sites` 查询加 `tenant_id` 过滤辅助：`Sites::ofTenant(string $tenantId)` 返回该租户下站点。

### 3. 路由 `/tenant/{slug}/**`

`public/index.php`：

```php
if (preg_match('#^/tenant/([a-z0-9-]+)(/.*)?$#', $path, $m)) {
    $tenant = Tenants::bySlug($m[1]);
    if (!$tenant || $tenant['status'] !== 'active') { Res::html('租户不存在', 404); exit; }
    // 租户后台：/tenant/{slug}/admin/...
    if (str_starts_with($m[2] ?? '', '/admin')) {
        Admin::dispatch($tenant, substr($m[2], 0)); // 租户上下文后台
        exit;
    }
    // 租户前台：/tenant/{slug}/p/{...} 按该租户站点路由
    PublicSite::renderInTenant($tenant, $m[2]);
    exit;
}
```

`SiteContext::byHost` 增强：请求带 `/tenant/` 前缀时优先租户内站点（`sites.tenant_id = ?`），否则域名（兼容）。

### 4. 后台租户管理

- 路由 `/admin/tenants` → `Admin::tenants`（列表）
- `/admin/tenants/new` → 创建表单
- `/admin/tenants/{id}` → 编辑/停用
- `views/pages/tenants.php`：列表 + 表单（slug/name/status）
- 租户管理员：`Auth` 加 `isTenantAdmin($userId, $tenantId)`（经 `site_members` 该租户任一站点是 owner）

### 5. 数据隔离

`Repo` 各 `listOf`/`get` 经 `site_id` 查询时，若当前上下文是租户（`/tenant/` 前缀或 `X-Tenant-Id` 头），加 `AND s.tenant_id = ?`。无租户上下文（NULL）行为不变。

## 数据流

```
访客 /tenant/acme/p/articles/1
  → public/index.php 解析 /tenant/acme → Tenants::bySlug('acme')
  → 该租户站点（sites.tenant_id = acme.id）
  → PublicSite::renderInTenant → 站点路由

管理员 /tenant/acme/admin
  → Admin::dispatch($tenant, '/admin')
  → Auth::isTenantAdmin → 该租户站点后台列表
  → 数据按 tenant_id 过滤
```

## 风险

| 风险 | 缓解 |
|---|---|
| `sites.tenant_id` NULL 兼容 | NULL = 无租户单站，走原 byHost，零回归 |
| 跨租户数据泄露 | `Repo` 统一经 tenant_id 过滤，测试覆盖 |
| 路由前缀冲突（站点 slug 叫 tenant） | `/tenant/` 是保留前缀（加 `$reserved`），站点 slug 不能用 `tenant` |
| 存量站点批量归租户 | 手工 UPDATE，不做迁移工具（Non-Goal） |

## 测试

`tests/tenant_test.php`：
1. `Tenants::create/get/bySlug/update/setStatus` CRUD
2. `/tenant/acme/admin` 解析租户 + 该租户站点
3. `sites.tenant_id` NULL 站点仍按域名访问（兼容）
4. 跨租户数据不可见（`Sites::ofTenant` 只返本租户）
5. 停用租户 → `/tenant/x/` 404
6. 迁移 23 幂等（重复 ALTER 护栏）
