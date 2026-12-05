---
impetus_change: api-reports
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-06-api-reports
status: final
---

# 技术设计：/api/v1/reports（日报/文档接口）

> canonical spec = `openspec/changes/api-reports/specs/reports-api/spec.md`。

## 意图

在 anglercms `/api/v1`（Bearer PAT + Scope + `{code,message,request_id}`）上新增站点维度 markdown 报告接口，存 `reports` 表。

## 数据（迁移 017_reports.sql）

`reports(id TEXT PK, site_id, title, slug, content_md, size, sha256, created_at, updated_at)` + 唯一索引 `ux_reports_site_slug(site_id,slug)` + 列表索引 `ix_reports_site(site_id, created_at DESC)`。

## 鉴权

`Scope::ALL` 增 `reports:read`、`reports:write`；`Api::auth($scope)` 校验（admin 通吃）。

## 接口

- `POST /api/v1/reports`（reports:write）：`{title,slug?,content|content_md}` 或 multipart `file`；内容非空且 ≤2MB；slug 规范化；按 `(site_id,slug)` upsert（新 201/更新 200）；计算 size/sha256；`Audit::log('report.save')`；返回 `report{id,slug,title,size,sha256}`。
- `GET /api/v1/reports`（reports:read）：`limit(1..100,默认20)`/`offset`；`{total,items[]}`。
- `GET /api/v1/reports/{slug}`（reports:read）：404 if 缺；`?format=json` → JSON（含 content）；否则 `text/markdown; charset=utf-8` 输出 content；`?download=1` 附件。

## 路由

`POST /api/v1/reports`、`GET /api/v1/reports`、`GET /api/v1/reports/{slug}` → `Api::reportCreate|reportsList|reportGet`。

## 安全

Bearer+scope；错误走 HttpError→`{code,message,request_id}`；markdown 原样（不渲染 HTML）；slug 规范化。

## 测试

`tests/api_reports_test.php`：路由/方法/Scope/迁移 SQL/输出类型源码断言；回归现有。

## 权衡

DB 存储（markdown 小、列表简单、upsert 方便）；原样返回 markdown（调用方渲染、避免 XSS）。
