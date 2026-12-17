# Impetus Spec Projection

- Change: elementor-editor-system
- Phase: design
- Mode: beta
- Context hash: 590d0d1fd4421d07ad013afc82f2b4ea1f1c91baa8ecbe40d64b2c740cfe3c89

Generated-by: impetus-handoff.sh

OpenSpec delta specs remain canonical. This file is a deterministic full-text projection for lower-token Build handoff; regenerate it when source artifacts change.

## openspec/changes/elementor-editor-system/proposal.md

- Role: proposal
- Source: openspec/changes/elementor-editor-system/proposal.md
- Lines: 1-66
- SHA256: 1bcd5a2394266c2a0d6b4761cbaec9d4a2e98e784c2f9b4101d685e45ada40f1

```md
# Proposal: elementor-editor-system

## Why

anglercms 目前有三套割裂的编辑/模板能力：条目正文块编辑器（`entries.data_json._blocks` + `blocks.js` + `Blocks.php`）、整页设计器（`page_designs` + 极简 `page_design.js`）、主题模板（`templates` 的 token/CSS + HTML 骨架表单）。用户无法用一套 Elementor 式可视化工作流同时搭建内容与模板：模板不能作为可复用区块/页面插入，也没有主题部件（header/footer/single/archive）及显示条件、导入导出、动态内容绑定。

本次变更按**增量扩展现有体系**的方式，建立统一的 Elementor 式编辑器内核：一份文档模型、一套渲染管线、一个编辑器 UI 同时服务内容（条目正文、整页/首页设计）与模板（可复用模板库 + 主题模板），并补齐模板库、主题模板显示条件、全局样式令牌、动态内容绑定、模板导入导出与 MCP/文档能力。旧数据与旧渲染路径保持零回归。

## Goals

1. **统一文档模型**：以现有 `page_designs` 的 `section > columns > blocks` 为基础扩展为 Elementor 式文档（容器嵌套、template_ref、loop、响应式样式、动态绑定），兼容 `entries._blocks` 与现有 `page_designs` 旧数据。
2. **统一渲染管线**：一套 `ElementRenderer` 负责内容与模板文档的规范化输出，复用现有 16 组件、`Blocks::renderBlock`、条件分身（`Conditions`/`Variants`/`TemplateTags`）。
3. **统一编辑器**：三栏编辑器（组件/模板面板 | 画布 | Content/Style/Advanced 检查器）+ 设备切换/响应式、拖拽与键盘兜底、导航器、撤销重做、全局样式面板、预览/发布；接入条目正文、整页设计与模板编辑。
4. **模板体系**：新表 `element_templates` 承载可复用模板库（page/section/container/widget）与全部主题模板（header/footer/single/archive/page/404）+ 显示条件/优先级/状态；新建/保存选区为模板、插入复用（链接/分离展开）、修订快照与恢复、前台主题模板解析与回退。
5. **全局样式令牌**：扩展并统一 `Templates::SLOTS` 令牌体系，站点全局 `design.tokens` + 文档级覆盖，输出 CSS 变量。
6. **动态内容绑定**：组件字段绑定条目/站点/分类/令牌/模板标签；`loop` 容器按集合循环渲染子节点；节点级 `when` 条件覆盖 section/column/container/template_ref/loop/组件。
7. **统一修订**：通用 `element_revisions` 为模板、整页设计与条目块文档保存快照（每目标保留 20 条，可恢复）。
8. **模板导入导出**：`anglersites.elementor/v1` JSON 导出/导入（模板与整页设计），规范化校验、ID 重映射、`copy|overwrite` 策略、原子事务与逐项错误。
9. **可接入性**：后台路由/页面（模板库、主题模板、导入导出、站点主题新视图）、REST/MCP 工具、使用文档、自动化测试与 `scripts/verify.sh` 全面接入。

## Scope / What Changes

- **数据层**：新增迁移 `migrations/29_element_templates.sql`：`element_templates`（模板库 + 主题模板）与 `element_revisions`（模板/整页设计/条目块统一修订快照）；不改现有 `entries`/`page_designs`/`templates` 表结构与存量数据；站点全局令牌存于 `settings` 键 `design.tokens`。
- **文档模型**：新增统一文档规范化/校验服务（如 `app/ElementDocument.php`），v2 结构保留 `sections/columns/blocks` 键并向后兼容；新增结构节点 `container`（可嵌套）、`template_ref`、`loop`；`style.responsive`（tablet/mobile）与 `bindings` 字段。
- **渲染**：新增统一渲染器（如 `app/ElementRenderer.php`）与令牌服务（如 `app/DesignTokens.php`）；`PageDesign::render`、`Render::entryBody`、`PublicSite` 主题模板解析接入；旧模板 `body` 骨架与 `[[tag]]` 继续作为回退路径。
- **模板**：新增 `ElementTemplates` 服务（CRUD/CAS/软删/修订/复制/插入/解析），主题模板按显示条件（页面类型/集合/条目/locale/内联或灵魂条件）与优先级匹配，未命中回退现有 `views/site.php` 与模板 body。
- **动态绑定**：新增绑定解析（`entry_field`/`site_field`/`term_field`/`token`/`template_tag`）与循环容器；复用 `Conditions`/`Variants`/`TemplateTags`，字段与数据源白名单、输出净化。
- **编辑器**：新增统一编辑器壳与 `public/assets/elementor.js`（原生 JS，无构建步骤）及配套样式；右栏三 tab 由后端控件元数据驱动；首屏与服务端片段刷新均由统一渲染器输出（防抖 AJAX），保证所见即所得；旧 `/page-designs/{id}/edit`、`/page-designs/home`、`/entries/{id}/blocks`、`/templates/{id}` 全部接入统一编辑器或站点主题新视图（保留功能与 URL），保存端点保持 CSRF + `_rev` CAS 契约，条目正文仍写回 `entries.data_json._blocks`；平价验收后**删除**旧 `blocks.js`/`page_design.js`/旧模板表单 `template_edit.php`/旧编辑器视图与仅其使用的路由/partial/样式，变体/AI/预览/模板标签等辅助端点保留。
- **后台页面/路由**：新增模板库列表/编辑、主题模板与条件/优先级、全局样式、导入导出、修订历史页面与路由；站点外观 `templates` 改用新站点主题编辑视图；侧栏导航与空态/确认交互统一。
- **MCP/文档**：新增 `element_template_*`（library/theme）、`page_design_*`、`entry_blocks_*`、模板导出/导入工具；使用文档补充文档格式、模板体系、绑定、修订与导入导出章节。
- **测试与验证**：新增 `tests/elementor_document_test.php`、`elementor_template_test.php`、`elementor_binding_test.php`、`elementor_import_export_test.php` 与编辑器 HTTP/后台专项测试，全部接入 `scripts/verify.sh`，并回归 `page_design_test`/`home_design_test`/`blocks*`/`template_tags_test`/`layout_test`/`e2e`。

## Non-Goals

- 不兼容/不导入 WordPress Elementor 原生模板 JSON；只定义并使用本系统 `anglersites.elementor/v1` 格式。
- 不引入第三方 Elementor 插件生态、WooCommerce 等扩展组件，也不做像素级复制 Elementor 全部交互。
- 不做实时多人协作编辑（实时光标/协同 OT/CRDT）。
- 不做独立移动端内容（仅响应式样式覆盖 + 现有 `when="device=mobile"` 条件）。
- 不做媒体文件随模板打包迁移/跨站点媒体 ID 重写（导出保留 `/media/{id}` 引用并在导入时给出提示）。
- 不让用户通过可视化编辑器编辑 PHP 视图/服务端模板代码（保留现有 HTML 骨架与 `[[tag]]` 兼容路径）。
- 不引入前端框架/打包链；保持原生 JS + 服务端渲染后台。

## Capabilities

### New Capabilities

- `elementor-document`: 统一 Elementor 式文档模型（容器/组件/template_ref/loop/响应式样式/绑定/条件）的规范化、校验、兼容与渲染管线。
- `elementor-editor`: 共享可视化编辑器（服务端首屏/片段刷新、组件面板、画布、Content/Style/Advanced 检查器、设备切换/响应式、拖拽、导航器、撤销重做、全局样式、模板插入/存为模板、预览/发布、保存冲突处理与旧编辑器迁移退役）。
- `elementor-template-library`: 可复用模板库与主题模板（类型/显示条件/优先级/状态/修订恢复/插入与分离/主题解析回退）。
- `elementor-template-portability`: 模板与文档 JSON 导出/导入（格式版本、校验、ID 重映射、冲突策略、错误与审计）。
- `elementor-dynamic-content`: 动态字段绑定、循环容器、节点条件上下文、缺失回退与输出净化。

### Modified Capabilities

- `admin-editor`: 后台编辑器入口与路由改为统一编辑器；新增模板库/主题模板/全局样式/导入导出导航；保留 CSRF、`_rev` CAS、危险操作确认与空态反馈。
- `block-editor-design`: 右栏从「内容/设计」升级为「Content/Style/Advanced」，支持容器与响应式样式覆盖；样式白名单校验与受控 CSS 输出要求保持。
- `block-editor-wysiwyg`: 画布真实渲染、浮动工具条、整页预览、画布内变体配置与 AI 协助迁移到统一编辑器并继续满足既有场景。
- `block-canvas-layout`: 缩放/平移/全屏/设备预览与自由画布坐标兼容在统一编辑器中保留。

## Impact

- **数据库**：新增 `migrations/29_element_templates.sql`（`element_templates`、`element_revisions` + 索引，全部 `IF NOT EXISTS` 幂等）；现有表与数据不迁移。
- **PHP 后端**：新增 `app/ElementDocument.php`、`app/ElementRenderer.php`、`app/ElementTemplates.php`、`app/ElementBindings.php`、`app/ElementPortability.php`、`app/DesignTokens.php`（最终命名以 design 阶段为准）；扩展 `app/Blocks.php`（控件元数据/响应式清洗/绑定渲染）、`app/PageDesign.php`、`app/Render.php`、`app/Templates.php`、`app/Controllers/PublicSite.php`、`app/Controllers/Admin.php`、`app/Controllers/Mcp.php`；`public/index.php` 新增路由与保留词。
- **前端**：新增 `public/assets/elementor.js` + `elementor.css`（或并入 `app.css`）；旧 `blocks.js`/`page_design.js`/旧模板表单与旧编辑器视图在平价验收后删除；新增编辑器壳 `views/pages/elementor_editor.php`、站点主题新视图、模板库/主题模板/导入导出/修订页面；更新 `page_design_edit.php`(删除后由新壳替代)、`entry_blocks.php`(删除后替代)、`templates.php`、`_sidebar.php`、`docs.php`。
- **测试/工具**：新增 Elementor 专项测试若干并接入 `scripts/verify.sh`；MCP 工具清单与文档同步；审计日志记录模板/导入导出操作。
- **兼容性**：存量 `entries._blocks`、`page_designs`、`templates` 渲染结果保持回归零破坏；新功能为增量路径，旧模板 body/`[[tag]]`/旧后台路由继续可用。
```

## openspec/changes/elementor-editor-system/design.md

- Role: open-design-notes
- Source: openspec/changes/elementor-editor-system/design.md
- Lines: 1-184
- SHA256: d9b7027d52ab2931bd6a8874330ae24487c40e80ea88db6e480ecd813a0d2087

```md
# Design (High-Level): elementor-editor-system

> 本文是 Open 阶段的高层架构决策。详细技术方案（Design Doc）将在 Design 阶段通过 brainstorming 产出并以 `docs/superpowers/specs/` 为准。

## Context

- **技术栈**：PHP 8 + SQLite（无框架）、服务端渲染后台（`views/`）+ 原生 JS（无前端构建链）、多站点隔离（所有表带 `site_id`）、白名单净化（`Str::h`/`Render::sanitizeHtml`/`Blocks::cleanStyle`/`Conditions`）、测试为 `tests/*.php` 脚本 + `scripts/verify.sh`。
- **现有内容编辑**：
  - 条目正文：`entries.data_json._blocks`（扁平块数组，16 组件，`app/Blocks.php` 定义/清洗/渲染，`public/assets/blocks.js` 卡片列表 + 右栏 + 自由画布/全屏/设备预览 + 分身/AI）。
  - 整页/首页设计：`page_designs`（`blocks_json = {sections:[{id,settings,columns:[{id,width,blocks:[]}]}]}`，`app/PageDesign.php` 渲染；`page_design.js` 仅最小属性面板实现）。
- **现有模板**：`templates` 表 = 站点外观主题（12 个 `SLOTS` tokens + 自定义 CSS + HTML 骨架 `body` + `[[tag]]` 模板标签 + layout 预设）；编辑为表单 + iframe 预览；没有可复用模板、主题部件、显示条件、导入导出。
- **现有前台渲染**：`PublicSite::build` 按 Host/路径解析站点并渲染：首页优先 `page_designs.slug=home`，其它 `/design/{slug}`、条目、集合、模板 body 回退 `views/site.php`；`Render::entryBody` 优先块文档。
- **现有动态能力**：`TemplateTags`（`[[field:...]]`/`[[list:...]]`/`[[media:...]]` 等）、`Conditions`（访客/请求条件，`MACHINE_FIELDS` 拒绝）、`Variants`（target=block/tag/soul 的条件覆盖）、`Shortcodes`、媒体 `/media/{id}`、多语言 `locale`。
- **现状缺口**：模型/编辑器/模板/绑定/导入导出/主题部件均不完整；本次需在不动旧数据前提下补齐统一体系。

## Goals / Non-Goals

**Goals:**

- 统一文档模型（`ElementDocument`）：现有 `sections > columns > blocks` 的向后兼容扩展版本，支持嵌套容器、`template_ref`、`loop`、响应式样式、字段绑定与节点级条件。
- 统一渲染（`ElementRenderer`）：内容与模板共用一条渲染管线，复用 `Blocks::renderBlock` 与现有 16 组件、条件分身、模板标签；`PageDesign::render`、`Render::entryBody`、主题模板渲染全部委托它。
- 统一编辑器（`elementor.js`）：三栏布局 + 右栏 Content/Style/Advanced + 设备切换/响应式 + 拖拽/键盘兜底 + 导航器 + 撤销重做 + 全局样式 + 模板库插入 + 预览/发布；服务端渲染首屏 + 同源 AJAX 片段刷新保证所见即所得。
- 模板体系：新表 `element_templates` 同时承载可复用模板库（page/section/container/widget）与主题模板（header/footer/single/archive/page/404）+ 显示条件/优先级/状态；通用 `element_revisions` 为模板/页设计/条目块保存快照（每目标保留 20 条，可恢复）；`PublicSite` 按条件解析主题部件并回退旧渲染。
- 全局令牌（`DesignTokens`）：在 `Templates::SLOTS` 基础上扩展并统一站点全局令牌 + 文档级覆盖，输出 CSS 变量与响应式规则。
- 动态绑定（`ElementBindings`）：字段绑定 `entry_field`/`site_field`/`term_field`/`token`/`template_tag`；`loop` 容器按集合迭代条目并用逐项上下文渲染子节点。
- 导入导出：`anglersites.elementor/v1` JSON，导出单/多模板与整文档，导入走同一规范化/清洗、ID 重映射、`copy|overwrite` 策略、错误报告与审计。
- MCP/后台/文档/测试同步补齐；旧路由、旧数据、旧模板 body 与 `[[tag]]` 零回归。

**Non-Goals:**

- 不导入 WordPress Elementor 原生 `.json`，不兼容第三方 Elementor 插件/小工具。
- 不做多人实时协同、评论/审阅工作流、独立移动端内容与细粒度权限体系。
- 不做媒体文件与模板一起打包迁移（保留 `/media/{id}` 引用并提示）。
- 不引入前端框架/打包链；不提供 PHP 模板代码编辑。
- 不做全站 Elementor 风格的像素级复刻（保留本系统 UI 风格与现有后台外壳）。

## Decisions

### D1. 文档模型：扩展 `page_designs` 格式为 v2，而非另起一套平行格式

- **决定**：统一文档 `ElementDocument`（版本 `version: 2`）保留 `sections[].columns[].blocks[]` 结构；`blocks` 中除 16 个现有组件外，新增结构节点：
  - `container`：可嵌套容器（`layout`/`style`/`children`/`columns`，最大深度 3，节点总数上限与现有 `MAX_SECTIONS/MAX_COLS/MAX_BLOCKS` 对齐），可放组件或子容器；
  - `template_ref`：引用 `element_templates` 中的可复用模板（`template_id`、可选 `overrides`/`detach` 语义、循环深度保护）；
  - `loop`：引用集合（`collection`、`limit`、`order`、`where?`、`empty_blocks`），子节点按条目上下文重复渲染。
- **兼容**：旧 `page_designs` 文档读取时按 v1 规范化；旧 `entries._blocks` 扁平数组通过适配器包成单 section + 单 column，保存时仍写回 `_blocks`（不改变条目存储形态）；未知字段/组件按白名单清洗或丢弃；节点 ID 稳定且可作 `variants.target_ref`。
- **备选**：新建完全独立的 Elementor 文档表与模型（迁移成本高、双渲染分裂）；直接改名为 Elementor 原生结构（破坏旧文档）——均不采用。

### D2. 控件/样式元数据驱动，PHP 为唯一事实来源

- **决定**：扩展 `Blocks::defs()` 的元数据（内容字段 `fields` + 新增样式/高级控件元数据、分组、图标、支持能力如 `supports.responsive`/`supports.binding`），新增统一配置端点（如 `GET /admin/s/{site}/elementor/config`）输出组件目录、结构节点、样式 schema、令牌定义给前端；编辑器不硬编码组件表单。
- 安全：所有输入经服务端 `ElementDocument` + `Blocks` 白名单清洗；新增 `style.responsive.{tablet,mobile}` 清洗与 CSS 生成；自由画布坐标/响应式样式仍受数值钳制与白名单控制；文本/HTML 输出走既有净化。

### D3. 存储分层与适配器

- **内容**：
  - 条目正文：保持 `entries.data_json._blocks`；适配器读取为统一文档、保存时解包回 `_blocks`，旧 API/测试不受影响。
  - 整页/首页设计：保持 `page_designs` 表；`blocks_json` 存 v2 文档（可含嵌套/模板引用/循环/绑定），`settings_json` 继续存 `noindex`/`tokens` 并扩展全局样式覆盖；CAS `_rev` 不变。
- **模板**：新增表，不混用现有 `templates`（站点皮肤）：
  - `element_templates`：`id`、`site_id`、`kind`（`library` / `theme`）、`type`（library: `page|section|container|widget`；theme: `header|footer|single|archive|page|404`）、`name`、`doc_json`、`settings_json`、`conditions_json`、`status`（`draft|published`）、`priority`、`_rev`、`created_at`、`updated_at`、`deleted_at`。
  - `element_revisions`（通用修订，覆盖 `template|page_design|entry_blocks`）：`id`、`site_id`、`target_type`、`target_id`、`rev`、`label`、`doc_json`、`settings_json`、`created_at`（每次保存快照，每目标保留最近 20 条，支持恢复产生新 rev/快照）。
  - 索引：`(site_id, kind, type, status)`、`(site_id, updated_at)`、`(site_id, target_type, target_id, rev)`；迁移全部 `IF NOT EXISTS` 幂等。
- **全局令牌**：站点全局令牌存 `settings` 键 `design.tokens`（JSON）；优先级：`Templates::SLOTS` 默认值 < 当前生效主题模板 tokens < 站点全局 `design.tokens` < 文档 `settings.tokens` 覆盖；`DesignTokens` 统一解析并生成 `:root`/作用域 CSS；扩展令牌注册表（保留现有 12 个键名与默认值，新增令牌按需增量加入并带默认值，避免破坏旧站点）。
- **模板删除**：软删；被引用 `template_ref` 缺失时前台输出空并记录诊断，编辑器给出缺失提示；修订随软删保留。

### D4. 数据流与渲染管线

```
                  ┌──────────────────────────── 编辑器前端 (elementor.js) ───────────────────────────┐
                  │ 状态: {doc, settings, selection, device, history, dirty, rev, mode}                    │
                  │ 左: 组件/结构/模板库  中: 画布(服务端渲染片段+拖拽)  右: Content/Style/Advanced        │
                  └───────────────┬──────────────────────────────────────────────▲────────────────────────┘
                                  │ 保存 JSON (CSRF + _rev)                      │ 渲染片段 / 预览
                                  ▼                                              │
   HTTP 路由 → Admin 控制器 → ElementDocument::normalize → 存储适配器（entry._blocks / page_designs / element_templates）
                                  │
                                  ▼
   PublicSite::build / Preview / Render::entryBody
        │
        ├─ 主题模板解析（ElementTemplates::resolveThemePart）：
        │     type=header/footer/single/archive/page/404 按 conditions + priority 匹配已发布模板
        │     命中 → 渲染该模板文档；未命中 → 回退旧 views/site.php / Templates.body / page_designs
        │
        └─ ElementRenderer::render(doc, ctx)
              ctx = {site, siteId, entry, term, loopItem, conditions(visitor ctx), tokens, locale}
              遍历节点：
                section/columns/container → 递归渲染子节点 + style/responsive CSS + when 条件
                template_ref → 取模板文档（请求内缓存；深度/环检测）→ 在原上下文渲染
                loop → 按集合查询已发布条目（site/locale/limit/order）→ 每项作为 loopItem 渲染子节点
                widget → ElementBindings 解析 bindings（entry/site/term/token/template_tag + fallback）
                         → Blocks::renderBlock（复用 16 组件、样式、变体、自由画布）
              when 条件：复用 Conditions::matches + soul:xxx；MACHINE_FIELDS 拒绝
```

- **主题模板解析顺序**：先按 `site_id` + `kind=theme` + `type=$part` + `status=published` + `deleted_at IS NULL` 过滤，再按 conditions 匹配（`targets`：`front|page|post|archive|404`；`collections`；`entries`；`languages`；`when` 内联或灵魂条件），按 `priority ASC`（数值小者先）、条件精确度（约束多者优先）、`updated_at DESC`、`id ASC` 确定性排序；`header/footer` 与 `single/archive/page/404` 分别解析。
- **回退**：现有 `page_designs.slug=home` 首页优先逻辑、`/design/{slug}`、条目/集合渲染、`views/site.php` 及 `theme_body` 均保留；主题模板仅在有匹配时接管对应部件（header/footer 注入新可选变量 `header_html`/`footer_html`；未命中走旧 header/footer）。
- **站点皮肤 `templates`**：保留现有表与 `Templates::active` 行为（tokens/CSS/body/layout）；旧 `template_edit.php` 表单由新站点主题编辑视图替代（同一统一壳视觉/顶栏/令牌/标签插入/iframe 实时预览），不强行转为文档树。
- **预览**：编辑器/后台预览复用 `Preview` 路由/`PublicSite::build` 的临时上下文（可传 sample entry/collection/term），不写统计、不改变线上判定。

### D5. 编辑器前端架构（原生 JS）

- **入口**：`views/pages/elementor_editor.php` 输出壳 + `window.__ELEMENTOR = {mode, doc, settings, tokens, widgetCatalog, templateCatalog, saveUrl, renderUrl, configUrl, previewUrl, csrf, rev, ...}`；`mode` = `entry_blocks | page_design | template_library | theme_template | site_theme`（站点皮肤模式复用统一壳的令牌/CSS/body 编辑与预览）。
- **状态与操作**：单例 store（文档树、选中节点、设备、历史快照栈上限 50、脏标记、rev）；动作：新增/移动/复制/删除/改字段/改样式/改绑定/改条件/存为模板/插入模板/撤销重做；所有变更同步到 DOM 标记并序列化为 JSON 提交。
- **画布**：首屏由 PHP 用 `ElementRenderer` 真实渲染（包裹 `data-el-id` 覆盖层）；结构变更后通过防抖（约 250ms）AJAX `POST /admin/s/{site}/elementor/render` 取同源片段刷新，保证画布=前台；拖动用 HTML5 DnD + 放置指示线，提供上下移/键盘兜底；保留缩放/平移/全屏/自由画布开关。
- **检查器**：Content（`defs().fields` 自动控件）/ Style（通用 + 组件样式 schema，设备切换写入节点 `responsive.tablet|mobile`）/ Advanced（锚点/条件/绑定/结构节点设置）；全局样式令牌面板独立 tab（站点全局 / 当前文档作用域）。
- **模板交互**：模板库面板（搜索/类型筛选/缩略预览）支持插入（默认 `template_ref` 链接，可选分离展开复制节点并重映射 ID）；选中节点/整文档可「存为模板」；缺失模板/循环引用在画布显示友好占位与提示。
- **保存/冲突**：保存成功后更新 `_rev`；409 版本冲突给出「重新加载最新 / 放弃修改」选择（不静默覆盖）；离开脏状态提醒；保存成功写入 `element_revisions` 快照，编辑器提供历史版本抽屉/恢复入口。
- **旧入口与退役**：`/page-designs/{id}/edit`、`/page-designs/home`、`/entries/{id}/blocks` 渲染统一编辑器（mode/page 适配），`/templates/{id}`、`/templates/new` 渲染站点主题新视图；平价验收后**删除** `blocks.js`、`page_design.js`、旧 `template_edit.php`/`entry_blocks.php`/`page_design_edit.php` 及仅旧编辑器使用的路由/partial/样式；变体/AI/预览/模板标签等辅助端点保留并接入新壳。

### D6. 模板体系与导入导出

- **模板库**：列表按 `kind/type` 过滤 + 搜索 + 使用次数/引用提示；新建/编辑/复制/删除/导入导出；`save-as-template` 支持选区（容器/组件树）或整文档，存为 `library` 类型的 `section|container|widget|page` 模板。
- **主题模板**：后台「主题模板」页按 type 分组展示 header/footer/single/archive/page/404，条件编辑（复用现有条件字段/操作符与 `soul:` 引用），优先级/状态、预览（选样例条目/集合）；发布后可被 `PublicSite` 解析。
- **修订**：模板、整页设计、条目块保存成功时同事务写 `element_revisions`（每目标保留最近 20 条并自动清理）；后台/编辑器可查看并恢复（恢复经统一规范化与正常保存路径产生新 rev + 新快照）；站点隔离/权限校验。
- **导入导出格式**：
  ```json
  {
    "format": "anglersites.elementor/v1",
    "version": 1,
    "exported_at": "2026-12-17T00:00:00+08:00",
    "templates": [ { "kind": "library|theme", "type": "section|...", "name": "...", "doc": {...}, "settings": {...}, "conditions": {...}, "status": "draft", "priority": 100 } ],
    "page_designs": [ { "name": "...", "slug": "...", "doc": {...}, "settings": {...} } ]
  }
  ```
- **导入**：限制体积（≤ 2MB）与数量/结构；走 `ElementDocument::normalize` + settings/conditions 清洗；单数据库事务内完成，任一错误整批回滚并返回逐项错误（index/target/path/message）+ warnings；`copy`（默认）重映射模板/节点 ID 与本批内 `template_ref`，页设计新 ID + slug 冲突自动后缀，模板默认 `draft`；`overwrite` 仅对显式匹配且 kind/type 一致的目标模板更新并校验当前 `_rev`，冲突则失败回滚；保留 `/media/{id}` 引用并提示跨站媒体不保证可用；写审计日志；所有写入强制当前站点 `site_id`。
- **导出**：不包含站点密钥/令牌/敏感设置；单模板、筛选多模板或整页设计文档；后台下载 JSON；MCP 工具可直接返回 JSON。

### D7. 动态绑定与条件

- **绑定存储**：组件 `data` 存字面值/回退；`bindings` 为 `{fieldKey: {source, key, args?}}`；白名单 `source`：`entry_field`（当前条目/loopItem 字段）、`site_field`（name/url 等白名单）、`term_field`（归档分类/标签）、`token`（全局/文档令牌）、`template_tag`（复用 `TemplateTags`，key 受标签目录/长度限制）。
- **解析**：`ElementBindings::resolve(block, ctx)` 在 `Blocks::renderBlock` 前替换字段值，按目标字段类型清洗（文本/URL/图片/富文本/HTML），不合法回退字面值；输出仍由 `Blocks::renderBlock` 净化。
- **loop**：`loop` 节点 `settings = {collection, limit(1-50), offset(0-1000), order(recent|oldest)}`；查询 `entries`（`site_id` + collection slug 解析 + `status=published` + `deleted_at IS NULL` + locale 匹配 + limit/offset/order），无结果渲染 `empty_blocks`；循环内条目为 `loopItem` 上下文，可访问 `entry_field` 绑定与 `when` 条件；禁止嵌套 loop（规范化丢弃内层）；条目数量/都按上限保护；不写统计。
- **when 条件**：section/column/container/template_ref/loop/widget 均支持 `when`（内联条件表达式或 `soul:xxx`），复用 `Conditions::matches` 与现有 `MACHINE_FIELDS` 拒绝逻辑；模板显示条件使用同一条件结构但上下文为页面/条目/归档信息。

### D8. 路由、权限、MCP 与文档

- **后台路由**（示例，最终以 implementation 为准）：
  - `GET /admin/s/{site}/templates/library`、`/templates/library/new`、`/templates/library/{id}/edit`、POST 保存/复制/删除/恢复修订；
  - `GET /admin/s/{site}/templates/theme`、`.../theme/new|{id}/edit`、POST 保存/状态/条件/优先级/复制/删除/恢复修订；
  - `POST /admin/s/{site}/elementor/render`（片段渲染）、`GET /admin/s/{site}/elementor/config`（目录/元数据）、`POST /admin/s/{site}/elementor/import`、`POST /admin/s/{site}/elementor/export`（或 templates/export）；
  - 现有 `/page-designs/*`、`/entries/{id}/blocks`、`/templates/{id}`、`/templates/new` 保留 URL 并挂载统一编辑器/站点主题新视图；保存端点兼容 JSON（编辑器请求）与旧 303 重定向。
  - 所有写操作：登录 + 站点权限 + CSRF + 站点归属校验 + CAS `_rev`/rev；危险操作（删除/覆盖导入/恢复修订）确认。
- **MCP**：新增 `element_template_list/get/create/update/delete/duplicate/export/import`（`kind=library|theme` 统一承载）、`page_design_list/get/save/delete`、`entry_blocks_get/save`，复用现有 token/scope 与 `site_id` 隔离；输入 schema 完整暴露 doc/settings/conditions/format。
- **文档**：`views/pages/docs.php` 与 `/skills.md`（MCP 文本说明）补第 13 节：Elementor 文档格式、模板库/主题模板与显示条件、全局令牌、动态绑定/loop、导入导出、MCP 工具；`AGENTS`/项目文档若涉及约定再补。

### D9. 测试策略

- **单元/渲染（无 HTTP）**：
  - `tests/elementor_document_test.php`：v2 规范化/兼容 v1 与 `_blocks`、容器嵌套/深度/上限、template_ref/loop/bindings/responsive 清洗、非法值拒绝、ID 稳定。
  - `tests/elementor_template_test.php`：`element_templates` CRUD/CAS/软删/复制/站点隔离、模板库插入/分离、主题模板全量类型匹配（targets/collections/entries/languages/when、优先级/精确度）、无匹配回退、`element_revisions` 模板/页设计/条目块快照与恢复/保留 20 条。
  - `tests/elementor_binding_test.php`：各绑定数据源、fallback、loop 查询/空态/上限、条件门控（含 soul 与机器字段拒绝）、XSS/非法 URL 清洗。
  - `tests/elementor_import_export_test.php`：导出→导入 roundtrip、copy ID 重映射与 `template_ref` 重映射、overwrite 冲突、非法/超限 JSON/事务回滚、跨站隔离、条件/绑定/响应式保留。
- **HTTP/后台（脚本 + 内置服务器）**：编辑器壳/配置/片段渲染/保存 JSON/CSRF/CAS 409、模板库/主题模板/导入导出/修订恢复页面与路由、旧 URL（page-designs/entries blocks/templates）渲染新界面、辅助路由（变体/AI/预览/标签）可用、旧编辑器资源已删除、权限/站点隔离。
- **回归**：`page_design_test`、`home_design_test`、`blocks_test`、`blocks_render_test`、`blocks_editor_test`、`blocks_design_test`、`blocks_wysiwyg_test`、`template_tags_test`、`layout_test`、`i18n_test`、`migrate_test`、`e2e`；新测试全部接入 `scripts/verify.sh`。
- **验收演示**：新建/编辑整页设计（嵌套容器 + 响应式）、条目正文用统一编辑器、保存/插入/分离可复用模板、配置 header/footer/single 主题模板并预览命中、导出再导入、绑定 `entry_field`/`loop` 渲染。

### D10. 分阶段实施顺序

1. **文档模型 + 渲染内核 + 令牌**（数据兼容基座）→ 2. **模板后端/主题模板解析**（`element_templates` + PublicSite 接入）→ 3. **动态绑定/loop** → 4. **统一编辑器前端/后台壳与旧入口接入** → 5. **导入导出** → 6. **MCP/文档/测试/清理**。每阶段独立测试、可回退；数据库为纯新增，旧路径始终可回退。

## Risks / Trade-offs

- **范围大，易做成半成品** → 分阶段任务与验收点；统一渲染器避免前后端/内容模板渲染分叉；每阶段有测试与手工验收路径。
- **原生 JS 编辑器复杂度高（拖拽/撤销/响应式/导航器）** → 状态 store + 明确动作集；首屏与片段渲染复用 PHP 保证 WYSIWYG；旧辅助端点保留接入新壳；历史栈限长；旧编辑器删除前完成全量回归与手工验收。
- **三套数据形态（`_blocks`/`page_designs`/`element_templates`）适配易漏** → 所有读写只经适配器 + 规范化；对旧格式做回归测试；条目正文不改变存储结构。
- **模板引用循环/深嵌套/大节点导致性能或栈溢出** → template_ref 深度与环检测、请求内模板缓存、节点/字节上限、渲染超限降级/报错；画布刷新防抖。
- **主题模板条件匹配歧义** → 确定性排序（priority ASC + 条件精确度 + updated_at DESC + id ASC）与后台命中预览/诊断；无匹配始终回退旧渲染；显示条件复用现有字段/操作符避免语义漂移。
- **动态绑定注入/越权读取** → 数据源/字段白名单 + 站点与条目上下文约束；输出按既有净化；loop 查询强制 `site_id` + published + 条数上限；`MACHINE_FIELDS` 拒绝。
- **导入导出跨站问题（媒体 ID、集合引用、灵魂引用）** → 导出保留引用并校验；导入时提示/检查目标站缺失项；媒体打包不在范围；默认 copy 模式重映射 ID 避免覆盖。
- **迁移与回归风险** → 迁移仅新增表（`IF NOT EXISTS`），不 ALTER 旧表；旧渲染回退；lock-step 回归既有测试；可禁用新入口回滚。
- **令牌扩展可能破坏旧站点外观** → 保留现有 12 个 SLOT 键名/默认值与 `Templates::css` 输出；新令牌只做默认值兜底，文档/站点覆盖需显式设置；回归 `theme_default_test`/`layout_test`。

## Migration Plan

- **数据库**：新增 `migrations/29_element_templates.sql`，创建 `element_templates`、`element_revisions` 及索引（全部 `CREATE TABLE/INDEX IF NOT EXISTS`，幂等）；不修改现有表与数据。`DesignTokens` 的站点全局令牌存 `settings` 新键 `design.tokens`，缺省时完全沿用现有主题模板 tokens。
- **代码部署**：纯新增类/路由/视图/JS 与兼容改造；旧 URL 切到统一编辑器/站点主题新视图，平价验收后删除旧编辑器文件与死路由；旧渲染回退（`views/site.php`、`Templates.body`、`[[tag]]`、`/design/{slug}`、`page_designs.home`）保留。
- **回滚**：代码回退到变更前版本；新增表可保留（不影响旧逻辑）或按需清理；无旧数据迁移需回滚；旧编辑器文件随代码回退恢复。
- **验证**：`php bin/migrate.php` 幂等验证 + `bash scripts/verify.sh 8100`（PHP lint + 迁移 + 专项 + e2e），新增测试全部接入。

## Open Questions（留给实现者的细节，不影响已确认设计）

- 最终类/文件命名（`ElementDocument`/`ElementRenderer`/`ElementTemplates`/`ElementBindings`/`ElementPortability`/`DesignTokens`）与辅助方法并入 `Blocks`/`PageDesign` 的具体边界（按 Design Doc 建议落位即可）。
- 新增全局令牌的最终清单/默认值（须保留现有 12 个 `SLOTS` 键名与默认不变）与样式控件可用令牌引用的细化表现。
- 编辑器 JS 文件是否拆分多文件、历史/防抖精确参数、loop 排序与 i18n/locale 过滤实现细节（与 `Entries::publicList` 语义一致即可）。
- 站点外观主题新视图是否复用统一壳全部组件还是独立简洁视图（须保留 tokens/CSS/body/标签插入/iframe 实时预览并删除旧 `template_edit.php`）。
```

## openspec/changes/elementor-editor-system/tasks.md

- Role: tasks
- Source: openspec/changes/elementor-editor-system/tasks.md
- Lines: 1-64
- SHA256: e1dc8c2c6e4e65e32bbec8c5cce2217c6d95525f099e597b78e63d842e67367d

```md
# Tasks: elementor-editor-system

## 1. 数据模型与迁移

- [ ] 1.1 新增 `migrations/29_element_templates.sql`：`element_templates`（`id/site_id/kind/type/name/doc_json/settings_json/conditions_json/status/priority/_rev/created_at/updated_at/deleted_at` + 索引）与通用 `element_revisions`（`id/site_id/target_type/target_id/rev/label/doc_json/settings_json/created_at` + 索引），全部 `IF NOT EXISTS` 幂等；不改旧表
- [ ] 1.2 定稿并文档化统一 Elementor 文档规范 v2（版本、节点类型 `section/column/container/template_ref/loop` + 16 组件、ID 规则、`style`/`responsive`/`bindings`/`when`、上限常量与错误码）
- [ ] 1.3 实现 `app/ElementDocument.php`：v2 文档 normalize/校验、v1 `page_designs` 兼容、`entries._blocks` 适配器（读取包装单 section/单 column、保存解包回 `_blocks`）、样式/响应式/绑定/条件/上限清洗、diagnostics
- [ ] 1.4 新增 `tests/elementor_document_test.php`：规范化、v1/`_blocks` 兼容与往返、嵌套容器/深度/上限、非法值丢弃/裁剪、ID 稳定；并接入 `scripts/verify.sh`

## 2. 统一渲染内核与全局令牌

- [ ] 2.1 实现 `app/ElementRenderer.php`：section/column/container 递归渲染、复用 `Blocks::renderBlock`（16 组件 + 自由画布 + 变体）、`style` 与受控响应式 CSS（tablet ≤1024px / mobile ≤640px）、节点级 `when` 条件门控
- [ ] 2.2 实现 `template_ref`（同站加载/请求内缓存/深度 ≤5/循环检测/缺失与未发布降级/诊断）与 `loop`（集合 slug、published、site 隔离、locale、limit ≤50/offset、order、逐项 loopItem、empty_blocks、禁嵌套）
- [ ] 2.3 接入现有路径：`PageDesign::render` 委托 `ElementRenderer`；`Render::entryBody` 的 `_blocks` 路径走统一渲染器并保留 portableText/旧 body 回退；保持旧 `page_designs`/`entries._blocks` 渲染语义兼容
- [ ] 2.4 实现 `app/DesignTokens.php`：扩展/保留 `Templates::SLOTS` 注册表与默认值、站点 `design.tokens` + 文档 `settings.tokens` 覆盖优先级、受控 CSS 变量输出；`Templates::css` 兼容
- [ ] 2.5 补充渲染测试（可并入 document/template 测试）：容器嵌套/模板引用/loop/响应式 CSS/when（含 soul/机器字段拒绝）/自由画布/令牌优先级与旧数据兼容；回归 `page_design_test`/`home_design_test`/`blocks_render_test`

## 3. 模板库、主题模板与修订

- [ ] 3.1 实现 `app/ElementTemplates.php` CRUD：站点归属校验、CAS `_rev`、软删、复制、列表/搜索/筛选（kind/type/status）、站点隔离与审计日志
- [ ] 3.2 实现通用修订：模板/整页设计/条目块保存成功同事务写 `element_revisions` 快照、按目标保留最近 20 条清理、列表/恢复接口（恢复经统一规范化并生成新 rev/快照、跨站与权限校验）
- [ ] 3.3 实现模板库复用：选区/整文档存为 library 模板、按 kind/type 插入、`template_ref` 链接与 detach 分离展开（节点 ID 重映射）、缺失/未发布模板诊断
- [ ] 3.4 实现主题模板条件模型：全量类型 `header/footer/single/archive/page/404` + `conditions_json`（targets/collections/entries/languages/when/soul）清洗、优先级/精确度确定性排序与状态/预览支撑
- [ ] 3.5 实现 `PublicSite::build` 主题模板解析与回退：按上下文解析 header/footer/single/archive/page/404，header/footer 注入 `views/site.php`（新增可选 `header_html`/`footer_html`），单页/归档/页面主体替换，404 模板；未命中回退现有 path（home 设计、模板 body、条目渲染、内置 404）；预览只读
- [ ] 3.6 新增 `tests/elementor_template_test.php`：模板 CRUD/CAS/软删/复制/站点隔离、插入/分离/缺失、主题模板全量类型匹配/优先级/精确度/回退、`element_revisions` 快照/恢复/保留 20

## 4. 动态内容绑定与循环

- [ ] 4.1 实现 `app/ElementBindings.php`：`entry_field/site_field/term_field/token/template_tag` 绑定解析、字段/数据源白名单、fallback、按目标字段类型清洗、loopItem 上下文
- [ ] 4.2 在 `ElementRenderer`/`Blocks::renderBlock` 前接入绑定解析（when → applyVariant → 绑定 → renderBlock）；无 `bindings` 旧块输出保持不变
- [ ] 4.3 将 `when` 条件扩展到 section/column/container/template_ref/loop/组件并确认 `MACHINE_FIELDS` 拒绝；模板显示条件复用同一条件清洗/匹配
- [ ] 4.4 新增 `tests/elementor_binding_test.php`：五类数据源、fallback、非法 source/字段/URL/HTML 清洗、loop 查询/空态/上限/站点隔离、条件门控、无条目上下文（header）降级

## 5. 统一编辑器（前端 + 后台）

- [ ] 5.1 扩展 `Blocks`/schema 元数据与 `GET /admin/s/{site}/elementor/config`：组件字段目录与样式/高级控件 schema、结构节点、令牌定义、模板库目录、模式能力与上限供编辑器与检查器消费
- [ ] 5.2 新增编辑器壳 `views/pages/elementor_editor.php`：三栏布局 + 顶栏（设备/整页预览/全屏/撤销重做/存为模板/保存/发布）+ 配置注入 `window.__ELEMENTOR` + 弹窗/抽屉容器（预览/存为模板/冲突/修订）
- [ ] 5.3 实现 `public/assets/elementor.js` 核心：状态 store（文档树/选中/设备/脏标记/rev/历史 50 步）、动作集、序列化、撤销重做、保存（CSRF + `_rev`/rev CAS）与 409 冲突提示、未保存离开确认
- [ ] 5.4 实现左面板（组件分类/结构节点/模板库搜索筛选）+ 拖拽放置与跨容器重排（HTML5 DnD + 放置指示）+ 键盘/按钮兜底 + 导航器树
- [ ] 5.5 实现右栏检查器 Content/Style/Advanced：元数据驱动字段控件、样式与设备切换写入 `responsive.tablet|mobile`、高级（锚点/when/bindings/template_ref/loop/container 设置）、节点双向同步
- [ ] 5.6 实现画布：首屏服务端真实渲染 + `POST /admin/s/{site}/elementor/render` 防抖片段刷新（错误保留上一画布）、选区/悬浮工具条、缩放/平移/全屏/设备宽度、模板缺失/循环占位诊断、全局样式令牌面板（站点/文档作用域）
- [ ] 5.7 新增后台页面与路由：模板库列表/新建/编辑/复制/删除/预览、主题模板列表/条件编辑器/优先级/状态/预览、导入导出页、修订历史抽屉/恢复；侧栏导航、空态、危险操作确认与统一反馈
- [ ] 5.8 旧入口迁移：`/page-designs/{id}/edit`、`/page-designs/home`、`/entries/{id}/blocks` 渲染统一编辑器（mode=page_design/entry_blocks，保持 `_blocks` 存储与变体/AI/整页预览入口）；`/templates/{id}`、`/templates/new` 改用站点主题新编辑视图（保留 tokens/CSS/body/标签插入/iframe 预览）
- [ ] 5.9 新增编辑器/后台 HTTP 测试：各模式壳渲染与 `__ELEMENTOR` 注入、config/render 端点鉴权/CSRF/体积限制/只读预览、保存 JSON 与 409、CSRF 拒绝、模板库/主题模板/导入导出/修订页面权限与站点隔离、旧 URL 渲染新界面
- [ ] 5.10 平价验收后删除旧编辑器实现：`public/assets/blocks.js`、`page_design.js`、旧 `template_edit.php`/`entry_blocks.php`/`page_design_edit.php`、仅旧编辑器使用的 partial/路由/handler/样式；确认辅助端点（变体/AI/预览/模板标签/站点主题保存）仍可访问

## 6. 模板导入导出

- [ ] 6.1 实现 `app/ElementPortability.php` 导出：`anglersites.elementor/v1`（`format/version/exported_at/templates[]/page_designs[]`），单条/批量/筛选，排除敏感信息，媒体保留 `/media/{id}`
- [ ] 6.2 实现导入：≤2MB 与数量/结构校验、统一 normalize/条件/设置清洗、`copy|overwrite` 策略、ID 与 `template_ref` 重映射、原子事务、逐项错误/warnings、模板默认 draft、审计与站点隔离
- [ ] 6.3 实现后台导出下载与导入界面（上传/粘贴 JSON + mode 选择）及路由；模板库/主题模板/整页设计入口
- [ ] 6.4 新增 `tests/elementor_import_export_test.php`：roundtrip、copy 引用重映射、overwrite 更新/冲突回滚、非法/超限/跨站、条件/绑定/响应式保留

## 7. MCP、文档与自动化

- [ ] 7.1 扩展 MCP 工具：`element_template_list/get/create/update/delete/duplicate/export/import`（kind=library|theme）、`page_design_list/get/save/delete`、`entry_blocks_get/save`，完整输入 schema 与 token/scope/站点隔离
- [ ] 7.2 更新使用文档：`views/pages/docs.php` 与 `/skills.md`/MCP 文本补 Elementor 文档格式、模板库/主题模板与条件、全局令牌、绑定/loop、修订、导入导出、MCP 工具章节
- [ ] 7.3 补充 MCP 冒烟/工具清单测试（工具 schema、按站点隔离、导出/导入结构一致）

## 8. 验证与收尾

- [ ] 8.1 将全部新增测试接入 `scripts/verify.sh` 并全量回归既有测试（`page_design_test`、`home_design_test`、`blocks*`、`template_tags_test`、`layout_test`、`i18n_test`、`migrate_test`、`admin_test`、`e2e` 等）
- [ ] 8.2 统一新编辑器/渲染样式与响应式规则（`.el-*`/`.elementor-*` 及 drawer/检查器/画布），清理旧 `.blk-*`/旧模板样式，并核查旧资源引用清零
- [ ] 8.3 完成验收演示并记录：整页设计（嵌套容器 + 响应式）、条目正文统一编辑（变体/AI/整页预览）、模板库保存/插入/分离、主题模板 header/footer/single/404 条件命中与回退、站点+文档令牌、动态绑定/loop、导出→导入副本、修订恢复
```

## openspec/changes/elementor-editor-system/specs/admin-editor/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/admin-editor/spec.md
- Lines: 1-52
- SHA256: e505b49c50e2881229cb8cde65ba93ae21160da099dc397a956725806c5ecd39

```md
# admin-editor delta spec

## MODIFIED Requirements

### Requirement: 块编辑器支持拖拽排序
统一编辑器 SHALL 允许通过拖拽重排文档节点（section / column / container / 组件块 / template_ref / loop），保存后节点顺序 MUST 与拖拽后的可见顺序一致；必须保留键盘可达的上移/下移与导航器兜底。

#### Scenario: 拖拽改变节点顺序并保存
- **WHEN** 拖动一个节点到同容器或其他容器的新位置并保存
- **THEN** 保存后的文档顺序等于拖拽后的顺序
- **AND** 各节点数据（id/type/data/settings）仍完整无丢失

#### Scenario: 键盘兜底可用
- **WHEN** 用户不使用拖拽而点上移/下移按钮或使用键盘/导航器移动
- **THEN** 节点顺序同样改变并可保存

### Requirement: 块属性在右侧面板编辑
统一编辑器 SHALL 在右侧检查器展示并编辑当前选中节点（section/column/container/组件块/template_ref/loop）的属性；右栏编辑 MUST 与画布节点数据同步，保存时 MUST 提交整份文档（不只选中节点）。

#### Scenario: 选中节点在右栏编辑并保存
- **WHEN** 点选某节点并在右栏修改其字段后保存
- **THEN** 该节点字段更新生效
- **AND** 其他未选中节点的数据同样被完整提交

#### Scenario: 整份文档提交
- **WHEN** 仅选中一个节点并保存
- **THEN** 提交内容包含文档全部节点，未选中节点数据/顺序与保存前一致

### Requirement: 画布内块分身配置与命中预览
统一编辑器 SHALL 允许在右侧检查器或画布内就地配置选中块的分身（新建/启停/删除），并展示该块分身在此基础上模拟条件下的命中状态；预览 MUST 为只读，不写统计、不改变线上判定；分身操作 MUST 复用现有块分身端点。

#### Scenario: 右栏新建/停用块分身
- **WHEN** 在某块检查器或画布内新增或停用其分身
- **THEN** 该操作复用现有块分身端点并生效
- **AND** 画布内可见该块的分身命中状态

#### Scenario: 命中预览只读
- **WHEN** 查看某块分身的命中状态
- **THEN** 仅读取诊断信息，不写入访问统计、不产生审计写操作

## ADDED Requirements

### Requirement: 统一编辑器后台入口与导航
后台 SHALL 将整页设计（含首页设计）、条目块、模板库与主题模板的编辑入口统一接入新编辑器（站点外观主题使用新的站点主题编辑视图），并在侧栏/模板区域提供模板库、主题模板与导入导出入口；旧编辑器路由 URL MUST 保持可访问并渲染新界面；危险操作（删除、覆盖导入、恢复修订）MUST 先确认，列表空态与成功/失败反馈 MUST 统一。

#### Scenario: 后台入口与侧栏导航
- **WHEN** 管理员进入站点后台
- **THEN** 可导航到模板库、主题模板与导入导出页面，并能从整页设计/首页设计/条目块/站点主题入口进入统一编辑界面

#### Scenario: 危险操作确认与反馈
- **WHEN** 执行删除模板、覆盖导入或恢复修订
- **THEN** 先显示确认提示，确认后执行并给出成功/失败反馈
```

## openspec/changes/elementor-editor-system/specs/block-canvas-layout/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/block-canvas-layout/spec.md
- Lines: 1-21
- SHA256: 3f549b1e107fd1ec6b5f1c465928f55e18f9fe7afe855b9991ee231c29d127eb

```md
# block-canvas-layout delta spec

## MODIFIED Requirements

### Requirement: 画布缩放与平移
统一编辑器画布 SHALL 提供缩放（25%–200%）与平移，节点坐标以设计单位存储，缩放 MUST NOT 改变存储数据（仅视口变换）。

#### Scenario: 缩放不污染数据
- **WHEN** 用户缩放画布并拖放节点
- **THEN** 保存的 `layout` 坐标为设计单位，与缩放比例无关

### Requirement: 全屏沉浸编辑
统一编辑器页面 SHALL 提供可选全屏模式，隐藏后台侧栏/顶栏、画布占满视口；MUST 可一键退出恢复后台外壳，MUST NOT 破坏保存/预览功能。

#### Scenario: 进全屏
- **WHEN** 打开全屏
- **THEN** 后台侧栏/顶栏隐藏，仅留画布与顶部工具条

#### Scenario: 退出恢复
- **WHEN** 退出全屏
- **THEN** 后台外壳恢复，画布状态保留
```

## openspec/changes/elementor-editor-system/specs/block-editor-design/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/block-editor-design/spec.md
- Lines: 1-39
- SHA256: 8c9d17317e7e690ddd9c3f2735b81c90176a644740b55f768940ea97b52e1cd6

```md
# block-editor-design delta spec

## MODIFIED Requirements

### Requirement: 块支持逐块设计样式
统一编辑器 SHALL 允许为每个节点（section/column/container/组件块）设置设计样式（背景色、文字色、字号、字体、行高、内边距、外边距、圆角、最大宽度、对齐）；样式 MUST 经白名单校验存储于节点（`style`），非法值 MUST 被拒绝或裁剪。节点样式 MUST 在前台渲染时生效。

#### Scenario: 设置并前台生效
- **WHEN** 为某节点设置背景色/字号/内边距等并保存
- **THEN** 该节点前台渲染应用该样式
- **AND** 其它节点不受影响

#### Scenario: 非法样式被拒
- **WHEN** 提交非法颜色或越界数值
- **THEN** 该值被拒绝或裁剪为安全范围内

### Requirement: 右栏内容/设计模式
统一编辑器右栏 SHALL 提供「Content / Style / Advanced」三页签切换；「Content」展示选中节点内容字段，「Style」展示基础样式控件与响应式设备覆盖，「Advanced」展示锚点、条件、绑定与结构节点参数；修改 MUST 反映到画布并随保存持久化。

#### Scenario: 即时预览
- **WHEN** 在 Style 页签修改某节点样式
- **THEN** 画布中该节点即时（经防抖片段刷新）变化，无需重新加载整页

#### Scenario: 高级设置与响应式
- **WHEN** 在 Advanced 配置条件/绑定，或在 Style 切换设备后修改样式
- **THEN** 配置分别写入节点 `when`/`bindings` 与 `responsive.tablet|mobile`，保存后生效

## ADDED Requirements

### Requirement: 节点样式响应式覆盖
统一编辑器 SHALL 支持节点级响应式样式覆盖（`responsive.tablet` 对应 ≤1024px、`responsive.mobile` 对应 ≤640px），覆盖字段 MUST 与基础 `style` 共用白名单清洗，输出 MUST 为受控媒体查询 CSS，非法值 MUST 被裁剪；无响应式字段的旧节点 MUST 不产出额外样式。

#### Scenario: 响应式覆盖生效
- **WHEN** 为节点设置 mobile 覆盖并保存
- **THEN** 前台在 ≤640px 输出覆盖样式，桌面保持基础样式

#### Scenario: 旧数据不产出额外样式
- **WHEN** 渲染无 `responsive` 字段的旧块/页设计文档
- **THEN** 输出不包含新增响应式 CSS，旧外观与行为保持一致
```

## openspec/changes/elementor-editor-system/specs/block-editor-wysiwyg/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/block-editor-wysiwyg/spec.md
- Lines: 1-34
- SHA256: 38a147913b5a92f033e050c5a19481fb1e22c53b1a76994323870b91764cd16f

```md
# block-editor-wysiwyg delta spec

## MODIFIED Requirements

### Requirement: 块编辑器以真实渲染画布呈现
统一编辑器 SHALL 在编辑画布中以真实渲染外观呈现每个节点（服务端统一渲染器，组件复用 `renderBlock`），每个节点容器 MUST 携带其节点 ref（`data-el-id` / `data-blkref` / `data-ref`）以便选择定位；节点的增删改排序 MUST 保存后与前台一致。

#### Scenario: 画布显示真实节点
- **WHEN** 打开含块、容器、模板引用或循环节点的编辑页
- **THEN** 每个节点以真实渲染外观显示，容器带节点 ref
- **AND** 保存后前台顺序与外观与画布一致

#### Scenario: 拖动排序并保存
- **WHEN** 拖动节点改变顺序并保存
- **THEN** 保存顺序等于拖拽后顺序，各节点数据完整

### Requirement: 浮动工具条与属性面板
统一编辑器 SHALL 在节点 hover/选中时显示浮动工具条（排序/克隆/删除/分身/AI）或在检查器提供对应操作，并在右栏检查器编辑当前节点字段/样式/高级属性；属性编辑 MUST 同步到提交数据。

#### Scenario: 选中节点显示工具条
- **WHEN** 鼠标悬浮或选中某节点
- **THEN** 出现浮动工具条或可用操作，操作对该节点生效

#### Scenario: 属性面板编辑同步
- **WHEN** 在检查器修改字段
- **THEN** 该节点提交数据同步更新，保存生效

### Requirement: 内联组件分身配置
统一编辑器 SHALL 在选中块时于检查器/画布内就地配置其分身（条件 + 替换内容 + 命中预览），并 MUST NOT 以说明性文字/空态提示代替功能。

#### Scenario: 就地新建分身
- **WHEN** 选中块并新增分身（条件+替换）
- **THEN** 保存后按条件替换该块
- **AND** 面板显示命中预览，界面无冗余说明文案
```

## openspec/changes/elementor-editor-system/specs/elementor-document/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/elementor-document/spec.md
- Lines: 1-70
- SHA256: b94bf91bb68da1eade93d5e7780a3d844815c9ae34a4e956c8439634d44facff

```md
# elementor-document delta spec

## ADDED Requirements

### Requirement: 统一 Elementor 文档模型
系统 SHALL 提供 `ElementDocument` 统一文档 v2（`sections[].columns[].blocks[]`），组件节点复用现有 16 种块类型，并支持结构节点 `container`、`template_ref`、`loop`；文档 MUST 经服务端规范化与白名单校验后存储与渲染；旧 `page_designs` 文档与 `entries._blocks` 扁平数组 MUST 通过兼容适配器读取，旧数据 MUST NOT 需要迁移。

#### Scenario: 规范化 v2 文档
- **WHEN** 提交含 section/column/container/组件与 `style`、`responsive`、`when`、`bindings` 的文档
- **THEN** 返回规范化 v2 文档，合法节点与字段保留，未知节点/字段与非法值被丢弃或按白名单裁剪

#### Scenario: 兼容旧 page_designs 文档
- **WHEN** 渲染无 `version` 的旧 `{sections:[...]}` 页设计文档
- **THEN** 文档按 v2 兼容规范化并渲染出与旧版一致的页面结构

#### Scenario: 兼容 entries._blocks 扁平数组
- **WHEN** 读取并保存条目 `data_json._blocks` 扁平块数组
- **THEN** 读取时包装为单 section 单 column 的统一文档，保存时解包回 `_blocks` 数组且块 ID/类型/数据完整保留

### Requirement: 节点上限与嵌套深度
系统 SHALL 强制执行文档上限：section ≤ 100、每 section column ≤ 4、每个 blocks 列表 ≤ 300、文档总节点 ≤ 1000、`container` 嵌套深度 ≤ 3、模板引用嵌套深度 ≤ 5、`loop` limit ≤ 50、entry 文档 ≤ 240000 字节、页设计/模板文档 ≤ 512000 字节；超限 MUST 返回 422 或按定义裁剪，MUST NOT 造成页面 500。

#### Scenario: 超出上限被拒绝
- **WHEN** 提交超过节点/字节上限或嵌套深度超限的文档
- **THEN** 服务端返回 422 错误且不保存；渲染时超限节点被裁剪/跳过且不报错

#### Scenario: 非法嵌套结构降级
- **WHEN** 提交嵌套超过 3 层的 container 或 loop 内再嵌套 loop
- **THEN** 非法节点被拒绝或丢弃并记录诊断，文档其余合法部分仍可保存/渲染

### Requirement: 节点级条件门控与响应式样式
统一文档 SHALL 支持在 section、column、container、template_ref、loop 与组件节点上设置 `when` 条件（内联条件表达式或 `soul:<name>` 引用），复用 `Conditions::matches` 且 MUST 拒绝机器判定字段；节点 SHALL 支持 `responsive.tablet` / `responsive.mobile` 样式覆盖，经同一 `style` 白名单（bg/color/font_size/font_family/line_height/padding/margin/radius/max_width/align）清洗并生成受控媒体查询 CSS。

#### Scenario: 条件命中与跳过
- **WHEN** 节点 `when` 条件在当前访问上下文成立或不成立
- **THEN** 成立时渲染该节点，不成立时跳过整个节点且不输出 DOM

#### Scenario: 灵魂条件引用
- **WHEN** 节点 `when` 为 `soul:<name>` 且对应激活灵魂条件命中
- **THEN** 节点渲染；灵魂不存在或未命中时节点跳过

#### Scenario: 响应式覆盖生效
- **WHEN** 为节点设置 tablet/mobile 样式并渲染前台
- **THEN** 基础样式与响应式 CSS 按设备断点输出，非法值被裁剪且不产生任意 CSS

### Requirement: 统一渲染器与模板引用
系统 SHALL 提供 `ElementRenderer` 统一渲染文档（section/column/container 递归、`template_ref`、`loop`、绑定解析后 `Blocks::renderBlock`）；`template_ref` MUST 按模板 ID 加载同站模板、渲染深度 ≤ 5 且检测循环引用，缺失/未发布/循环模板 MUST 安全降级为空输出并返回诊断；`PageDesign::render` 与 `Render::entryBody` MUST 委托统一渲染器并保留旧回退路径。

#### Scenario: 模板引用内联渲染
- **WHEN** 文档含指向已发布 library 模板的 `template_ref` 并渲染
- **THEN** 被引用模板文档在当前上下文内联渲染并叠加节点自身样式/条件

#### Scenario: 循环或缺失模板降级
- **WHEN** 模板引用形成循环、超过深度 5 或指向不存在/未发布模板
- **THEN** 该引用输出空（编辑器显示占位/诊断）且页面其余部分正常渲染、不递归溢出

#### Scenario: 旧路径委托与回退
- **WHEN** 渲染旧条目 `_blocks` 或旧页设计文档
- **THEN** 经统一渲染器输出与旧渲染一致的语义结构；无 `_blocks` 的条目仍回退原 portableText 正文路径

### Requirement: 全局样式令牌统一解析
系统 SHALL 提供 `DesignTokens` 注册表，保留现有 `Templates::SLOTS` 令牌键名、类型与默认值并可增量扩展；令牌解析优先级 MUST 为：内置默认 < 当前生效主题模板 tokens < 站点设置 `design.tokens` < 文档 `settings_json.tokens`；渲染 MUST 输出受控 `:root`/作用域 CSS 变量且非法值被裁剪。

#### Scenario: 令牌优先级覆盖
- **WHEN** 同一令牌在默认、主题模板、站点全局与文档 settings 中取值不同
- **THEN** 按默认 < 主题 < 站点全局 < 文档覆盖的优先级生效

#### Scenario: 旧站点默认外观不变
- **WHEN** 站点未配置全局 `design.tokens`
- **THEN** 解析结果与现有默认/主题 tokens 行为一致，不改变旧站点外观
```

## openspec/changes/elementor-editor-system/specs/elementor-dynamic-content/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/elementor-dynamic-content/spec.md
- Lines: 1-55
- SHA256: e7b4a9f4811c54506c6baf2cd1c46c561642d54202099ba20ea8630de566ebac

```md
# elementor-dynamic-content delta spec

## ADDED Requirements

### Requirement: 组件字段动态绑定
统一文档组件 SHALL 支持 `bindings` 字段按组件字段 key 绑定动态数据源；允许 source MUST 限于 `entry_field`、`site_field`、`term_field`、`token`、`template_tag`；key MUST 经白名单与长度校验；绑定解析 MUST 在渲染前进行，缺失/空值/非法 source MUST 回退组件 `data` 字面值，结果 MUST 按目标字段类型经既有清洗（文本/URL/图片/富文本/HTML 等）后再由 `Blocks::renderBlock` 输出；保留键与跨站/越权字段 MUST 被拒绝。

#### Scenario: 绑定条目字段带 fallback
- **WHEN** 组件 `title` 绑定 `entry_field:title`，当前条目有标题或无标题
- **THEN** 有值时渲染条目标题；无值时回退 `data.title` 字面值；值经文本净化

#### Scenario: 非条目数据源
- **WHEN** 字段绑定 `site_field:name`、`token:accent` 或 `template_tag:field:excerpt`
- **THEN** 分别解析当前站点、全局/文档令牌与模板标签结果，输出经相应类型清洗

#### Scenario: 非法绑定被拒或清洗
- **WHEN** 提交未知 source、保留键、越权字段或恶意 URL/HTML
- **THEN** 绑定被丢弃或回退字面值，输出按字段类型清洗，不产生 XSS 或跨站读取

### Requirement: loop 循环容器按集合渲染子节点
统一文档 SHALL 支持 `loop` 结构节点（`settings.collection` 集合 slug、`limit` 1–50、`offset` 0–1000、`order` recent/oldest），按当前站点查询已发布条目（`site_id` 隔离、`status=published`、`deleted_at IS NULL`、locale 匹配当前语言或 NULL 默认），逐项以 `loopItem` 上下文渲染其 `blocks`，无结果时渲染 `empty_blocks`；loop 内 MUST NOT 嵌套 loop；超限 MUST 裁剪或拒绝；查询与渲染 MUST 不写统计、不越过站点/发布状态限制。

#### Scenario: 按集合列出条目
- **WHEN** loop 指向当前站点已发布集合 `posts`、limit=3
- **THEN** 渲染至多 3 个已发布条目对应的子节点，每项上下文字段可被绑定读取

#### Scenario: 空结果与上限
- **WHEN** 集合无已发布条目或 limit/offset 超界
- **THEN** 无条目时渲染 `empty_blocks`；limit 被钳制到 50、offset 钳制到 1000，页面不报错

#### Scenario: 站点隔离与跨站阻止
- **WHEN** loop 指向不存在/其他站点的集合或未发布条目
- **THEN** 不返回其他站点或未发布数据，按无结果降级

### Requirement: 动态绑定的节点条件门控
系统 SHALL 在 section/column/container/template_ref/loop/组件节点上应用 `when` 条件（内联条件数组/JSON 字符串或 `soul:<name>` 灵魂引用），MUST 复用 `Conditions::matches` 且拒绝机器判定字段；条件判定 MUST 使用当前渲染上下文（含 loopItem/entry/term/访客上下文）。

#### Scenario: 条件不命中隐藏节点
- **WHEN** 节点的 `when` 条件在当前上下文不成立
- **THEN** 该节点及其子节点不输出 DOM

#### Scenario: 灵魂条件与机器字段
- **WHEN** 节点 `when="soul:xxx"` 指向激活灵魂且命中，或条件中包含机器判定字段
- **THEN** 命中时正常渲染；机器判定字段被拒绝不生效

### Requirement: 主题模板渲染上下文与动态绑定
主题模板（single/archive/page/header/footer/404）渲染 SHALL 提供对应上下文（当前站点、条目、集合/归档 term、语言、全局/文档令牌）；模板内组件绑定 MUST 能读取当前条目/集合条目（loop 内为 loopItem）与站点/令牌数据；无条目上下文（如 header/footer）时条目类绑定 MUST 回退字面值或空而不报错。

#### Scenario: single 模板绑定当前条目
- **WHEN** single 主题模板内组件绑定 `entry_field:title` 并命中某条目
- **THEN** 渲染使用该条目字段值

#### Scenario: header 无条目上下文
- **WHEN** header/footer 模板内存在 `entry_field` 绑定
- **THEN** 当前无条目时回退字面值或空值，页面正常渲染不报错
```

## openspec/changes/elementor-editor-system/specs/elementor-editor/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/elementor-editor/spec.md
- Lines: 1-118
- SHA256: 8e10c5dec71b63b971dc5e37e37b6eaa4fbc2b383f730ef5582238fa9397fbc3

```md
# elementor-editor delta spec

## ADDED Requirements

### Requirement: 统一三栏编辑器壳
系统 SHALL 提供统一编辑器视图（`elementor_editor`）与前端模块 `public/assets/elementor.js`，同时用于 `entry_blocks`、`page_design`、`template_library`、`theme_template` 模式；界面 MUST 包含顶栏（设备切换/整页预览/全屏/撤销重做/存为模板/保存/发布）、左面板（组件/结构/模板库）、中央真实画布与右栏检查器；组件/样式/结构控件 MUST 由服务端配置端点元数据驱动，MUST NOT 在前端硬编码重复表单定义。

#### Scenario: 各模式打开编辑器
- **WHEN** 管理员打开条目块、整页设计、模板库或主题模板编辑入口
- **THEN** 返回统一编辑器壳（包含 `window.__ELEMENTOR` 配置注入与 `elementor.js`），按模式加载对应文档、保存地址与可用面板

#### Scenario: 元数据驱动控件
- **WHEN** 编辑器加载配置
- **THEN** 左面板组件目录与右栏 Content 字段控件来自服务端 `defs()`/schema 元数据，新增或调整组件字段无需在编辑器 JS 中逐个硬编码

### Requirement: 服务端同源画布与片段刷新
编辑器画布 SHALL 首屏由服务端统一渲染器输出真实节点 HTML，并在拖拽落位、属性修改或令牌修改后经防抖（约 250ms）调用同源片段渲染端点刷新；片段端点 MUST 校验登录/站点权限/CSRF、限制请求体积并按统一文档规范化后渲染，MUST NOT 写访问统计或改变线上判定；渲染失败时 MUST 保留上一次有效画布并提示错误。

#### Scenario: 修改属性后画布刷新
- **WHEN** 在检查器修改选中节点字段或样式
- **THEN** 防抖后画布以服务端渲染结果更新并保持当前选区，画布输出与前台一致

#### Scenario: 片段端点安全校验
- **WHEN** 未授权、缺少 CSRF 或超限的片段渲染请求到达
- **THEN** 返回 401/403/413/422 错误且不执行渲染或写入数据

#### Scenario: 预览只读
- **WHEN** 编辑器渲染/预览或打开整页预览
- **THEN** 不写入访问统计、不改变线上流量判定、不写审计

### Requirement: 检查器 Content/Style/Advanced 与响应式设备
编辑器右栏 SHALL 提供 Content / Style / Advanced 三个页签并作用于当前选中节点（section/column/container/block/template_ref/loop）；Style 页签 MUST 支持设备切换（桌面/平板/手机），非桌面设备修改写入 `responsive.tablet`/`responsive.mobile`，桌面修改写入基础 `style`；Advanced MUST 提供锚点、`when` 条件、字段绑定、结构节点参数（container/loop/template_ref）；修改 MUST 同步到待提交文档并持久化。

#### Scenario: 按设备写入响应式样式
- **WHEN** 切换设备为手机并修改选中节点字号
- **THEN** 该修改写入节点 `responsive.mobile`，桌面基础样式保持不变

#### Scenario: 高级设置持久化
- **WHEN** 在 Advanced 配置 `when` 条件、绑定或模板引用
- **THEN** 配置写入节点并在保存后生效（渲染遵循统一文档规则）

### Requirement: 画布拖拽、导航器与键盘兜底
编辑器 SHALL 支持从组件面板/模板库拖拽节点到 section/column/container 指定位置、节点跨容器重排与 section/column 排序，并提供放置指示与导航器树；同时 MUST 提供键盘可达的上移/下移/删除/复制与导航器选中操作；保存后的文档顺序 MUST 与画布可见顺序一致。

#### Scenario: 拖拽插入与重排
- **WHEN** 将组件拖入某 column 或 container 的放置位置并保存
- **THEN** 文档树在对应位置插入该节点，保存后渲染顺序与画布一致，原有节点数据完整

#### Scenario: 键盘兜底
- **WHEN** 用户不拖拽而通过键盘或导航器按钮上移/下移节点
- **THEN** 节点顺序同样改变并可保存

### Requirement: 撤销重做、模板插入与存为模板
编辑器 SHALL 提供客户端撤销/重做（至少 50 步快照）；模板库面板 MUST 支持搜索/筛选与插入模板，默认插入 `template_ref` 链接节点，并可选「分离展开」将模板节点复制到当前位置并重映射节点 ID；MUST 支持将选中节点子树或整文档存为 library 模板；画布对缺失/未发布/循环模板 MUST 展示占位与诊断提示而非静默失败。

#### Scenario: 撤销与重做
- **WHEN** 连续修改后执行撤销/重做
- **THEN** 文档状态按历史栈恢复，画布与检查器同步更新且历史步数满足上限

#### Scenario: 插入模板并分离
- **WHEN** 从模板库插入模板（链接）或选择分离展开
- **THEN** 链接模式写入 `template_ref`；分离模式复制模板节点并生成新节点 ID，不保留与源模板的链接

#### Scenario: 存为模板
- **WHEN** 在编辑器中选中节点或整文档并执行「存为模板」
- **THEN** 创建一条 library 模板（draft）并可在模板库/模板面板中检索使用

### Requirement: 保存契约、CAS 冲突与修订
编辑器保存 SHALL 提交完整文档/设置与 `_rev`（条目块用 `rev`/`_blocks_rev`）及 CSRF；对应保存端点 MUST 兼容旧表单重定向与 JSON 响应（编辑器请求返回 JSON）；版本冲突 MUST 返回 409 并在编辑器提示「重新加载最新 / 放弃修改」而不静默覆盖；保存成功 MUST 在 `element_revisions` 写入快照并更新 rev；编辑器 MUST 在存在未保存修改离开页面时提示确认。

#### Scenario: 保存成功
- **WHEN** 编辑器提交合法文档并校验 CSRF 通过
- **THEN** 文档落库、`_rev` 递增、写入修订快照并返回新 rev；编辑器脏标记清除

#### Scenario: 版本冲突 409
- **WHEN** 保存时提交的 rev 与当前数据库版本不一致
- **THEN** 返回 409 与当前 rev，不覆盖已保存内容，编辑器给出重新加载或放弃选择

#### Scenario: 未保存离开提醒
- **WHEN** 文档有未保存修改时用户离开或刷新编辑页
- **THEN** 触发离开确认提示

### Requirement: 旧编辑器迁移与退役
系统 SHALL 将旧入口 URL（整页设计编辑/首页设计、条目块编辑、站点外观模板编辑）统一迁入新编辑器或站点主题新视图，并 MUST 在平价验收后删除旧块编辑器/整页设计器 JS（`blocks.js`、`page_design.js`）、旧模板表单视图与仅旧编辑器使用的路由/partial/样式；现有变体编辑/预览、AI 生成/改写、整页预览、模板标签与模板预览等后端辅助端点 MUST 保留或接入新编辑器。

#### Scenario: 旧 URL 打开统一编辑器
- **WHEN** 访问 `/admin/s/{site}/page-designs/{id}/edit`、`/entries/{id}/blocks` 或 `/templates/{id}`
- **THEN** 页面渲染新编辑器或站点主题新视图并保持原有功能入口，而不是旧编辑器界面

#### Scenario: 旧编辑器资源移除
- **WHEN** 本次变更完成后检查静态资源与旧编辑器视图
- **THEN** `blocks.js`、`page_design.js` 与旧 `template_edit.php` 等旧编辑器实现不再被引用或存在

#### Scenario: 辅助能力保留
- **WHEN** 在新编辑器中打开变体配置、AI 动作或整页预览
- **THEN** 对应既有后端端点/能力仍可用，预览只读

### Requirement: 全局样式令牌编辑面板
编辑器 SHALL 提供全局样式令牌面板（站点全局/当前文档作用域切换），控件由 `DesignTokens` 元数据生成；站点全局保存 MUST 写入站点 `design.tokens` 并全站生效，文档级保存写入文档 `settings.tokens`；修改后画布 MUST 使用新令牌刷新。

#### Scenario: 修改站点全局令牌
- **WHEN** 在全局样式面板修改站点主色并保存
- **THEN** 站点 `design.tokens` 更新，前台与编辑器画布使用新令牌值

#### Scenario: 文档级覆盖
- **WHEN** 在文档作用域覆盖某令牌并保存
- **THEN** 仅该文档输出使用覆盖值，其他文档或站点默认不受影响

### Requirement: 站点外观主题编辑迁移
站点外观模板（`templates` 的 tokens/CSS/body/layout）SHALL 继续可用且改由新视图/统一壳编辑（保留令牌、自定义 CSS、骨架 body 与标签插入、iframe 实时预览），旧 `template_edit.php` 表单 MUST 删除。

#### Scenario: 编辑站点外观模板
- **WHEN** 管理员打开 `/admin/s/{site}/templates/{id}` 或 `/templates/new`
- **THEN** 使用新视图编辑站点 tokens/CSS/body 并实时预览，保存后现有 `Templates::update/create` 逻辑保持生效

#### Scenario: 旧模板表单删除
- **WHEN** 检查后台模板编辑实现
- **THEN** 旧 `template_edit.php` 表单与旧脚本不再被引用或存在
```

## openspec/changes/elementor-editor-system/specs/elementor-template-library/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/elementor-template-library/spec.md
- Lines: 1-59
- SHA256: a57a1b853fd3ca630189f427f636db4e5ab11406724ce0bbe13f09509c0c48ed

```md
# elementor-template-library delta spec

## ADDED Requirements

### Requirement: 可复用模板库 CRUD 与复用
系统 SHALL 在 `element_templates` 表（`kind=library`，`type=page|section|container|widget`）存储站点级可复用模板，支持创建、读取、更新（CAS `_rev`）、软删、复制、列出/搜索/按 kind/type/status 筛选；模板 MUST 校验站点归属并使用 `ElementDocument` 规范化 `doc_json`；编辑器 MUST 支持将节点子树或整文档存为模板、插入（`template_ref` 链接）与分离展开（复制节点并重映射 ID）；删除 MUST 为软删并保留修订，缺失模板引用渲染降级并给诊断。

#### Scenario: 创建与列表筛选
- **WHEN** 管理员保存一个 section 模板并在模板库按 type=section 筛选
- **THEN** 模板出现在列表中，`doc_json` 经规范化，且其他站点不可见/不可访问

#### Scenario: 插入链接与分离展开
- **WHEN** 从模板库插入模板到画布，分别选择链接与分离展开
- **THEN** 链接方式写入 `template_ref` 节点并在渲染时解析源模板；分离方式复制节点并生成新节点 ID，不随源模板变化

#### Scenario: 删除与缺失引用
- **WHEN** 删除被 `template_ref` 引用的模板
- **THEN** 模板软删保留修订；引用处渲染为空并在编辑器中显示缺失诊断，其他内容正常渲染

### Requirement: 主题模板与显示条件
系统 SHALL 支持 `element_templates` 中 `kind=theme` 的 `header|footer|single|archive|page|404` 模板，支持显示条件（`conditions_json`：`targets`、`collections`、`entries`、`languages`、`when` 内联/灵魂条件）、优先级（priority 数值小者先）、状态（draft/published）与预览；条件 MUST 经服务端白名单清洗并复用 `Conditions`（拒绝机器判定字段）；主题解析 MUST 仅使用已发布且未删除模板，按条件匹配后依 priority ASC、条件精确度、updated_at DESC、id ASC 确定性选择。

#### Scenario: 条件命中与优先级
- **WHEN** 同一 part 有多个已发布主题模板且当前请求命中其中多条
- **THEN** 按 priority 小者先、条件更精确者优先的确定性顺序选中唯一模板

#### Scenario: 条件不匹配
- **WHEN** 当前请求不满足模板的 targets/collections/entries/languages/when 任一条件
- **THEN** 该模板不被选中，继续尝试下一候选或回退旧渲染

#### Scenario: 非法条件与机器字段拒绝
- **WHEN** 提交非法 target/语言或含机器判定字段的条件
- **THEN** 非法值被裁剪或拒绝，机器字段不生效

### Requirement: 前台主题模板解析与回退
`PublicSite::build` SHALL 按页面上下文（front/page/post/archive/404）解析匹配的已发布 header/footer/single/archive/page/404 主题模板并渲染；命中的 header/footer MUST 注入 `views/site.php` 替代旧 header/footer，命中的 single/archive/page MUST 作为页面主体渲染，命中的 404 模板 MUST 用于不存在页面/集合的 404 响应；未命中 MUST 回退现有路径（首页设计 `home`、模板 body + `[[tag]]`、条目正文渲染、内置 404、旧 `site.php`），`/design/{slug}` 独立输出保持兼容；主题模板预览 MUST 不写统计/不改线上判定。

#### Scenario: header/footer 主题模板命中
- **WHEN** 站点存在匹配当前请求的已发布 header/footer 主题模板
- **THEN** 前台对应位置输出该主题模板渲染结果，其余页面逻辑正常

#### Scenario: single/archive/page 模板与回退
- **WHEN** 条目/页面/归档请求命中或未命中对应主题模板
- **THEN** 命中时主体使用主题模板文档渲染并拿到条目/集合/语言上下文；未命中时回退现有页面渲染路径且结果与变更前一致

#### Scenario: 404 主题模板
- **WHEN** 请求不存在页面且站点存在匹配的已发布 404 主题模板
- **THEN** 返回 404 状态并使用该模板渲染；无模板时使用内置 404 HTML

### Requirement: 文档修订快照与恢复
系统 SHALL 在 `element_revisions` 表为 `template`、`page_design`、`entry_blocks` 保存修订快照（含 `doc_json`/`settings_json`/rev/时间），每个目标 MUST 保留最近 20 条并自动清理更旧记录；后台/编辑器 MUST 能列出修订并恢复，恢复 MUST 经统一规范化与正常保存路径产生新的 rev 与新快照，且需用户确认；站点隔离与权限 MUST 校验。

#### Scenario: 保存生成快照并恢复
- **WHEN** 保存模板/整页设计/条目块文档后查看历史并恢复某条旧修订
- **THEN** 新文档内容等于该旧修订（规范化后），`_rev` 递增并新增一条快照，历史列表保留上限 20 条

#### Scenario: 跨站与权限隔离
- **WHEN** 尝试查看或恢复非当前站点/不存在的目标修订
- **THEN** 返回 403/404 且不修改任何数据
```

## openspec/changes/elementor-editor-system/specs/elementor-template-portability/spec.md

- Role: delta-spec
- Source: openspec/changes/elementor-editor-system/specs/elementor-template-portability/spec.md
- Lines: 1-40
- SHA256: 7327ef0e107b2e0f30dcd0387a276ff07b1bd177f18c2f4abf10c66513a4986e

```md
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
```

