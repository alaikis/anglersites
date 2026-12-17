# elementor-template-portability delta spec

## ADDED Requirements

### Requirement: 模板与文档 JSON 导出格式
系统 SHALL 提供 `anglersites.elementor/v1` 导出格式，包含 `format`、`version`、`exported_at`、`templates[]` 与 `page_designs[]`；模板项含 `kind/type/name/doc/settings/conditions/status/priority`，页设计项含 `name/slug/doc/settings`；导出 MUST NOT 包含站点密钥、令牌或用户敏感数据，媒体引用保留 `/media/{id}` 路径；支持单条、批量（ID 列表）与按 kind/type 筛选导出，后台以 JSON 文件下载且与 MCP 返回结构一致。

#### Scenario: 导出单模板
- **WHEN** 管理员导出某个 library 或 theme 模板
- **THEN** 返回合法 `anglersites.elementor/v1` JSON，包含该模板规范化后的 doc/settings/conditions 等字段且不含敏感信息

#### Scenario: 批量导出与筛选
- **WHEN** 按要求筛选或传入多个 ID 导出
- **THEN** 返回对应数量的条目，引用媒体 URL 保持 `/media/{id}` 不变

### Requirement: 导入校验与原子事务
系统 SHALL 提供模板/页设计 JSON 导入，输入可为上传 `.json` 文件或粘贴 JSON（体积 ≤ 2MB、条目数量上限内）；导入 MUST 校验 `format`、结构、kind/type 组合与上限，经 `ElementDocument`/条件/设置统一清洗；导入 MUST 在单一数据库事务中执行，任一致命校验/写入错误 MUST 回滚全部变更并返回逐项错误（index/target/path/message）与 warnings；成功导入 MUST 记录审计日志，模板默认以 draft 状态保存；写入 MUST 强制当前站点 `site_id` 并拒绝跨站引用或操作。

#### Scenario: 合法导入成功
- **WHEN** 管理员导入合法且体量在限制内的 JSON
- **THEN** 模板/页设计在当前站点按规则创建，返回创建数量与 warnings，并写入成功审计记录

#### Scenario: 非法或超限导入回滚
- **WHEN** 导入存在非法格式/结构、超限数量/体积或某条校验失败
- **THEN** 返回错误明细且数据库中不新增或不修改任何条目（事务回滚）

#### Scenario: 站点隔离
- **WHEN** 未授权用户或在不同站点上下文中导入/导出
- **THEN** 返回 401/403/404，无法读取或写入其他站点数据

### Requirement: 导入 ID 重映射与冲突策略
导入 MUST 支持 `mode=copy|overwrite`：`copy` 为模板生成新 ID、重映射所有节点 ID 并映射本批内 `template_ref` 引用（未在本批的引用保留并告警），页设计生成新 ID 且 slug 冲突自动追加后缀；`overwrite` 仅对显式匹配且 kind/type 一致的目标模板执行更新，须校验当前 `_rev` 并在冲突时失败，节点 ID 重新生成；条件、绑定、响应式样式与模板引用 MUST 在导入后保留并通过规范化。

#### Scenario: copy 往返与引用重映射
- **WHEN** 导出包含模板 A 与引用 A 的模板 B 后以 copy 模式导入另一站点
- **THEN** 导入后 A/B 均为新 ID，B 的 `template_ref` 指向新 A，文档结构与条件/绑定/响应式保留

#### Scenario: overwrite 更新与冲突
- **WHEN** 以 overwrite 模式导入并指定同站已有目标模板 ID
- **THEN** 无版本冲突时更新该模板并递增 `_rev`；版本冲突时返回错误并回滚，不覆盖线上内容
