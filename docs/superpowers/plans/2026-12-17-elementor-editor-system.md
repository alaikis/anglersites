---
change: elementor-editor-system
design-doc: docs/superpowers/specs/2026-12-17-elementor-editor-system-design.md
base-ref: 1ff028412734134bdfab42e70227acb33b3c2f06
archived-with: 2026-12-17-elementor-editor-system
---

# Elementor 编辑器体系（内容 + 模板）Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use `- [ ]` syntax for tracking.

**Goal:** 在 anglercms 增量落地统一 Elementor 式文档模型、渲染器与可视化编辑器，并补齐模板库、主题模板与显示条件、全局令牌、动态绑定/loop、模板导入导出、修订、MCP 与文档，迁移并删除旧编辑器。

**Architecture:** 文档 v2 兼容扩展现有 `page_designs`（sections/columns/blocks + container/template_ref/loop），`entries._blocks` 经适配器保持扁平存储；新增 `element_templates` 与通用 `element_revisions` 表；`ElementRenderer` 复用 16 组件/`Blocks::renderBlock`/`Conditions`/`Variants`/`TemplateTags`；统一编辑器用 PHP 首屏渲染 + 同源防抖片段刷新，原生 JS 无构建链。

**Tech Stack:** PHP 8 + SQLite、服务端渲染视图、原生 HTML/CSS/JS、现有 `tests/*.php` 脚本与 `scripts/verify.sh`。

**Spec:** `docs/superpowers/specs/2026-12-17-elementor-editor-system-design.md`；delta specs 位于 `openspec/changes/elementor-editor-system/specs/`；`tasks.md` 为进度清单。

## Global Constraints

- 不引入前端框架/打包链；后台保持服务端渲染 `views/` + 原生 JS。
- 不改现有 `entries`/`page_designs`/`templates` 表结构与存量数据；迁移 `29_element_templates.sql` 仅新增表/索引且全部 `IF NOT EXISTS`。
- 所有输入经 `ElementDocument`/`Blocks`/`Conditions`/`DesignTokens` 服务端白名单清洗；输出经 `Str::h`/`Render::sanitizeHtml`/受控 CSS；禁止任意 CSS/JS 注入。
- 所有查询/写入必须带 `site_id` 站点隔离；后台写操作校验登录 + 站点权限 + CSRF（`Auth::assertCsrf`，支持 `_csrf` 字段或 `X-CSRF-Token` 头）+ `_rev`/`rev` CAS。
- 上限按 Design Doc：sections ≤100、每 section columns ≤4、每 blocks 列表 ≤300、文档总节点 ≤1000、container 嵌套 ≤3、template_ref 深度 ≤5、loop limit ≤50/offset ≤1000、entry 文档 ≤240000B、页设计/模板文档 ≤512000B、模板导入 ≤2MB、修订每目标保留 20 条、客户端撤销栈 50 步、画布片段刷新防抖约 250ms。
- 保留旧 URL：`/admin/s/{site}/page-designs/{id}/edit`、`/page-designs/home`、`/entries/{id}/blocks`、`/templates/{id}`、`/templates/new`；辅助能力（`/blocks/variants/*`、`/entries/{id}/blocks/ai*`、`/templates/preview`、`/templates/tags*`、`/preview/*`）保留。
- 旧编辑器文件在平价验收后删除：`public/assets/blocks.js`、`public/assets/page_design.js`、旧 `views/pages/template_edit.php`/`entry_blocks.php`/`page_design_edit.php`（以及核查后仅旧编辑器引用的 partial/CSS/路由）。
- 现有 `Render::entryBody` portableText/旧模板 body/`[[tag]]`/`/design/{slug}`/首页设计 `home`/i18n/合规门禁行为零回归；新测试全部接入 `scripts/verify.sh`。
- 本计划不包含按任务 commit；所有任务完成并通过实现审阅窗口后，按 `impetus/reference/commit-convention.md` 执行一次最终构建 commit（issue_id 为 null 时留在工作区由用户处理）。

## Review Focus

- 旧 `page_designs` 无 `version` 文档与旧 `entries._blocks` 经新模型规范化后渲染输出保持原有结构与语义（不是仅不报错）→ Task 1/3 测试。
- `template_ref` 循环/深嵌套/缺失/未发布模板与 `loop` 超大 limit/跨站集合/未发布条目必须安全降级且不泄漏数据 → Task 3/4 测试。
- 画布片段渲染/保存端点的 CSRF、权限、体积限制与 409 冲突不能静默覆盖；预览/渲染不写统计/审计 → Task 8/9/11 测试。
- 导入非法/超限/冲突 JSON 必须整批事务回滚，`copy` 模式 `template_ref` 重映射后仍指新模板，跨站不可写 → Task 7 测试。
- 旧编辑器删除后旧 URL 仍可打开新界面且变体/AI/整页预览/模板标签/站点主题编辑入口可用，且无引用残留旧 JS/旧表单 → Task 12 测试。

archived-with: 2026-12-17-elementor-editor-system
---

### Task 1: 迁移与统一文档模型（ElementDocument）

**Files:**
- Create: `migrations/29_element_templates.sql`
- Create: `app/ElementDocument.php`
- Test: `tests/elementor_document_test.php`

**Interfaces:**
- Produces: `ElementDocument::VERSION` (=2)、`normalizeDoc(mixed $raw, bool $entry = false): array`（返回 `['version'=>2,'sections'=>[]]`，超限抛 `HttpError(422)`）、`fromEntryBlocks(array $blocks): array`、`toEntryBlocks(array $doc): array`、`normalizeTemplateDoc(mixed $raw): array`、`cleanResponsive(mixed $raw): array`、`cleanBindings(string $widgetType, mixed $raw): array`、`cleanWhen(mixed $raw): mixed`、`newId(string $prefix): string`
- Consumes: `Blocks::defs()/normalize/cleanStyle/cleanPayload/safeUrl`、`Conditions::validate/matches`、`Str::h`、`HttpError`

- [ ] **Step 1: 写迁移文件** `migrations/29_element_templates.sql`：按 Design Doc §7 建 `element_templates` 与 `element_revisions` 表及索引，全部 `CREATE TABLE/INDEX IF NOT EXISTS`，文件头中文注释说明幂等与不改旧表。
- [ ] **Step 2: 写失败测试** `tests/elementor_document_test.php`（沿用 `ok()` 断言风格），至少覆盖：合法 v2 文档往返；旧 `{sections:[{id,settings,columns:[{id,width,blocks:[...]}]}]}` 补 `version:2`；`fromEntryBlocks`/`toEntryBlocks` 扁平数组往返保持 `id/type/data`；`container` 嵌套 ≤3 保留、>3 丢弃/报错；非法 `loop` 内嵌套 loop 被丢弃；未知组件/结构类型丢弃；`style` 非法 hex/越界数值裁剪；`responsive.tablet/mobile` 白名单清洗；`bindings` 非白名单 source/字段丢弃、未知 widget 字段丢弃；`when` 含机器判定字段被拒绝/丢弃；超节点数/字节上限抛 422。
- [ ] **Step 3: 运行测试确认失败** `php tests/elementor_document_test.php` → 预期因类不存在/断言失败。
- [ ] **Step 4: 实现 `app/ElementDocument.php`**：按上列接口完成 v2 规范化、entry 适配（入口 `entry=true` 限制单一 section/column，块内允许 container/template_ref/loop）、结构节点清洗（`container` settings 白名单、`loop` settings 白名单与禁嵌套、`template_ref` template_id 形态）、widget 复用 `Blocks::normalize` 并保留 `when/responsive/bindings`（清洗后再合并）、`cleanStyle` 使用 `Blocks::cleanStyle`、节点 ID 稳定（缺省生成合法前缀）、异常统一 `HttpError(422)`。
- [ ] **Step 5: 运行测试确认通过** `php tests/elementor_document_test.php` 且 `php -l app/ElementDocument.php`、`php -l migrations/29_element_templates.sql` 不适用（SQL 用 `php bin/migrate.php` 验证幂等跑两次）。

### Task 2: 全局样式令牌 DesignTokens

**Files:**
- Create: `app/DesignTokens.php`
- Modify: `app/Templates.php`（`css()` 兼容复用/保持旧输出）
- Test: `tests/elementor_tokens_test.php`

**Interfaces:**
- Produces: `DesignTokens::slots(): array`（保留 `Templates::SLOTS` 12 个键名/类型/默认值并扩展 `space`/`heading_font_size`/`small_font_size`/`shadow`）、`DesignTokens::defaults(): array`、`DesignTokens::sanitize(array $in, array $base = []): array`、`DesignTokens::resolve(string $siteId, array $docSettings = [], ?array $themeTokens = null): array`、`DesignTokens::css(array $tokens): string`
- Consumes: `Templates::SLOTS/defaults/active/sanitize/css`、`Settings::all`、`Str::h`

- [ ] **Step 1: 写失败测试** `tests/elementor_tokens_test.php`：`slots()` 含原 12 键与新键；`sanitize` 裁剪非法颜色/越界数值/未知枚举；`resolve` 按默认 < 主题模板 tokens < 站点 `settings.design.tokens` < 文档 `settings.tokens` 覆盖；未配置 `design.tokens` 时 resolve 与现有主题 tokens 一致；`css()` 输出 `:root{--t-*}` 且非法值不输出；`Templates::css` 旧调用输出仍含原有变量。
- [ ] **Step 2: 运行 `php tests/elementor_tokens_test.php`** → 预期失败。
- [ ] **Step 3: 实现 `app/DesignTokens.php` 与 `Templates::css` 兼容**；新令牌默认值不改变旧样式，所有 CSS 值来自清洗后的受控令牌。
- [ ] **Step 4: 运行测试通过** 并回归 `php tests/theme_default_test.php`（如存在）/`layout_test.php`。

### Task 3: 统一渲染器 ElementRenderer 与旧路径接入

**Files:**
- Create: `app/ElementRenderer.php`
- Modify: `app/PageDesign.php`（`normalizeDoc/render/css` 委托，签名兼容）、`app/Render.php`（`entryBody` 的 `_blocks` 路径走统一渲染器，保留 portableText 回退）、`app/Blocks.php`（如需保留 widget 新字段时只做兼容扩展）
- Test: `tests/elementor_render_test.php`

**Interfaces:**
- Produces: `ElementRenderer::render(array $doc, array $ctx, array $opts = []): string`、`ElementRenderer::renderResult(array $doc, array $ctx, array $opts = []): array`（`['html'=>string,'diagnostics'=>array]`）；`$opts`: `'mode'=>'page'|'entry'|'template'|'theme'`（默认 `page`）、`'editor'=>bool`；`$ctx` 键：`site`、`siteId`、`ctx`、`entry`、`loopItem`、`term`、`tokens`、`locale`
- Consumes: `ElementDocument::normalizeDoc/fromEntryBlocks`、`DesignTokens::resolve/css`、`Blocks::renderBlock/applyVariant/styleToCss/freeCss/freeDocHeight`、`Conditions::matches`、`ElementTemplates::find`（Task 5，先以可注入回调/静态调用占位并在 Task 5 切到真实服务）

- [ ] **Step 1: 写失败测试** `tests/elementor_render_test.php`：page 模式渲染 section/column/container 嵌套与 `data-el-id`；`style` 基础样式与 `responsive.tablet/mobile` 产出 `@media (max-width:1024px)`/`@media (max-width:640px)` 作用域 CSS；`when` 命中/跳过（含 `soul:`）；16 组件中至少 hero/heading/paragraph/image 在容器内渲染；entry 模式旧 `_blocks` 输出 `.blk-doc` 语义兼容（无新字段不产出响应式 CSS）；`template_ref` 内联渲染（先插入测试模板行到 `element_templates` 或使用测试替身）与缺失安全空输出；`page_designs` 旧文档经 `PageDesign::render` 结果结构兼容。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 实现 `app/ElementRenderer.php`**：按 Design Doc §8 递归渲染、受控 CSS 收集与输出、诊断收集；`PageDesign::render`/`normalizeDoc`/`css` 委托（`PageDesign::render` 保持旧签名与 `.pd-doc` 包装；`css` 用 `DesignTokens`/兼容旧令牌）；`Render::entryBody` 优先经 `ElementDocument::fromEntryBlocks` + `ElementRenderer`（`mode=entry`）并保留原 fallback。
- [ ] **Step 4: 运行新测试与回归** `php tests/elementor_render_test.php`、`php tests/page_design_test.php`、`php tests/home_design_test.php`、`php tests/blocks_render_test.php` 全部通过。

### Task 4: 动态绑定 ElementBindings 与 loop

**Files:**
- Create: `app/ElementBindings.php`
- Modify: `app/ElementRenderer.php`（绑定解析、loop 查询、loopItem 上下文、节点 when 顺序）
- Test: `tests/elementor_binding_test.php`

**Interfaces:**
- Produces: `ElementBindings::apply(array $block, array $ctx): array`（返回合并并清洗后的块，保留 `id/type/style/layout/when/responsive/bindings`）、`ElementBindings::resolveBinding(array $binding, array $ctx, mixed $fallback = null): mixed`；支持 `entry_field|site_field|term_field|token|template_tag`
- Consumes: `Blocks::defs/cleanPayload`、`DesignTokens::resolve`、`TemplateTags::expand/renderBody`、`Conditions::matches`、`Entries::publicList`/`Db`（loop 查询 site/locale/published/order/limit/offset）、`ElementRenderer` context

- [ ] **Step 1: 写失败测试** `tests/elementor_binding_test.php`：构造临时/测试站点+集合+条目；验证 `entry_field` 绑定取当前条目、loop 内取 loopItem、缺失回退字面值；`site_field`、`term_field`、`token`、`template_tag`；非法 source/key/保留键/跨站字段被丢弃；恶意 HTML/URL 经字段类型清洗；`loop` 按集合渲染限定条数、空结果 `empty_blocks`、limit >50 钳制、未发布/跨站条目不出现、内层 loop 被拒绝；`when` 在 section/column/container/template_ref/loop/widget 生效，含 `soul:` 与机器字段拒绝；header 无 entry 上下文时条目绑定回退不报错。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 实现 `app/ElementBindings.php` 并在 `ElementRenderer` 接入**：渲染顺序 `when` → `Blocks::applyVariant`（当 ctx 有 siteId/entryId）→ `ElementBindings::apply` → `Blocks::renderBlock`；loop 查询使用站点隔离与上限，构造 `loopItem` 子上下文不污染外层；`empty_blocks` 渲染。
- [ ] **Step 4: 运行 `php tests/elementor_binding_test.php` 通过**，并重跑渲染/旧回归。

### Task 5: 模板服务与通用修订（ElementTemplates / ElementRevisions）

**Files:**
- Create: `app/ElementTemplates.php`
- Create: `app/ElementRevisions.php`
- Modify: `app/PageDesign.php`（update 写快照 + `restoreRevision`）
- Test: `tests/elementor_template_test.php`（Part A：CRUD/修订/复用）

**Interfaces:**
- Produces:
  - `ElementTemplates::listOf(string $siteId, array $filters = []): array`（filters: `kind,type,status,q`）、`get(string $siteId, string $id): ?array`（decorated：含 `doc`/`settings`/`conditions` 数组）、`create(string $siteId, string $kind, string $type, string $name, mixed $doc, array $settings = [], array $conditions = [], string $status = 'draft', int $priority = 100): array`、`update(string $siteId, string $id, array $patch, int $rev): array`（CAS 409）、`remove(string $siteId, string $id): void`、`duplicate(string $siteId, string $id): array`、`saveAsTemplate(string $siteId, string $kind, string $type, string $name, mixed $doc, array $settings = []): array`、`restoreRevision(string $siteId, string $templateId, string $revisionId): array`
  - `ElementRevisions::record(string $siteId, string $targetType, string $targetId, int $rev, array $doc, array $settings = [], string $label = ''): void`（保留每目标 20 条）、`listFor(string $siteId, string $targetType, string $targetId): array`、`find(string $siteId, string $targetType, string $targetId, string $revisionId): ?array`
  - `PageDesign::restoreRevision(string $siteId, string $designId, string $revisionId): array`
- Consumes: `ElementDocument::normalizeDoc/normalizeTemplateDoc`、`DesignTokens`、`Db`、`Str`、`Audit::log`、`HttpError`、`PageDesign::update`

- [ ] **Step 1: 写失败测试** `tests/elementor_template_test.php`（Part A）：library 四类型 + theme 六类型创建、站点隔离（他站不可 get/update/delete）、CAS `_rev` 冲突 409、软删后不可见、duplicate 新 id；保存后 `element_revisions` 生成快照且 `PageDesign::update` 也生成 `page_design` 快照；修订列表/恢复产生新 rev 与新快照；创建 21 次修订后只保留最新 20 条；跨站恢复被拒。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 实现 `ElementTemplates` 与 `ElementRevisions` 并给 `PageDesign::update` 接入快照**；`create/update/remove/duplicate/restoreRevision` 写 `Audit::log`；模板文档经 `ElementDocument::normalizeTemplateDoc` 清洗。
- [ ] **Step 4: 运行 `php tests/elementor_template_test.php` 通过**（此步可只实现 Part A 断言，Part B 在 Task 6 追加）。

### Task 6: 主题模板条件、解析与前台接入

**Files:**
- Modify: `app/ElementTemplates.php`（`cleanConditions`、`resolveTheme`）
- Modify: `app/Controllers/PublicSite.php`（header/footer/body/404 主题模板接入与回退）
- Modify: `views/site.php`（可选 `$header_html`/`$footer_html` 输出）
- Test: `tests/elementor_template_test.php`（Part B：条件/优先级/回退 + PublicSite）

**Interfaces:**
- Produces: `ElementTemplates::cleanConditions(mixed $raw): array`、`ElementTemplates::resolveTheme(string $siteId, string $part, array $context): ?array`；`$context` 键：`page_type`（`front|page|post|archive|404`）、`collection_slug`、`entry_slug`、`language`、`ctx`（访客条件上下文）
- Consumes: `ElementRenderer::render`、`Conditions::matches/validate`、`Souls`/`variant_souls`、`TemplateTags`、`Views::render('site')`

- [ ] **Step 1: 写失败测试** `tests/elementor_template_test.php` Part B：conditions 清洗（非法 targets/languages 裁剪、机器字段拒绝）；同 part 多模板按 `priority ASC`、精确度、`updated_at DESC`、`id ASC` 选一；targets/collections/entries/languages/when（内联与 soul）匹配与未命中；`resolveTheme` 只返回 `status=published` 未软删；`PublicSite::build` 命中 header/footer 时输出模板 HTML 并替换旧 header/footer、未命中保持旧 header/footer；single/page/archive 命中替换主体、未命中回退原路径（首页 `home` 设计仍优先）；404 命中输出 404 主题模板且 status=404，未命中为旧内置 404；`/design/{slug}` 输出保持兼容。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 实现条件清洗/resolveTheme 与 `PublicSite` 接线**：`PublicSite::build` 计算 page_type/collection/entry/language 后分别解析 header/footer/body/404；将 `header_html`/`footer_html` 传入 `Views::render('site', ...)`；`views/site.php` 在变量非空时直接输出对应 HTML（保留语言切换/合规/脚本仅旧路径需要的行为）；404 使用 helper 统一尝试 404 主题模板；`/design/{slug}` 独立分支保持原逻辑；预览/编辑器渲染路径不写统计。
- [ ] **Step 4: 运行测试通过** 并回归 `home_design_test`、`template_tags_test`、`layout_test`、`e2e`（后者可留到最终验证）。

### Task 7: 模板/页设计导入导出 ElementPortability

**Files:**
- Create: `app/ElementPortability.php`
- Test: `tests/elementor_import_export_test.php`

**Interfaces:**
- Produces: `ElementPortability::export(string $siteId, array $options = []): array`（返回 `anglersites.elementor/v1` envelope：`format,version,exported_at,templates,page_designs`；options: `template_ids`, `kind`, `type`, `page_design_ids`）、`ElementPortability::importJson(string $siteId, string $json, string $mode = 'copy'): array`、`ElementPortability::import(string $siteId, mixed $payload, string $mode = 'copy'): array`（返回 `['ok'=>bool,'created'=>['templates'=>int,'page_designs'=>int],'warnings'=>[],'errors'=>[]]`，有错误时不写入且不抛未处理异常）
- Consumes: `ElementDocument`、`ElementTemplates`、`PageDesign`、`Db::pdo()` 事务方法、`Settings`/`Audit`

- [ ] **Step 1: 写失败测试** `tests/elementor_import_export_test.php`：导出单/筛选模板与页设计结构/字段、不含敏感数据、媒体 `/media/{id}` 保留；`copy` 导入两站 roundtrip：模板/节点新 ID、B 的 `template_ref` 指向新 A、doc/settings/conditions/bindings/responsive 保留、状态 draft、页设计 slug 冲突自动后缀；`overwrite` 同 id 更新并递增 `_rev`、冲突返回错误且不覆盖；非法 format/结构/超 2MB/条目上限返回 `ok=false` errors 且数据库无变化；跨站上下文不可读写；审计日志写入。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 实现 `app/ElementPortability.php`**：校验+事务+逐项错误收集+ID 重映射（模板/节点/本批 template_ref）+草稿状态+审计；`export` 解码规范化后输出。
- [ ] **Step 4: 运行 `php tests/elementor_import_export_test.php` 通过**。

### Task 8: 后台 JSON 端点与保存契约（Admin + 路由）

**Files:**
- Modify: `app/Controllers/Admin.php`（新增 `elementorConfig/elementorRender/designTokensSave/elementorRevisions/elementorRevisionRestore/elementorImport/elementorExport`；改造 `pageDesignSave`、`entryBlocksSave` 支持 JSON 与 rev/CAS/修订快照）
- Modify: `public/index.php`（新增路由与必要 require）
- Test: `tests/elementor_editor_test.php`（Part A：后端端点/保存/冲突/权限）

**Interfaces:**
- Produces:
  - `GET /admin/s/{site}/elementor/config` → JSON：`{widgets, structures, styleSlots, tokens, modes, templates, limits}`（widgets 来自 `Blocks::defs()` + 字段/支持元数据；tokens 来自 `DesignTokens::slots()`；templates 为 library 摘要）
  - `POST /admin/s/{site}/elementor/render` → 请求 `{mode, doc, settings?, tokens?, context?}`，响应 `{ok:true, html, diagnostics}`；校验 CSRF/站点权限/大小与规范化；`editor=true` 输出编辑器装饰；不写统计/审计
  - `POST /admin/s/{site}/design/tokens` → 保存站点 `design.tokens`（CSRF/权限，清洗），返回 `{ok:true, tokens}`
  - `GET /admin/s/{site}/elementor/revisions?target_type=&target_id=`、`POST /admin/s/{site}/elementor/revisions/{rid}/restore`（CSRF；目标类型 `template|page_design|entry_blocks`）
  - `POST /admin/s/{site}/elementor/export`、`POST /admin/s/{site}/elementor/import`
  - `pageDesignSave`：解析 `Req::body()` 的 `doc`/`blocks_json`、`settings_json`/`settings`、`_rev`、`_csrf`，CAS 更新、记录 `page_design` 修订；`X-Elementor: 1` 或 Accept JSON 时返回 `{ok:true, rev, updated_at}`，409 返回 JSON；否则沿用 303 重定向。
  - `entryBlocksSave`：接受 JSON 文档 `doc` 或扁平 `blocks` 数组，经 `ElementDocument::fromEntryBlocks/toEntryBlocks` 规范化，`Blocks::saveDocument` CAS，记录 `entry_blocks` 修订；JSON/redirect 双模式；保留旧 `blocks[...]` 表单解析兜底。
- Consumes: `Blocks`、`ElementDocument`、`ElementRenderer`、`ElementBindings`、`ElementTemplates`、`ElementRevisions`、`ElementPortability`、`DesignTokens`、`Auth::assertCsrf/can`、`Req::body/header`、`Res::json`、`PageDesign`

- [ ] **Step 1: 写失败测试** `tests/elementor_editor_test.php` Part A（使用临时库副本 + 登录会话/HTML 请求辅助，风格参考 `tests/admin_test.php`）：未登录/无权限/缺 CSRF 的 config/render/save/import/export/revisions 返回 401/403；合法 config 返回组件/令牌/结构元数据；render 对非法/超限文档 422、对合法含容器文档返回 HTML 与 diagnostics；pageDesignSave JSON 保存成功 rev+1 并生成 `page_design` 修订、旧 rev 保存返回 409 JSON；entryBlocksSave JSON 保存写回 `entries.data_json._blocks` 并生成 `entry_blocks` 修订；`design/tokens` 保存后 `DesignTokens::resolve` 生效；修订列表/恢复生效且跨站 404。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 在 `Admin.php` 实现上述 handler 与 `public/index.php` 路由**；所有 JSON 端点遵循 CSRF + 站点权限 + `site_id` 归属校验；`Res::json` 错误统一 `{ok:false,error,code?}`（409 附当前 `rev`）；渲染端点不写统计/审计。
- [ ] **Step 4: 运行测试通过** 并 `php -l` 修改文件。

### Task 9: 统一编辑器壳视图 + JS 核心（状态/历史/保存/冲突）+ 基础样式

**Files:**
- Create: `views/pages/elementor_editor.php`
- Create: `public/assets/elementor.js`
- Create: `public/assets/elementor.css`
- Test: `tests/elementor_editor_test.php`（Part B：壳渲染与静态断言）

**Interfaces:**
- Produces:
  - 视图变量：`mode`（`entry_blocks|page_design|template_library|theme_template|site_theme`）、`entity`、`doc`、`settings`、`tokens`、`rev`、`saveUrl`、`renderUrl`、`configUrl`、`previewUrl`、`revisionsUrl`、`backUrl`、`title`、`csrf`、`canPublish`、`previewUrls`（可选样例）
  - DOM 关键节点：`#el-app`、`#el-topbar`、`#el-panel-left`、`#el-canvas`、`#el-canvas-surface`、`#el-inspector`、`#el-tabs`、`#el-props-empty`、`#el-props-body`、`#el-status`、`#el-conflict-modal`、`#el-save-template-modal`、`#el-history-drawer`、`#el-tokens-panel`、`#el-fp`、`#el-fp-frame`、`data-open-canvas`；按钮/动作 `data-el-action`（`undo/redo/save/publish/preview/fullscreen/save-template/device-desktop|tablet|mobile`）；节点 `data-el-id`/`data-blkref`/`data-node-type`/`data-el-select`
  - `window.__ELEMENTOR = {…}`（上列数据）
  - `window.ElementorEditor = {state, actions, getDoc, getSelection, save, undo, redo, refreshCanvas}`（供调试与后续模块调用）
  - 请求契约：保存 `POST saveUrl` JSON `{doc, settings, tokens?, _rev, _csrf}` 带 `X-Elementor: 1` → `{ok:true, rev, updated_at}` / 409 `{ok:false, error, rev}`；片段渲染 `POST renderUrl` JSON `{mode, doc, settings?, tokens?, context?, _csrf}` → `{ok:true, html, diagnostics}` / 错误 `{ok:false, error}`
- Consumes: `Csrf`/`Auth::csrf`、`Views::admin`、`Str::h`、`Blocks::defs()`/`DesignTokens::slots()`（由配置端点/视图注入）

- [ ] **Step 1: 写失败测试** `tests/elementor_editor_test.php` Part B（直接 `Views::render('elementor_editor', …)` 或经渲染 helper）：视图输出包含 `#el-app`/`window.__ELEMENTOR`/`/assets/elementor.js`/`/assets/elementor.css`/`data-open-canvas`/`#el-fp-frame`；不包含 `data-toggle-preview`、`blocks.js`、`page_design.js`；`elementor.js` 存在且包含状态 store、undo/redo、`X-Elementor`、409 处理、`ElementorEditor` 导出关键字（grep 断言）；`elementor.css` 存在且含 `.el-editor`/`.el-canvas`/`.el-inspector`。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 创建视图壳**：按 Design Doc §11 三栏 + 顶栏 + 弹窗/抽屉容器，输出隐藏 CSRF 与 `window.__ELEMENTOR`（JSON 用 `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT` 转义），引入 `elementor.css` 与 `elementor.js`；不使用旧 `blocks.js`/`page_design.js`。
- [ ] **Step 4: 实现 `elementor.js` 核心模块**：IIFE + `window.ElementorEditor`；`state`（doc/settings/selection/device/dirty/rev/history/redo/panelTab/mode/entity）；不可变更新 + 历史快照（≤50，连续输入合并防抖）；`api` fetch（CSRF、JSON、错误处理、409 识别、序号防过期片段渲染）；`save()` JSON 保存成功更新 rev/清脏、409 显示冲突弹窗（重新加载/放弃）、失败 toast；`beforeunload` 脏状态提醒；基础 `renderStatus/updateTopbar`；刷新画布占位调用 `refreshCanvas`（在 Task 10 完善）。
- [ ] **Step 5: 创建 `elementor.css`**：统一 `.el-editor/.el-topbar/.el-panel/.el-canvas/.el-inspector/.el-node/.el-tabs/.el-modal/.el-drawer/.el-fp` 等样式与窄屏折叠；保留预览浮层全屏样式。
- [ ] **Step 6: 运行 Part B 测试通过**，并人工检查 `php -l views/pages/elementor_editor.php`。

### Task 10: 编辑器交互模块（画布刷新/面板/拖拽/检查器/模板/令牌/预览/变体/AI）

**Files:**
- Modify: `public/assets/elementor.js`（补齐各模块）
- Modify: `public/assets/elementor.css`（拖拽指示/选中/浮层样式）
- Test: `tests/elementor_editor_test.php`（Part C：静态行为断言）

**Interfaces:**
- Produces in `window.ElementorEditor`：`refreshCanvas()`（POST renderUrl 防抖 250ms、保留选中/滚动、失败保留上一 HTML 并 toast）、`selectNode(id)`、`addNode(parentId,node)`、`moveNode(id,parentId,index)`、`removeNode(id)`、`duplicateNode(id)`、`applyField(path,value)`、`setDevice(device)`、`saveAsTemplate(payload)`、`insertTemplate(id,detach)`、`openPreview()`、`closePreview()`
- Consumes: `configUrl` 拉取元数据（组件目录/字段/样式/结构/令牌/模板库）；`POST renderUrl`/saveUrl；`templates`/library 摘要来自 `__ELEMENTOR` 或 config；既有 variants 端点 `/blocks/variants/*`、AI 端点 `/entries/{id}/blocks/ai*`、`/preview/*`

- [ ] **Step 1: 写失败测试断言** `tests/elementor_editor_test.php` Part C：`elementor.js` 包含 canvas 防抖刷新、选中/拖拽放置（`dragstart/dragover/drop`、`data-el-id`、放置指示类）、导航器渲染、检查器 tabs（`Content/Style/Advanced`）、设备切换写 `responsive.tablet/mobile`、模板库搜索/插入 `template_ref`/分离展开、存为模板调用、令牌面板作用域、整页预览 iframe（`#el-fp-frame`）、变体/AI 入口调用既有端点路径（字符串断言）；`elementor.css` 含选中/拖拽/预览浮层类（JSON 断言也可）。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 实现画布与面板模块**：首屏使用服务端渲染的 `#el-canvas-surface` HTML（保留节点覆盖）；所有变更更新 state 后调用 `refreshCanvas()`（防抖 250ms；渲染返回 `html` 替换画布并重新绑定点击/hover；加载态/失败保留）；选中节点显示轮廓与浮动工具条（上移/下移/复制/删除/存为模板/变体/AI，按模式可用）；左面板从 config 渲染组件分组/结构节点/模板库搜索筛选；HTML5 DnD 放置到 section/column/container 指定位置并给放置指示，键盘/按钮兜底；导航器树可展开/选中/移动。
- [ ] **Step 4: 实现检查器与高级（Advanced）**：根据 config 生成 Content 字段控件；Style 基础样式控件 + 设备切换写入节点 `style` 或 `responsive[device]`；Advanced 控件编辑锚点、`when`、`bindings`、`container` 设置、`loop` 设置、`template_ref` template_id；修改立即更新 state 并刷新画布；节点字段与 DOM 同步。
- [ ] **Step 5: 实现模板/令牌/预览/变体/AI 集成**：模板库插入默认生成 `template_ref` 节点，分离展开复制模板节点并重映射 ID；存为模板弹窗保存后创建 library 模板并刷新模板列表；令牌面板（站点全局/当前文档）保存与画布刷新（站点调 `/design/tokens`，文档写 settings.tokens）；整页预览通过 `data-open-canvas` 打开 `#el-fp`/`#el-fp-frame`；变体配置/预览复用 `/blocks/variants/*` 端点（entry 模式）；AI 动作复用既有 `entries/{id}/blocks/ai*` 表单/POST 入口；全屏切换与缩放/平移交互保留。
- [ ] **Step 6: 运行 Part C 测试通过**，并人工验证交互（记录在验收步骤）。

### Task 11: 模板库、主题模板、导入导出与修订后台页面/路由

**Files:**
- Create: `views/pages/elementor_library.php`（模板库列表）
- Create: `views/pages/elementor_theme.php`（主题模板列表）
- Create: `views/pages/elementor_transfer.php`（导入/导出）
- Modify: `app/Controllers/Admin.php`（新增模板库/主题模板/导入导出/站点主题编辑 handler 与保存 JSON/redirect；`pageDesignEdit`/`entryBlocks`/`templateEdit`/`templateNew` 切换到新视图）
- Modify: `public/index.php`（路由）
- Modify: `views/_sidebar.php`（导航）
- Test: `tests/elementor_editor_test.php`（Part D：页面/路由/权限/站点隔离）

**Interfaces:**
- Produces routes/handlers:
  - `GET /admin/s/{site}/templates/library` → `Admin::templateLibrary`；`GET /templates/library/new` → `Admin::templateLibraryNew`；`GET /templates/library/{id}/edit` → `Admin::templateLibraryEdit`；`POST /templates/library/save`（新建/更新 JSON/redirect + CAS + 修订）；`POST /templates/library/{id}/duplicate|delete`；`POST /templates/library/{id}/restore`（或统一 revisions 恢复路由）
  - `GET /templates/theme` → `Admin::themeTemplates`；`GET /templates/theme/new`、`/templates/theme/{id}/edit`；`POST /templates/theme/save`（含 conditions/priority/status）；`POST /templates/theme/{id}/duplicate|delete`
  - `GET /templates/transfer` → `Admin::templateTransfer`（导入导出页）；`POST /elementor/export`（下载 JSON，CSRF）；`POST /elementor/import`（复用 Task 8 端点/表单）
  - 模板编辑视图使用 `views/pages/elementor_editor.php`（mode=`template_library`/`theme_template`）并附加模板属性表单（名称/类型/状态/优先级/条件/预览上下文）；模板库列表显示类型/状态/条件摘要/搜索/复制/删除；主题模板按 type 分组与命中预览入口
  - 预览：`GET /admin/s/{site}/templates/library/{id}/preview`（或复用 render 端点）与主题模板预览复用 `Preview`/样例上下文，只读不写统计
- Consumes: Task 5/6/7 服务、`Admin::ctx`、`Auth::assertCsrf`、`Auth::can`、`Res::json`、`Audit`

- [ ] **Step 1: 写失败测试** `tests/elementor_editor_test.php` Part D：登录后模板库/主题模板/导入导出页面 200 且含新导航/空态/危险操作确认属性；模板库创建/编辑/复制/删除/恢复修订（JSON 与旧表单重定向均可）；主题模板条件/优先级/状态保存与列表摘要；导入/导出端点下载/返回合法 envelope 与事务失败反馈；未登录 302/401、缺 CSRF 403、跨站模板访问 404；侧栏包含模板库/主题模板/导入导出入口。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 实现页面视图/Admin handler/路由/侧栏**；模板属性编辑区（theme conditions 复用现有条件字段/操作符与 soul 引用，预览上下文选条目/集合）；删除/覆盖导入/恢复操作使用确认弹窗/confirm；所有写 handler 统一 CSRF + 站点归属 + 权限校验。
- [ ] **Step 4: 运行 Part D 测试通过**。

### Task 12: 旧入口迁移、站点主题新视图与旧编辑器删除

**Files:**
- Create: `views/pages/site_theme_edit.php`（站点外观 `templates` 新编辑视图：tokens/CSS/body/标签插入/iframe 实时预览；沿用现有 token 控件/预览路由）
- Modify: `app/Controllers/Admin.php`（`pageDesignEdit`/`pageDesignHome`/`entryBlocks` 渲染 `elementor_editor`；`templateNew`/`templateEdit` 渲染 `site_theme_edit`；`entryBlocksSave`/`pageDesignSave` 兼容 JSON；保留变体/AI/预览/模板标签 handler）
- Modify: `public/index.php`（旧路由保留指向新 handler；移除只被旧编辑器使用的路由；保留辅助路由）
- Delete: `public/assets/blocks.js`、`public/assets/page_design.js`、`views/pages/template_edit.php`、`views/pages/entry_blocks.php`、`views/pages/page_design_edit.php`（删除前核查引用并同步清理仅旧编辑器使用的 partial/样式/JS 引用）
- Modify: `public/assets/app.css`（清理旧编辑器样式或迁移所需部分至 `elementor.css`）
- Test: `tests/elementor_editor_test.php`（Part E：旧 URL 与删除审计）

**Interfaces:**
- Consumes: Task 9/10 编辑器视图/JS、`Admin::pageDesignEdit`（mode=page_design，doc/settings/rev/saveUrl/renderUrl/revisionsUrl）、`Admin::entryBlocks`（mode=entry_blocks，文档由 `ElementDocument::fromEntryBlocks` 得到，保存走 JSON `doc`，保留 `_blocks` 存储、变体/AI/整页预览入口）、`Admin::templateEdit/templateNew`（mode=site_theme，沿用 `Templates` 保存/预览/标签页）
- Produces: 旧 URL 全部 200 新界面；旧文件不存在；编辑器视图/旧列表页不再引用旧资源

- [ ] **Step 1: 写失败测试** `tests/elementor_editor_test.php` Part E：`GET /page-designs/{id}/edit`、`/page-designs/home`、`/entries/{id}/blocks` 返回含 `#el-app`/`window.__ELEMENTOR`/`elementor.js` 的页面且含整页预览 `data-open-canvas`/`#el-fp`；`GET /templates/{id}`、`/templates/new` 返回站点主题新视图并保留 token/CSS/body/预览 iframe 与保存地址；断言 `public/assets/blocks.js`、`page_design.js`、`views/pages/template_edit.php`、`entry_blocks.php`、`page_design_edit.php` 不存在且渲染页面不引用它们；辅助端点（`/blocks/variants/*` 相关 GET、`/templates/tags`、`/templates/preview`、`/preview/*`）仍可访问（至少路由存在/GET 不 404）。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 接线旧入口并创建站点主题新视图**：`Admin::pageDesignEdit` 与 `entryBlocks` 改为构造统一编辑器参数渲染 `elementor_editor`（mode/page_design|entry_blocks；entry 文档含扁平 `_blocks` 包装、settings 空/可选、rev 用 entry rev；保存成功返回 JSON 或重定向；展示变体/AI/预览操作入口）；`templateEdit/templateNew` 渲染 `site_theme_edit.php`（复用原 token 控件与标签/iframe 预览逻辑，保存走现有 `templateSave` 或 JSON，支持 `templates` 表 tokens/css/body/layout）。
- [ ] **Step 4: 删除旧编辑器文件与仅旧引用**：删除上列 JS/视图文件；全仓 grep 确认无引用后清理对应 inline 脚本/样式/partial；保留 `views/partial/block_field.php` 若仍被变体编辑等辅助页使用，否则一并清理；保留 `templates/preview`、`blocks/variants/*`、AI、模板标签 handler 路由。
- [ ] **Step 5: 运行 Part E 测试通过** + `php -l` 所有改动 PHP + `rg "blocks\\.js|page_design\\.js|template_edit\\.php" app views public` 无引用。

### Task 13: MCP 工具与文档

**Files:**
- Modify: `app/Controllers/Mcp.php`（工具清单、inputSchema、dispatch、说明文本）
- Modify: `views/pages/docs.php`（第 13 节 Elementor 编辑器体系文档）
- Test: `tests/elementor_editor_test.php`（Part F：MCP 工具清单/结构）或 `tests/elementor_mcp_test.php`（二选一，接入 verify）

**Interfaces:**
- Produces MCP tools：`element_template_list`、`element_template_get`、`element_template_create`、`element_template_update`、`element_template_delete`、`element_template_duplicate`、`element_template_export`、`element_template_import`、`page_design_list`、`page_design_get`、`page_design_save`、`page_design_delete`、`entry_blocks_get`、`entry_blocks_save`；参数/返回与后台服务一致，`element_template_*` 以 `kind` 区分 `library|theme`（含 `type/doc/settings/conditions/status/priority`）
- Consumes: `ElementTemplates`、`ElementPortability`、`PageDesign`、`ElementDocument`、`Blocks`、现有 MCP 鉴权/scope/site 隔离、`SkillDoc` 文档

- [ ] **Step 1: 写失败测试**：调用 MCP `tools/list`（或直接调用工具清单构建方法）断言包含全部新工具名及必需 schema 字段；`element_template_create`（library/theme）经 dispatch 创建并 `element_template_get` 读回；`element_template_export/import` 结构合法且站点隔离；`page_design_list/save` 与 `entry_blocks_get/save` 基本路径可用；无权限/跨站失败；`docs.php` 渲染包含「Elementor」「模板库」「主题模板」「动态绑定」「导入导出」章节及 MCP 工具名。
- [ ] **Step 2: 运行测试确认失败**。
- [ ] **Step 3: 实现 MCP 工具与 `skills.md` 文本（`Mcp::skillDoc` 部分）**：补工具定义/schema/dispatch；文档补第 13 节（文档格式/模板/条件/令牌/绑定/loop/修订/导入导出/MCP 工具）；更新 `docs.php` 导航与内容；所有工具遵守既有 token scope 与 site 隔离。
- [ ] **Step 4: 运行测试通过**。

### Task 14: 验证接入、全量回归与验收演示

**Files:**
- Modify: `scripts/verify.sh`（加入 `elementor_document/tokens/render/template/binding/import_export/editor` 等新测试调用）
- Test runs: 全部新测试 + 既有回归

**Interfaces:**
- Consumes: Task 1-13 全部实现与测试
- Produces: 可重复验证命令 `bash scripts/verify.sh 8100` 全绿

- [ ] **Step 1: 更新 `scripts/verify.sh`**：按项目测试入口（无 HTTP 直接 `php tests/xxx.php`；HTTP 需要时传 `${BASE}`）添加新测试，保证任一失败使 `FAIL=1`。
- [ ] **Step 2: 跑新测试与迁移幂等**：`php bin/migrate.php` 连续执行两次成功；逐个运行新增测试全部 PASS。
- [ ] **Step 3: 跑全量回归**：`bash scripts/verify.sh 8100`；确认 `page_design_test`、`home_design_test`、`blocks_test`、`blocks_render_test`、`blocks_editor_test`、`blocks_design_test`、`blocks_wysiwyg_test`、`template_tags_test`、`layout_test`、`i18n_test`、`migrate_test`、`admin_test`、`e2e` 等无回归。
- [ ] **Step 4: 验收演示并记录证据**：整页设计（嵌套容器 + 响应式）；条目正文统一编辑（变体/AI/整页预览）；模板库保存/插入/分离；主题模板 header/footer/single/archive/page/404 条件命中与回退；站点全局+文档令牌；动态绑定/loop；导出→导入副本；修订恢复；旧 URL 新界面且旧资源不存在。
- [ ] **Step 5: 实现审阅窗口前准备**：更新 `tasks.md` 全部勾选、确认 `.impetus.yaml` 保持 build 阶段，等待用户审阅确认是否匹配预期；全部通过且用户确认后按 `impetus/reference/commit-convention.md` 执行一次最终构建 commit（issue_id 为 null 时留工作区）。

## 自检（写入前）

- 规格覆盖：Design Doc §6-§15 与 5 个新 capability + 4 个修改 capability 的所有 requirement 均映射到 Task 1-13；Task 14 负责验证与演示。
- 接口一致性：`ElementDocument`/`DesignTokens`/`ElementRenderer`/`ElementBindings`/`ElementTemplates`/`ElementRevisions`/`ElementPortability` 的名称与签名在依赖任务中沿用一致；编辑器 `window.__ELEMENTOR`/DOM id/JSON 请求契约在 Task 8-12 保持一致。
- 审查重点：旧数据兼容、循环/上限/站点隔离、CSRF/CAS/体积限制/只读预览、导入事务回滚与引用重映射、旧编辑器删除后的 URL 与辅助端点可用，均已分配测试。
