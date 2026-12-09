-- 25_menus.sql：前台导航菜单管理（menus 表 + 索引）
-- 站点导航项：label/href/parent/sort/external/visible/conditions_json。
-- Render::menu 改读 menus（有则按 sort 渲染，含外链/分组/条件显示；空则回落自动取 pages 前 5，兼容零回归）。
-- 条件显示：conditions_json 存 geo/登录态/设备条件（复用 Conditions 白名单）。
-- 快照/分身：menus 项可作 variants.target=menu + target_ref=<menu_id>（Variants::TARGETS 加 menu）。
--
-- 幂等：CREATE TABLE IF NOT EXISTS + CREATE INDEX IF NOT EXISTS。

CREATE TABLE IF NOT EXISTS menus (
    id              TEXT PRIMARY KEY,
    site_id         TEXT NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    label           TEXT NOT NULL,
    href            TEXT NOT NULL DEFAULT '',
    parent_id       TEXT,
    sort            INTEGER NOT NULL DEFAULT 0,
    external        INTEGER NOT NULL DEFAULT 0,
    visible         INTEGER NOT NULL DEFAULT 1,
    conditions_json TEXT NOT NULL DEFAULT '[]',
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_menus_site ON menus(site_id, sort);
CREATE INDEX IF NOT EXISTS ix_menus_parent ON menus(parent_id);
