# Proposal: skills-doc-sync

## Problem

`Mcp.php` 的 `skills.md`（智能体接入说明）与工具清单未覆盖 1.1.101+ 新增能力：FTS5 全文搜索、多租户（tenant-prefix）、块布局画布（layout free 模式）。智能体按旧文档操作会漏用新能力。

## Goals

1. `skills.md` 工具清单补 `Search` 相关说明（内容可被 `/search` 全文检索，自动收录）
2. 第 1 节安装说明补多租户语境（`X-Tenant-Id` 头 / `/tenant/` 前缀下的 MCP 调用）
3. 第 4 节「正文写法」补块 `layout` 键（free 画布坐标 x/y/w/h/z）
4. 第 5 节模板 SOP 提及页面 layout 预设（若 template-layout 已落地）

## Non-Goals

- 不加新 MCP 工具（搜索/租户/布局都不暴露 MCP 写工具，符合「模板只改观感」边界）
- 不改 MCP 鉴权机制

## Scope

- `app/Controllers/Mcp.php`：`skillDoc` 方法（`{$tools}` 动态清单 + 第 3/4/5 节文案）
- `tests/mcp_agent_test.php`：断言 skills.md 含新能力关键词

## Success

- `curl /skills.md` 含「全文搜索」「租户」「layout / 画布」关键词
- MCP 工具清单不变（无新增），仅文档同步
- 智能体按新文档可正确使用搜索/租户/布局能力
