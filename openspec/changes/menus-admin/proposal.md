# Proposal: menus-admin

## Problem

前台导航当前 `Render::menu`（`Render.php:469`）是**自动**取「首页 + 前 5 个已发布 pages 条目」，无 menus 实体/管理页——不能自定义导航项（顺序/分组/外链/可见性/条件显示）。

## Goals

1. **menus 实体**：新表 `menus`（id, site_id, label, href, parent_id, sort, external, visible, conditions_json）+ 后台「导航」管理页
2. `Render::menu` 改读 menus 表：有则按 sort 渲染（含外链/分组/条件显示），空则回落自动（兼容）
3. **条件显示**：`conditions_json` 存 geo/登录态/设备条件（复用 `Conditions` 白名单），按访客上下文过滤菜单项
4. **快照/分身**：menus 项可作为 `variants.target=menu` + `target_ref=<menu_id>`，按条件出不同导航（复用 `Variants`/`Souls` 机制）

## Non-Goals

- 不做可视化拖拽排序（sort 字段 + 上下移按钮即可）
- 不做多导航方案（单站点一套 menus；多方案另开）

## Scope

- 迁移 `25_menus.sql`：`menus` 表 + 索引
- `Repo` 加 `Menus` 类（listOf/create/update/delete/setSort + conditions）
- `Render::menu` 改读 menus（空回落自动）
- 后台 `/admin/s/{site}/menus` 管理页 + `views/pages/menus.php`
- `Variants`：`TARGETS` 加 `menu`（快照/分身）
- 测试 `tests/menus_test.php`：CRUD + 渲染 + 条件过滤 + 快照/分身 + 兼容回落

## Success

- 后台「导航」页增删改查菜单项（顺序/外链/可见/条件）
- 前台导航按 sort 渲染，条件项按访客上下文过滤
- menus 项可按条件出不同导航（variants.target=menu）
- 无 menus 的站点 → 原自动导航（兼容零回归）
