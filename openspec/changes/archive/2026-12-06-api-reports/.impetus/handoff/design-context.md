# Impetus Design Handoff

- Change: api-reports
- Phase: design
- Mode: compact
- Context hash: c2fc243d15dff772951deab6dc5fed3ba00a66b2959043b2c107d9e03397bfb2

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/api-reports/proposal.md

- Source: openspec/changes/api-reports/proposal.md
- Lines: 1-38
- SHA256: ef511df9ca95a6e77aa30308014e724caf159c740edee3a5623585cf6c763a4c

```md
# 提案：/api/v1/reports（日报/文档接口）

## 背景

调用 `POST/GET /api/v1/reports...` 返回 `{"code":"NOT_FOUND","message":"接口不存在"}`——anglercms `/api/v1` 没有"日报/文档"类接口。需要一个站点维度的 markdown 报告存取接口（如 `fb_group_..._daily_report.md` 这类日报）。

## 目标

新增 `/api/v1/reports`（Bearer PAT + scope `reports:read/write`）：
- `POST /api/v1/reports`：创建/更新 markdown（`{title,slug?,content}`，或 `multipart file`），按 `slug` upsert。
- `GET /api/v1/reports`：列表（分页 `limit/offset`）。
- `GET /api/v1/reports/{slug}`：返回 `text/markdown`（`?download=1` 附件；`?format=json` 返回 JSON）。

## 非目标

- 不做富文本/二进制报告（仅 markdown 文本）。
- 不做跨站点全局报告（绑定 token 的站点）。
- 不引入对象存储（存 DB）。

## 方案要点

- 迁移 `017_reports.sql`：`reports(id,site_id,title,slug,content_md,size,sha256,created_at,updated_at)` + 唯一索引 `(site_id,slug)`。
- `Scope::ALL` 增加 `reports:read/reports:write`。
- `Api` 新增 `reportCreate/reportsList/reportGet`；路由注册到 `index.php`。
- 安全：Bearer+scope；写入 `Audit::log`；内容大小上限 2MB；slug 规范化。

## 影响

- **DB**：新增 reports 表（迁移 017，向后兼容）。
- **路由/控制器**：3 条 `/api/v1/reports*`。
- **鉴权**：新增 scope（创建 PAT 时可选）。

## 验收

- 带 `reports:write` 的 token POST 创建 → 201，重复 slug 更新 → 200。
- 带 `reports:read` GET 列表与 `GET /{slug}`（markdown / json / download）正常。
- 缺少 scope → 403；不存在 slug → 404；内容为空/超大 → 422。
- 迁移可在旧库应用；全量测试通过。
```

## openspec/changes/api-reports/design.md

- Source: openspec/changes/api-reports/design.md
- Lines: 1-58
- SHA256: 5283c4b73c79fb7fe1911dd0e47b47b4e1892c2ed38bf8babab217eae4e64505

```md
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
```

## openspec/changes/api-reports/tasks.md

- Source: openspec/changes/api-reports/tasks.md
- Lines: 1-18
- SHA256: 14dc48803395b4fcf5505e1c789847b73ca5250575ce591ca73653e7f331f6d0

```md
# 任务：/api/v1/reports

- [ ] **T1 迁移**
  - `migrations/017_reports.sql`：建 reports 表 + `(site_id,slug)` 唯一索引 + 列表索引。
  - 验收：迁移在旧库可应用；表/索引存在。

- [ ] **T2 scope**
  - `Scope::ALL` 增加 `reports:read`、`reports:write`。
  - 验收：创建 PAT 时可选；Api::auth 可校验。

- [ ] **T3 API 控制器 + 路由**
  - `Api::reportCreate`（upsert，201/200，校验/大小/sha）、`reportsList`（分页）、`reportGet`（markdown/json/download）。
  - `index.php` 注册 3 条路由。
  - 验收：`api_reports_test` 断言方法与路由；手动/部署验证 201/200/403/404/422。

- [ ] **T4 测试与回归**
  - `tests/api_reports_test.php`：源码级（路由/Api 方法/Scope/迁移/报告输出）+ 迁移 SQL 断言。
  - 回归现有测试；`php -l`。
```

## openspec/changes/api-reports/specs/reports-api/spec.md

- Source: openspec/changes/api-reports/specs/reports-api/spec.md
- Lines: 1-41
- SHA256: 0c852faafdd78f835eea99cb86eceae030a7a836bed75a7e4c553b9cbe3d7b18

```md
# reports-api delta spec

## ADDED Requirements

### Requirement: 报告创建/更新接口
系统 SHALL 提供 `POST /api/v1/reports`（需 `reports:write`），接受 markdown 内容（JSON `{title,slug?,content}` 或 multipart `file`），按 `(site_id, slug)` 创建或更新报告；内容为空或超大 MUST 拒绝（422）。

#### Scenario: 创建新报告
- **WHEN** 带 `reports:write` 的 token 提交非空内容
- **THEN** 创建报告并返回 201 与 `report{id,slug,title,size,sha256}`

#### Scenario: 同 slug 覆盖
- **WHEN** 对已存在 slug 再次提交
- **THEN** 更新该报告并返回 200

#### Scenario: 空内容被拒
- **WHEN** 提交内容为空
- **THEN** 返回 422

### Requirement: 报告列表与读取接口
系统 SHALL 提供 `GET /api/v1/reports`（分页）与 `GET /api/v1/reports/{slug}`（返回 markdown，可 download/json），均需 `reports:read`。

#### Scenario: 读取 markdown
- **WHEN** 请求 `GET /api/v1/reports/{slug}`
- **THEN** 返回 `text/markdown` 内容
- **AND** `?format=json` 时返回 JSON

#### Scenario: 不存在返回 404
- **WHEN** 请求不存在的 slug
- **THEN** 返回 404 NOT_FOUND

### Requirement: 鉴权与站点隔离
接口 MUST 通过 Bearer PAT 鉴权并校验 scope；报告 MUST 按 token 绑定站点隔离，缺失 scope 返回 403。

#### Scenario: 缺少 scope
- **WHEN** token 无 `reports:read/write` 调用对应接口
- **THEN** 返回 403 INSUFFICIENT_SCOPE

#### Scenario: 站点隔离
- **WHEN** 站点 A 的 token 读取 slug
- **THEN** 只能访问站点 A 的报告
```

