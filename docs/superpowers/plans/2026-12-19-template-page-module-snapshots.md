# 模块级快照/恢复（template / page_design / entry_blocks）

## 目标
按建议实施「Elementor 模块级快照/恢复」：扩展 `element_revisions.target_ref`，新增节点查找/替换 helper、`snapshotModule` / `restoreModule` / `listModuleRevisions`，以及 3 个 MCP 工具。

## 改动清单

### 迁移
- `migrations/30_element_revisions_target_ref.sql`：给 `element_revisions` 加 `target_ref TEXT NOT NULL DEFAULT ''` 与复合索引。已执行 `php bin/migrate.php --if-pending`。

### 服务
- `app/ElementRevisions.php`
  - `record(..., string $targetRef = '')` 增加 `target_ref` 维度；`KEEP=20` 按「目标 + 节点」维度计算。
  - `listFor(..., string $targetRef = '')` 可按节点过滤。
  - `find(..., string $targetRef = '')` 可按节点过滤。
  - 新增 `cleanTargetRef()`：节点 ID 清洗（字母/数字/下划线/连字符，长度 ≤64）。
- `app/ElementDocument.php`
  - `findNodeById($doc, $id)`：在 v2 文档或扁平 `entries._blocks` 里按 `sec_/col_/blk_/el_` 节点 ID 查找，返回 `{node, path}`；支持 container / loop 递归与 loop `empty_blocks`。
  - `replaceNodeById(&$doc, $id, $newNode)`：按 path 原地替换节点。
  - `nodePayloadById($doc, $id)`：快照包装 `{node, node_id}`。
- `app/ElementTemplates.php`
  - `snapshotModule($siteId, $templateId, $nodeId, $label)`：写 `target_ref=$nodeId` 修订，不递增 `_rev`。
  - `restoreModule($siteId, $templateId, $revisionId, $nodeId)`：取快照节点 → 替换当前 doc → CAS `update` → 产生新全量修订。
  - `listModuleRevisions($siteId, $templateId, $nodeId='')`。
- `app/PageDesign.php`：同上的 `snapshotModule` / `restoreModule` / `listModuleRevisions`。

### MCP 工具（`app/Controllers/Mcp.php`）
- `element_module_snapshot`（`site:write`）：`target_type`/`target_id`/`node_id` 必填，`label` 可选。
- `element_snapshots_list`（`site:read`）：`target_type`/`target_id` 必填，`target_ref` 可选（`''` 看全部，含全量 + 各节点）。
- `element_snapshot_restore`（`site:write`）：`target_type`/`target_id`/`revision_id` 必填，`target_ref` 可选（传则模块恢复，不传则全量恢复）。
- `entry_blocks` 目标通过 `Blocks::saveDocument` + `ElementRevisions` 走 CAS。

### 兼容
- `app/Controllers/Admin.php`：现有 `listFor` / `find` 全量快照调用显式传 `''`，避免把模块修订混入全量列表。

## 测试
- `tests/elementor_template_test.php`：新增 §21 模板模块快照/恢复、§22 PageDesign 模块快照/恢复、§23 条目正文模块快照/恢复（`Blocks` + `ElementRevisions`）。
- `tests/elementor_mcp_test.php`：`tools/list` 校验新增 3 工具存在 + schema 必需字段；§5.1 走 live server 验证模板模块快照→改 doc→模块恢复还原；条目节点快照。
- `tests/mcp_agent_test.php`：源码级断言（含此前任务已加的媒体/广告/资产/响应槽工具 + `storeContent`），本次未新增断言（MCP 新工具已覆盖在 elementor_mcp_test 的 live 路径）。

## 结果
- `php bin/migrate.php --if-pending`：apply `30_element_revisions_target_ref.sql`，列 `target_ref TEXT dflt=''`。
- `php -l` 全部改动文件：通过。
- `php tests/elementor_template_test.php`：120 通过 / 0 失败。
- `php tests/elementor_mcp_test.php http://127.0.0.1:8199`：60 通过 / 0 失败。
- `php tests/elementor_document_test.php`：46 通过；`php tests/blocks_test.php`：33 通过；`php tests/mcp_agent_test.php`：24 通过。
- `php tests/elementor_binding_test.php`：31 通过；`php tests/elementor_import_export_test.php`：42 通过。
- `php tests/elementor_editor_test.php`：75 通过 / 90 失败——经基线对照（stash 我的改动后重跑）确认 90 项失败为环境/基线既有失败，非本次改动引入。

## 边界
- 仅本地交付，不 deploy / 不 push。`VERSION` 仍为 1.1.158（前一任务已 bump，未提交）。
- 条目正文模块恢复走 `Blocks::saveDocument`（CAS `entries.rev`），产生 `restore_module` 全量修订；全量恢复走 `restore`。
- 节点 ID 未命中 / 节点已不在 doc 中 → 404 / 409。
