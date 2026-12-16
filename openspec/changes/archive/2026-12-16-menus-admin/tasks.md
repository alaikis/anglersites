# Tasks: menus-admin

## 迁移
- [x] `migrations/25_menus.sql`：`menus` 表（label/href/parent/sort/external/visible/conditions_json）+ 索引

## 数据层
- [x] `Menus::listOf/allOf/create/update/delete`（软删 `deleted_at`）
- [x] `Menus::filterByContext`：按访问条件过滤菜单项

## 渲染
- [x] `Render::menu` 改读 `menus`（有则按 sort + 条件过滤，含外链/分组；空回落自动 pages，兼容零回归）

## 后台
- [x] `Admin::menus` 路由 + 管理页 `views/pages/menus.php`（CRUD + 条件编辑）

## 快照/分身
- [x] `Variants::TARGETS` 加 `menu`（按条件出不同导航）

## 测试
- [x] `tests/menus_test.php`：CRUD + 条件过滤 + 快照/分身 + 兼容回落（11/11）
- [x] 回归 `migrate_test`（34/34）
