# Brainstorm Summary — elementor-editor-system（已确认）

> 状态：**已确认（2026-12-17）** —— 用户确认设计提案；可直接据此写入 Design Doc + delta specs。
> 恢复上下文：change=`elementor-editor-system`，step=`1e compaction gate → Step 2 write Design Doc/delta specs/guard`，handoff=`openspec/changes/elementor-editor-system/.impetus/handoff/spec-context.md`（beta）。

## 已确认输入

- 范围：**统一内核（内容 + 模板）** —— 一套 Elementor 式文档模型、渲染管线与编辑器，同时驱动内容（条目正文、整页/首页设计）和模板（模板库、主题模板）。
- 模板能力：可复用模板库、主题模板 + 显示条件、模板导入导出、全局样式令牌、动态内容绑定（全部）。
- 策略：**增量扩展现有体系**（复用 16 组件、`Blocks::renderBlock`、`page_designs` 文档模型、`Templates` tokens、条件/变体；旧数据零回归）。
- 变更名：`elementor-editor-system`；issue_id：null（story）；分支：`ai/Administrator/elementor-editor-system`。
- 编辑器渲染架构：**服务端渲染 + 同源 AJAX 片段刷新**（原生 JS，无构建链）。
- 修订范围：**全部文档统一修订**（模板 / 整页设计 / 条目块文档）。
- 主题模板类型：**全量**（library: page/section/container/widget；theme: header/footer/single/archive/page/404）。
- 旧编辑器处置：**完成统一编辑器迁移后删除旧编辑器**（`blocks.js`/`page_design.js`/旧模板表单/不再使用的旧路由与样式）；URL 入口保留并指向统一编辑器；辅助能力（变体、AI、预览、模板标签）保留并按需接入新壳。

## 已确认深设要点（Design Doc 依据）

1. **文档模型 v2**：`sections[].columns[].blocks[]` 兼容扩展；结构节点 `container`（嵌套深度上限 3）、`template_ref`、`loop`；组件仍为 16 种；`style`/`responsive`（tablet ≤1024px、mobile ≤640px，用作用域 `<style>` + `[data-blkref]`/`[data-el-id]` 输出，旧数据无新增字段时输出保持兼容）、`bindings`、`when`。
2. **数据存储**：
   - `page_designs.blocks_json` 存 v2 文档；`entries.data_json._blocks` 保持扁平数组（适配器包成单 section/单 column，保存解包回 `_blocks`）。
   - 新增 `element_templates`（`kind=library|theme`、`type`、`name`、`doc_json`、`settings_json`、`conditions_json`、`status`、`priority`、`_rev`、时间戳、`deleted_at` + 索引）。
   - 通用修订表 `element_revisions`（`site_id/target_type=template|page_design|entry_blocks/target_id/rev/label/doc_json/settings_json/created_at`，每目标保留 20 条，恢复即产生新修订）。
   - 站点全局令牌存 `settings` 键 `design.tokens`；文档级覆盖 `settings_json.tokens`（entry 无文档级，走站点级）。
   - 迁移 `migrations/29_element_templates.sql`：仅新增表/索引，`IF NOT EXISTS`，不改旧表、不迁旧数据。
3. **渲染**：
   - `ElementRenderer::render(doc, ctx)`：递归 section/column/container → `template_ref`（请求内缓存 + 环/深度检测 + 缺失降级）→ `loop`（集合 slug、published、locale、limit 上限 50、order；空态 blocks）→ 绑定解析 → `Blocks::renderBlock`。
   - `PageDesign::render`、`Render::entryBody` 委托统一渲染器；旧模板 body/`[[tag]]`、旧 `views/site.php` 为回退。
   - 主题模板解析：`kind=theme` + `type=header/footer/single/archive/page/404` + `conditions_json`（`targets` 页面类型/`collections`/`entries`/`languages` + `when` 内联/灵魂条件）+ 优先级排序（priority 小者先，精确度/更新时间兜底）；`PublicSite::build` 注入 header/footer/body 渲染，未命中回退旧逻辑。
   - 模板条件均复用 `Conditions::matches`（拒绝机器字段）；`when` 支持 section/column/container/template_ref/loop/widget。
4. **绑定与 loop**：`bindings: {fieldKey: {source: entry_field|site_field|term_field|token|template_tag, key, args?}}`；字面值为 fallback；按字段类型清洗；`loop` 内 `entry_field` 取当前项（`loopItem`），外层取当前条目；数据源/字段白名单；输出净化。
5. **模板库/主题模板**：选区或整文档存为 library 模板；插入默认 `template_ref` 链接，可 detach 展开复制（新 ID）；删除软删，缺失引用降级空并诊断；主题模板独立页面配置条件/优先级/状态/预览；修订列表+恢复。
6. **统一编辑器**：
   - `views/pages/elementor_editor.php` 壳（顶栏：设备/预览/全屏/撤销重做/存为模板/保存/发布；三栏：左组件+结构+模板库 | 中真实画布 | 右 Content/Style/Advanced）；`window.__ELEMENTOR` 注入配置；`public/assets/elementor.js`（原生 JS，状态 store/历史 50/拖拽+键盘兜底/导航器/检查器/画布片段刷新 250ms 防抖/409 冲突提示/未保存离开确认）。
   - 服务端：`GET /admin/s/{site}/elementor/config`、`POST /admin/s/{site}/elementor/render`（片段渲染，带 CSRF、大小限制、预览上下文、不写统计）；保存端点兼容旧 POST 表单与 JSON 响应（`X-Elementor` 或 Accept JSON），支持 `_rev` CAS 与 409。
   - 旧入口 URL 保留：`/page-designs/{id}/edit`、`/page-designs/home`、`/entries/{id}/blocks`、`/templates/{id}`、`/templates/new` 全部渲染统一编辑器模式；保留下来的后台辅助路由：变体编辑/预览、AI、模板标签独立页？模板标签页保留（非编辑器）；旧 `blocks.js`/`page_design.js`/`template_edit.php` 旧表单与仅旧编辑器使用的 partial 删除。
   - 编辑器内保留变体配置（链接/模态）、AI 生成/改写、整页预览浮层入口（复用现有后端路由/preview）。
7. **令牌**：`DesignTokens` 注册表继承 `Templates::SLOTS` 并新增（如 `space`/`heading_font_size`/`small_font_size` 等，名称待定稿），默认值兜底；`Templates::css` 兼容；全局样式面板改站点令牌 + 页面/模板文档覆盖。
8. **导入导出**：格式 `anglersites.elementor/v1`，覆盖 library/theme 模板与整页设计文档（单条/筛选批量）；导出不含密钥，保留媒体引用；导入体积/结构限制（≤2MB）、走统一 normalize、ID 重映射（`copy` 生成新 ID，`overwrite` 按目标 id/冲突校验）、条件/绑定/模板引用重映射、原子事务、逐项错误报告、审计。
9. **MCP/文档**：新增 `element_template_*`（library+theme 或拆分 `theme_template_*`）、`page_design_*`、`entry_blocks_*`、导出/导入工具；更新 `views/pages/docs.php` 与 skills/MCP 文本。
10. **测试**：新增 `elementor_document_test`、`elementor_template_test`、`elementor_binding_test`、`elementor_import_export_test` 与编辑器 HTTP/后台测试；接入 `scripts/verify.sh`；全量回归旧套件。

## Spec Patches（已确认，写入 delta specs）

- 新增：`specs/elementor-document/spec.md`、`specs/elementor-editor/spec.md`、`specs/elementor-template-library/spec.md`、`specs/elementor-template-portability/spec.md`、`specs/elementor-dynamic-content/spec.md`
- 修改：`specs/admin-editor/spec.md`、`specs/block-editor-design/spec.md`、`specs/block-editor-wysiwyg/spec.md`、`specs/block-canvas-layout/spec.md`（复制现有 requirement 全文后按统一编辑器/新模型更新）

## 风险/测试策略

- 风险：原生 JS 编辑器复杂度、三形态适配、模板循环引用/深嵌套、主题条件歧义、绑定注入/越权、导入跨站引用、删旧编辑器回归、令牌扩展破坏旧观感。
- 缓解：每阶段测试与回归、统一渲染器、白名单清洗/上限/环检测、确定性条件排序+预览诊断、旧数据兼容测试、迁移纯新增、删除旧文件前先全量回归。
- 测试：单元（文档/绑定/模板解析/导入导出）+ HTTP（编辑器配置/渲染/保存/409/CSRF/旧入口/后台页面）+ 全量回归 + 手工验收演示。

## 下一步

- 用户确认设计提案 → 写 `docs/superpowers/specs/2026-12-17-elementor-editor-system-design.md`、delta specs、更新 tasks/design 一致性 → 记录 `design_doc` → 重生成 handoff → design guard `--apply` → 进入 Build（writing-plans）。
