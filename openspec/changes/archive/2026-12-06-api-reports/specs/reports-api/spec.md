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
