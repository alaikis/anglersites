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
