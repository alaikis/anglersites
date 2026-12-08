# Proposal: site-token-404

## Problem

渔夫建站（angaler-sites）后台「设置 → API 令牌」页的「创建令牌」与「吊销令牌」表单提交后报 404：

- 表单 action 拼写为 `/admin/s/{slug}/tokens` 与 `/admin/s/{slug}/tokens/{id}/revoke`
- 但路由注册在 `/admin/s/{site}/settings/tokens` 与 `/admin/s/{site}/settings/tokens/{id}/revoke`（`public/index.php:195-196`）
- 路径前缀不一致导致 POST 落到未注册路由，Router 兜底 404 页面

## Goals

1. 修复「创建令牌」表单：提交后 302 跳回 `/admin/s/{slug}/settings?token=...`，新令牌在 API 令牌面板一次性展示
2. 修复「吊销令牌」表单：提交后 302 跳回 `/admin/s/{slug}/settings`，提示「令牌已吊销」
3. 不引入新路由、不改权限模型；仅修正视图层路径拼写

## Non-Goals

- 不调整 PAT scope 模型（`Scope::ALL` 已含 `site:write`，模板修改本就可用）
- 不扩展 MCP 鉴权（PAT Bearer + HTTP Basic 现状保留；如需增强另开变更）
- 不改 `Auth::createPat` / `Auth::bearer` 行为
- 不做前端 JS 化（保留 PRG 表单流，与全站后台一致）

## Scope

- `views/pages/settings.php`：修正「创建令牌」「吊销令牌」两处表单 action
  - `action="<?= $base ?>/tokens"` → `action="<?= $base ?>/settings/tokens"`
  - `action="<?= $base ?>/tokens/{id}/revoke"` → `action="<?= $base ?>/settings/tokens/{id}/revoke"`
- 路由不变（`public/index.php:195-196` 已是正确路径）
- 控制器不变（`Admin::tokenCreate` / `Admin::tokenRevoke` 行为正确）

## Success

- 设置页 → API 令牌 tab → 创建令牌：成功 302，面板展示新令牌明文
- 设置页 → API 令牌 tab → 吊销令牌：成功 302，列表移除该令牌，提示「令牌已吊销」
- 全站其它 POST 表单不受影响（改动仅限 settings.php 两处 action 字符串）
