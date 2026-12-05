# 设计：/api/v1/reports

## 总体

在现有 `/api/v1`（Bearer PAT + `Scope` + `{code,message,request_id}` 错误包）框架上，新增站点维度 markdown 报告接口，存 `reports` 表。

## 数据

迁移 `017_reports.sql`：
```sql
CREATE TABLE IF NOT EXISTS reports (
  id TEXT PRIMARY KEY, site_id TEXT NOT NULL, title TEXT NOT NULL DEFAULT '',
  slug TEXT NOT NULL, content_md TEXT NOT NULL, size INTEGER NOT NULL DEFAULT 0,
  sha256 TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_reports_site_slug ON reports(site_id, slug);
CREATE INDEX IF NOT EXISTS ix_reports_site ON reports(site_id, created_at DESC);
```

## 鉴权

`Scope::ALL` 增加 `reports:read`、`reports:write`。`Api::auth($scope)` 校验；`admin` scope 通吃（既有逻辑）。

## 接口

- `POST /api/v1/reports`（`reports:write`）：
  - 入参：`title`、`slug?`、`content`（或 `content_md`），或 multipart `file`（读取 tmp 内容）。
  - 校验：内容非空、≤2MB；`slug = Str::slug($slug ?: $title)`（空则 `report-<time>`）。
  - 按 `(site_id,slug)` upsert：存在→`Db::update`（200），否则 `Db::insert`（201）。
  - 计算 `size`/`sha256`；`Audit::log('report.save',...)`；返回 `{ok,report:{id,slug,title,size,sha256}}`。
- `GET /api/v1/reports`（`reports:read`）：`limit(1..100,默认20)`/`offset`；返回 `{total,items:[{id,slug,title,size,created_at,updated_at}]}`。
- `GET /api/v1/reports/{slug}`（`reports:read`）：
  - 不存在→404 `NOT_FOUND`。
  - `?format=json` → `{report:{...,content}}`。
  - 否则 `Content-Type: text/markdown; charset=utf-8` 输出 `content_md`；`?download=1` 加 `Content-Disposition: attachment`。

## 路由（index.php）

```
$r->post('/api/v1/reports', [Api::class, 'reportCreate']);
$r->get('/api/v1/reports', [Api::class, 'reportsList']);
$r->get('/api/v1/reports/{slug}', [Api::class, 'reportGet']);
```

## 安全

- Bearer+scope；错误统一 `{code,message,request_id}`（HttpError 机制）。
- 大小上限、slug 规范化（防路径/注入）；markdown 原样返回（`text/markdown`，非 HTML 渲染）。

## 测试

- `tests/api_reports_test.php`（源码级 + 迁移 SQL 校验）：路由注册、Api 方法存在、Scope 含 reports:*、迁移含 reports 表与唯一索引、reportCreate 用 reports:write、reportGet 返回 text/markdown。
- 回归：现有测试全绿；迁移在旧库可应用（部署时 migrate 验证）。

## 权衡

- 存 DB（非对象存储）：markdown 文本小、检索/列表简单；upsert 便于每日同 slug 覆盖。
- 原样返回 markdown（不做 HTML 渲染）：调用方自行渲染，避免 XSS 面。
