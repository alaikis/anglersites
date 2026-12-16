---
archived-with: 2026-12-16-page-designer
status: final
---
# page-designer Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** 整页可视化设计器——page_designs 表 + PageDesign 类 + 后台设计器画布 + section/columns 嵌套 + 前台 /design/{slug} 路由

**Architecture:** 独立 page_designs 表（站点级），blocks_json 存 section>columns>blocks 三层嵌套。渲染复用 Blocks::renderBlock（16 组件 + 自由画布 + 变体），section/columns 是 CSS 包装层。设计器 JS 基于 blocks.js 扩展。

**Tech Stack:** PHP 8.3 + SQLite FTS5（已有）+ 原生 JS（无框架）+ CSS 12 栅格

**Spec:** `docs/superpowers/specs/2026-12-16-page-designer-design.md`

## Global Constraints

- 不改现有 `entries._blocks` / `portableText` / 模板骨架 / 16 组件渲染
- `page_design.js` 基于 `blocks.js` 扩展，IIFE 隔离作用域
- section max 100，column width 1-4，block max 300/section
- 窄屏（≤640px）column 堆叠 + free blocks 回 static（纯 CSS）
- 前台 `/design/{slug}` 独立路由，不影响现有 `/post`/`/`

## Review Focus

- `sections` 为 null/空 → 渲染空页不报错（不 500）
- 旧数据无 section 概念 → 自动包一层单 section + 单 column
- section 内 block `layout.mode='free'` → section 容器 position:relative + min-height 计算
- `settings_json.tokens` 改 12 SLOTS → 生成 `:root{--t-*}` CSS（复用 Templates::css）
- 前台 `/design/{slug}` 无匹配 → 404（不回落 `/`）

---

### Task 1: 迁移 28 + PageDesign 类（CRUD + normalizeDoc）

**Files:**
- Create: `migrations/28_page_designs.sql`
- Create: `app/PageDesign.php`
- Test: `tests/page_design_test.php`

**Interfaces:**
- Produces: `PageDesign::listOf(siteId)`, `PageDesign::get(id)`, `PageDesign::create(siteId, slug, name)`, `PageDesign::update(id, data, rev)`, `PageDesign::delete(id)`, `PageDesign::normalizeDoc(doc)`, `PageDesign::render(doc, siteId)`

- [ ] **Step 1: 写迁移 28**

`migrations/28_page_designs.sql`：
```sql
CREATE TABLE IF NOT EXISTS page_designs (
  id            TEXT PRIMARY KEY,
  site_id       TEXT NOT NULL,
  slug          TEXT NOT NULL,
  name          TEXT NOT NULL DEFAULT '',
  blocks_json   TEXT NOT NULL DEFAULT '{}',
  settings_json TEXT NOT NULL DEFAULT '{}',
  status        TEXT NOT NULL DEFAULT 'draft',
  _rev          INTEGER NOT NULL DEFAULT 1,
  created_at    TEXT NOT NULL,
  updated_at    TEXT NOT NULL,
  deleted_at    TEXT
);
CREATE INDEX IF NOT EXISTS ix_page_designs_site ON page_designs(site_id);
CREATE UNIQUE INDEX IF NOT EXISTS ux_page_designs_slug ON page_designs(site_id, slug) WHERE deleted_at IS NULL;
```

- [ ] **Step 2: 写 PageDesign 类**

`app/PageDesign.php`（~200 行）：
- `listOf(string $siteId): array` — `SELECT * FROM page_designs WHERE site_id=? AND deleted_at IS NULL ORDER BY updated_at DESC`
- `get(string $id): ?array` — `SELECT * WHERE id=? AND deleted_at IS NULL`
- `create(string $siteId, string $slug, string $name): array` — 生成 `pd_` + 12 hex，写库
- `update(string $id, array $data, int $rev): array` — CAS `WHERE _rev=?`，失败抛 409
- `delete(string $id): void` — 软删 `deleted_at`
- `normalizeDoc(array $doc): array` — 校验 sections（max 100）→ columns（width 1-4）→ blocks（max 300/section，复用 `Blocks::normalize`），兼容 `sections` 为 null → 包单 section
- `render(array $doc, string $siteId): string` — 遍历 sections → columns → blocks，复用 `Blocks::renderBlock`，section 设 `bg`/`padding`/`max-width`，column 按 12 栅格 % 宽度

- [ ] **Step 3: 写测试 page_design_test.php**

```php
// 1. CRUD + CAS + 软删
// 2. normalizeDoc：3 层结构 / sections=null 兼容 / 超 100 section 抛 422 / column width>4 抛 422
// 3. render：section 设 bg/padding / column 宽度 % / 16 组件渲染
// 4. 空 sections 渲染空页
```

- [ ] **Step 4: 运行测试**

`php tests/page_design_test.php` → 全部 PASS

### Task 2: 全局样式（settings_json.tokens → :root{--t-*} CSS）

**Files:**
- Modify: `app/PageDesign.php`（加 `css(array $settings): string` 方法）
- Test: `tests/page_design_test.php`（追加 token CSS 测试）

**Interfaces:**
- Consumes: `Templates::SLOTS`（12 token 定义）
- Produces: `PageDesign::css(array $settings): string` — 从 `settings.tokens` 生成 `:root{--t-accent:...;...}` CSS

- [ ] **Step 1: 写 PageDesign::css 方法**

复用 `Templates::css` 的 token→CSS 逻辑（`Templates.php:310-353`），输入 `settings.tokens`（12 键），输出 `:root{--t-*}` 内联 CSS 字符串。无 token → 空字符串。

- [ ] **Step 2: 追加测试**

```php
// css：12 token 全设 → 12 个 --t-* 变量 / 空 token → 空串 / 部分 token → 部分变量
```

### Task 3: 后台管理（列表 + CRUD + 编辑路由）

**Files:**
- Modify: `app/Controllers/Admin.php`（加 `pageDesigns`/`pageDesignCreate`/`pageDesignDelete`/`pageDesignStatus`/`pageDesignEdit` handler）
- Create: `views/pages/page_designs.php`（列表页）
- Modify: `public/index.php`（加后台路由 `/admin/s/{site}/page-designs`）

**Interfaces:**
- Consumes: `PageDesign::listOf/create/delete/get/update`
- Produces: `Admin::pageDesigns(array $args)` + `Admin::pageDesignEdit(array $args)`

- [ ] **Step 1: 加后台路由 + Admin handler**

`public/index.php` 加路由：
```
/admin/s/{site}/page-designs → Admin::pageDesigns
/admin/s/{site}/page-designs/{id}/edit → Admin::pageDesignEdit
POST /admin/s/{site}/page-designs → Admin::pageDesignCreate
```

`Admin::pageDesigns`：列表页（`Views::admin('page_designs', [...])`）
`Admin::pageDesignEdit`：设计器画布页（`Views::admin('page_design_edit', [...])`）

- [ ] **Step 2: 写列表页 views/pages/page_designs.php**

复用 `views/pages/entries.php` 模式：`.page-head` + 列表 + 新建表单 + 删除/启停按钮

### Task 4: 设计器画布（section/columns 嵌套 + 组件库）

**Files:**
- Create: `views/pages/page_design_edit.php`
- Create: `public/assets/page_design.js`
- Modify: `public/assets/app.css`（加 `.pd-*` 设计器样式）

**Interfaces:**
- Consumes: `PageDesign::get/normalizeDoc/render` + `Blocks::grouped/defs` + `templates SLOTS`
- Produces: 设计器画布 DOM（`.pd-canvas` → section > columns > blocks）

- [ ] **Step 1: 写设计器画布 view**

`views/pages/page_design_edit.php`（~400 行）：
- 三栏布局（复用 `entry_blocks.php` 的 grid 结构）
- 左：组件库（`Blocks::grouped()` + `section`/`column` 结构组件）
- 中：`#pd-canvas` section > columns > blocks 嵌套画布
- 右：`#pd-props` 属性面板（section/column/block 切换 + 外观 tab）
- `window.__PD` JSON 配置（预览 URL / site / csrf / saveUrl）
- 加载 `page_design.js`

- [ ] **Step 2: 写 page_design.js**

`public/assets/page_design.js`（~600 行，IIFE 基于 blocks.js 扩展）：
- section 拖拽重排（HTML5 DnD）
- column 内 blocks 拖拽（复用 blocks.js `enableDrag` 逻辑）
- 新增 section/column 按钮
- 自由画布 + 缩放/平移（复用 blocks.js 沉浸机制）
- 全屏模式（复用 blocks.js）
- 属性面板：选中 section → settings；选中 column → width；选中 block → fields/style/layout；「外观」tab → 12 token

- [ ] **Step 3: 加 .pd-* CSS**

`public/assets/app.css` 追加 section/columns 栅格 + 设计器画布样式

### Task 5: 前台路由 /design/{slug} + 渲染

**Files:**
- Modify: `app/Controllers/PublicSite.php`（加 `/design/{slug}` 分支）
- Modify: `public/index.php`（保留词加 `/design`）
- Test: `tests/page_design_test.php`（追加路由测试）

**Interfaces:**
- Consumes: `PageDesign::get/render/css`
- Produces: 前台 `/design/{slug}` 页面

- [ ] **Step 1: 加前台路由**

`PublicSite::render` 加分支：`/design/{slug}` → 取 `page_designs` 中 `status='published'` + `slug` 匹配 → `PageDesign::render` → `Views::render('site', [...])`

`public/index.php` 保留词加 `/design`

- [ ] **Step 2: 追加路由测试**

```php
// /design/{slug} 200 / 404（无匹配）/ noindex 门控 / 渲染含 section/columns
```

### Task 6: 集成测试 + 回归

**Files:**
- Test: `tests/page_design_test.php`（补全）

- [ ] **Step 1: 补全测试**

追加：section 内 16 组件渲染 / 自由画布 section 内生效 / 窄屏 column 堆叠 / 全局样式 token CSS

- [ ] **Step 2: 回归测试**

`php tests/migrate_test.php` / `php tests/layout_test.php` / `php tests/i18n_test.php` / `php tests/menus_test.php` → 全部 PASS

- [ ] **Step 3: 全量验证**

`bash scripts/verify.sh 8100` → VERIFY PASSED

## 提交策略

所有任务完成后，通过 Implementation Review Window 确认，一次性 build commit：
```
feat(page): 整页可视化设计器（page_designs + section/columns 嵌套 + 设计器画布）
```
