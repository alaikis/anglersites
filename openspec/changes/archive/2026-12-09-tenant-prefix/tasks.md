# Tasks: tenant-prefix

## 迁移
- [x] `migrations/23_tenants.sql`：`tenants` 表 + `sites.tenant_id`（nullable）+ 索引 `ix_sites_tenant` / `ix_tenants_slug`

## Repo
- [x] `Repo.php` 加 `Tenants` 类（all/get/bySlug/create/update/setStatus）+ `Tenants::sitesOf`
- [x] `Sites` 租户归属经 `sites.tenant_id`（`Tenants::sitesOf` 覆盖）

## 路由
- [x] `public/index.php` 加 `/tenant/{slug}/**` 前缀路由（解析租户 → 租户后台 / 租户前台）
- [x] `$reserved` 加 `tenant` 保留前缀
- [x] `PublicSite::renderInTenant`（租户内站点渲染）

## 后台
- [x] `Admin::tenants` 路由（列表/新建/编辑/停用）
- [x] `Admin::tenantDispatch`（/tenant/{slug}/admin → 租户后台）
- [x] `views/pages/tenants.php`：列表 + 表单
- [x] `Auth` 租户管理员判定经 `tenantDashboard` 的 site_members owner 校验

## 数据隔离
- [x] `Tenants::sitesOf` 经 tenant_id 过滤（租户上下文只返本租户站点）

## 测试
- [x] `tests/tenant_test.php`：租户 CRUD + 归属 + 数据隔离 + 停用 + 迁移 23 幂等（16/16）
- [x] `php -l` 全部改动文件
- [x] `php tests/tenant_test.php` 通过
- [x] 回归 `migrate_test` 34/34 + `app_isolation_test` 18/18 + `fts_test` 14/14
