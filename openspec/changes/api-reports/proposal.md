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
