# Proposal: tenant-prefix

## Problem

单机 SaaS 多租户场景下，多个租户共享一份 angaler-sites 代码 + 单一数据库，但当前 `SiteContext::byHost` 仅按域名定位站点，**无租户维度隔离**：

1. 一个 SaaS 平台要服务 N 个租户（每个租户独立后台 + 独立数据），靠域名区分成本高（N 个域名/证书/解析）
2. 后台 `/admin` 无租户概念，登录用户只能看到自己 `site_members` 内的站点，无法管理「租户」这一层
3. 数据（`entries`/`media`/`settings`）按 `site_id` 隔离，但无 `tenant_id` 维度——跨租户的站点无法归组

对外「SaaS 多租户」需 **路径前缀 + 租户实体 + 后台租户管理**。

## Goals

1. **路径前缀路由**：`/tenant/{slug}/**` 前缀解析租户上下文，前缀内站点路由（`/tenant/acme/p/articles/1`）按该租户的站点定位
2. **租户实体**：新表 `tenants`（id, slug, name, status, created_at）+ `sites.tenant_id` 列（可空，兼容无租户单站）
3. **后台租户管理**：`/admin/tenants` 列表/创建/编辑/停用；租户成员经 `site_members` 关联（租户管理员可管该租户下所有站点）
4. **数据隔离**：所有 `Repo` 查询加 `tenant_id` 过滤（经 `sites.tenant_id` 传递），跨租户数据不可见
5. **兼容**：`sites.tenant_id` 为 NULL 的站点走原 `byHost` 域名定位（无租户单站不受影响）；无 `/tenant/` 前缀请求行为不变

## Non-Goals

- 不做租户订阅/计费/配额（仅隔离，无商业化）
- 不做租户级域名 CNAME 自动解析（仍手动配域名 → 站点）
- 不改前台 `PublicSite::render` 的非 `/tenant/` 路径行为
- 不做租户迁移工具（存量站点批量归租户由运维手工）

## Scope

- 迁移 `23_tenants.sql`：`tenants` 表 + `sites.tenant_id` 列（nullable）+ 索引 `ix_sites_tenant`
- `Repo`：`Tenants` 类（list/create/update/setStatus）+ `Sites` 加 `tenant_id` 过滤辅助
- `public/index.php`：`/tenant/{slug}/**` 前缀路由 → 解析租户 → 该租户下站点定位
- `SiteContext::byHost` 增强：优先按 `/tenant/` 前缀（若请求带），否则域名（兼容）
- 后台 `Admin::tenants` 路由 + `views/pages/tenants.php`（列表/表单）
- 登录/鉴权：`Auth` 租户管理员判定（`site_members` 跨该租户站点）
- 测试 `tests/tenant_test.php`：租户 CRUD + 前缀路由 + 数据隔离 + 兼容（tenant_id NULL）

## Success

- `/tenant/acme/admin` 进租户 acme 的后台，只见该租户站点
- 后台「租户」页可增删改查 + 停用租户
- `sites.tenant_id` NULL 的旧站点仍按域名正常访问（零回归）
- 跨租户数据不可见（`Repo` 查询 tenant_id 过滤）
