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
