# 任务：/api/v1/reports

- [x] **T1 迁移**
  - `migrations/017_reports.sql`：建 reports 表 + `(site_id,slug)` 唯一索引 + 列表索引。
  - 验收：迁移在旧库可应用；表/索引存在。

- [x] **T2 scope**
  - `Scope::ALL` 增加 `reports:read`、`reports:write`。
  - 验收：创建 PAT 时可选；Api::auth 可校验。

- [x] **T3 API 控制器 + 路由**
  - `Api::reportCreate`（upsert，201/200，校验/大小/sha）、`reportsList`（分页）、`reportGet`（markdown/json/download）。
  - `index.php` 注册 3 条路由。
  - 验收：`api_reports_test` 断言方法与路由；手动/部署验证 201/200/403/404/422。

- [x] **T4 测试与回归**
  - `tests/api_reports_test.php`：源码级（路由/Api 方法/Scope/迁移/报告输出）+ 迁移 SQL 断言。
  - 回归现有测试；`php -l`。

