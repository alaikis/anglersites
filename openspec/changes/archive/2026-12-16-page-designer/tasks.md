# Tasks: page-designer

## 迁移
- [x] `migrations/28_page_designs.sql`：`page_designs` 表（id/site_id/slug/blocks_json/settings_json/status/_rev/created_at/updated_at/deleted_at）+ 索引

## PageDesign 类
- [x] `app/PageDesign.php`：`PageDesign::listOf/create/update/delete/get`（软删 + CAS _rev）
- [x] `PageDesign::normalizeDoc`：sections/columns/blocks 三层结构校验（section max 100，column 1-4，block max 300/section）
- [x] `PageDesign::render`：遍历 sections → columns → blocks，复用 `Blocks::renderBlock` + 16 组件 + 自由画布
- [x] `PageDesign::renderSection/renderColumn`：section 全宽容器 + columns 栅格（width 按 12 栅格分配 %）
- [x] 兼容：`sections` 为 null → 包一层单 section + 单 column；空 → 渲染空页不报错

## 后台
- [x] `Admin::pageDesigns`：列表页 + CRUD 路由（`/admin/s/{site}/page-designs`）
- [x] `views/pages/page_designs.php`：列表 + 新建/删除/启停
- [x] `Admin::pageDesignEdit`：`/admin/s/{site}/page-designs/{id}/edit` → `page_design_edit.php`
- [x] `views/pages/page_design_edit.php`：三栏画布（组件库 + section 嵌套画布 + 属性面板）
- [x] `public/assets/page_design.js`：section/columns 拖拽重排 + blocks 复用 blocks.js 沉浸机制

## 前台
- [x] `PublicSite::render` 加 `/design/{slug}` 路由（按 Host 定位站点，取 published 设计）
- [x] `public/index.php` 保留词加 `/design`
- [x] 渲染走 `PageDesign::render` 输出 body
- [x] noindex 门控（`settings_json.noindex` 可配）

## 全局样式
- [x] 设计器右侧「外观」tab：12 Templates SLOTS 控件 → 写 `settings_json.tokens`
- [x] `PageDesign::css` 生成 `:root{--t-*}` CSS（复用 `Templates::SLOTS`）

## 测试
- [x] `tests/page_design_test.php`：CRUD + CAS + 嵌套渲染 + 兼容 + 路由 + noindex + 自由画布（27 项）
- [x] 回归 `layout_test` / `i18n_test` / `menus_test`
