# Tasks: elementor-editor-system

## 1. 数据模型与迁移

- [x] 1.1 新增 `migrations/29_element_templates.sql`：`element_templates`（`id/site_id/kind/type/name/doc_json/settings_json/conditions_json/status/priority/_rev/created_at/updated_at/deleted_at` + 索引）与通用 `element_revisions`（`id/site_id/target_type/target_id/rev/label/doc_json/settings_json/created_at` + 索引），全部 `IF NOT EXISTS` 幂等；不改旧表
- [x] 1.2 定稿并文档化统一 Elementor 文档规范 v2（版本、节点类型 `section/column/container/template_ref/loop` + 16 组件、ID 规则、`style`/`responsive`/`bindings`/`when`、上限常量与错误码）
- [x] 1.3 实现 `app/ElementDocument.php`：v2 文档 normalize/校验、v1 `page_designs` 兼容、`entries._blocks` 适配器（读取包装单 section/单 column、保存解包回 `_blocks`）、样式/响应式/绑定/条件/上限清洗、diagnostics
- [x] 1.4 新增 `tests/elementor_document_test.php`：规范化、v1/`_blocks` 兼容与往返、嵌套容器/深度/上限、非法值丢弃/裁剪、ID 稳定；并接入 `scripts/verify.sh`

## 2. 统一渲染内核与全局令牌

- [x] 2.1 实现 `app/ElementRenderer.php`：section/column/container 递归渲染、复用 `Blocks::renderBlock`（16 组件 + 自由画布 + 变体）、`style` 与受控响应式 CSS（tablet ≤1024px / mobile ≤640px）、节点级 `when` 条件门控
- [x] 2.2 实现 `template_ref`（同站加载/请求内缓存/深度 ≤5/循环检测/缺失与未发布降级/诊断）与 `loop`（集合 slug、published、site 隔离、locale、limit ≤50/offset、order、逐项 loopItem、empty_blocks、禁嵌套）
- [x] 2.3 接入现有路径：`PageDesign::render` 委托 `ElementRenderer`；`Render::entryBody` 的 `_blocks` 路径走统一渲染器并保留 portableText/旧 body 回退；保持旧 `page_designs`/`entries._blocks` 渲染语义兼容
- [x] 2.4 实现 `app/DesignTokens.php`：扩展/保留 `Templates::SLOTS` 注册表与默认值、站点 `design.tokens` + 文档 `settings.tokens` 覆盖优先级、受控 CSS 变量输出；`Templates::css` 兼容
- [x] 2.5 补充渲染测试（可并入 document/template 测试）：容器嵌套/模板引用/loop/响应式 CSS/when（含 soul/机器字段拒绝）/自由画布/令牌优先级与旧数据兼容；回归 `page_design_test`/`home_design_test`/`blocks_render_test`

## 3. 模板库、主题模板与修订

- [x] 3.1 实现 `app/ElementTemplates.php` CRUD：站点归属校验、CAS `_rev`、软删、复制、列表/搜索/筛选（kind/type/status）、站点隔离与审计日志
- [x] 3.2 实现通用修订：模板/整页设计/条目块保存成功同事务写 `element_revisions` 快照、按目标保留最近 20 条清理、列表/恢复接口（恢复经统一规范化并生成新 rev/快照、跨站与权限校验）
- [x] 3.3 实现模板库复用：选区/整文档存为 library 模板、按 kind/type 插入、`template_ref` 链接与 detach 分离展开（节点 ID 重映射）、缺失/未发布模板诊断
- [x] 3.4 实现主题模板条件模型：全量类型 `header/footer/single/archive/page/404` + `conditions_json`（targets/collections/entries/languages/when/soul）清洗、优先级/精确度确定性排序与状态/预览支撑
- [x] 3.5 实现 `PublicSite::build` 主题模板解析与回退：按上下文解析 header/footer/single/archive/page/404，header/footer 注入 `views/site.php`（新增可选 `header_html`/`footer_html`），单页/归档/页面主体替换，404 模板；未命中回退现有 path（home 设计、模板 body、条目渲染、内置 404）；预览只读
- [x] 3.6 新增 `tests/elementor_template_test.php`：模板 CRUD/CAS/软删/复制/站点隔离、插入/分离/缺失、主题模板全量类型匹配/优先级/精确度/回退、`element_revisions` 快照/恢复/保留 20

## 4. 动态内容绑定与循环

- [x] 4.1 实现 `app/ElementBindings.php`：`entry_field/site_field/term_field/token/template_tag` 绑定解析、字段/数据源白名单、fallback、按目标字段类型清洗、loopItem 上下文
- [x] 4.2 在 `ElementRenderer`/`Blocks::renderBlock` 前接入绑定解析（when → applyVariant → 绑定 → renderBlock）；无 `bindings` 旧块输出保持不变
- [x] 4.3 将 `when` 条件扩展到 section/column/container/template_ref/loop/组件并确认 `MACHINE_FIELDS` 拒绝；模板显示条件复用同一条件清洗/匹配
- [x] 4.4 新增 `tests/elementor_binding_test.php`：五类数据源、fallback、非法 source/字段/URL/HTML 清洗、loop 查询/空态/上限/站点隔离、条件门控、无条目上下文（header）降级

## 5. 统一编辑器（前端 + 后台）

- [x] 5.1 扩展 `Blocks`/schema 元数据与 `GET /admin/s/{site}/elementor/config`：组件字段目录与样式/高级控件 schema、结构节点、令牌定义、模板库目录、模式能力与上限供编辑器与检查器消费
- [x] 5.2 新增编辑器壳 `views/pages/elementor_editor.php`：三栏布局 + 顶栏（设备/整页预览/全屏/撤销重做/存为模板/保存/发布）+ 配置注入 `window.__ELEMENTOR` + 弹窗/抽屉容器（预览/存为模板/冲突/修订）
- [x] 5.3 实现 `public/assets/elementor.js` 核心：状态 store（文档树/选中/设备/脏标记/rev/历史 50 步）、动作集、序列化、撤销重做、保存（CSRF + `_rev`/rev CAS）与 409 冲突提示、未保存离开确认
- [x] 5.4 实现左面板（组件分类/结构节点/模板库搜索筛选）+ 拖拽放置与跨容器重排（HTML5 DnD + 放置指示）+ 键盘/按钮兜底 + 导航器树
- [x] 5.5 实现右栏检查器 Content/Style/Advanced：元数据驱动字段控件、样式与设备切换写入 `responsive.tablet|mobile`、高级（锚点/when/bindings/template_ref/loop/container 设置）、节点双向同步
- [x] 5.6 实现画布：首屏服务端真实渲染 + `POST /admin/s/{site}/elementor/render` 防抖片段刷新（错误保留上一画布）、选区/悬浮工具条、缩放/平移/全屏/设备宽度、模板缺失/循环占位诊断、全局样式令牌面板（站点/文档作用域）
- [x] 5.7 新增后台页面与路由：模板库列表/新建/编辑/复制/删除/预览、主题模板列表/条件编辑器/优先级/状态/预览、导入导出页、修订历史抽屉/恢复；侧栏导航、空态、危险操作确认与统一反馈
- [x] 5.8 旧入口迁移：`/page-designs/{id}/edit`、`/page-designs/home`、`/entries/{id}/blocks` 渲染统一编辑器（mode=page_design/entry_blocks，保持 `_blocks` 存储与变体/AI/整页预览入口）；`/templates/{id}`、`/templates/new` 改用站点主题新编辑视图（保留 tokens/CSS/body/标签插入/iframe 预览）
- [x] 5.9 新增编辑器/后台 HTTP 测试：各模式壳渲染与 `__ELEMENTOR` 注入、config/render 端点鉴权/CSRF/体积限制/只读预览、保存 JSON 与 409、CSRF 拒绝、模板库/主题模板/导入导出/修订页面权限与站点隔离、旧 URL 渲染新界面
- [x] 5.10 平价验收后删除旧编辑器实现：`public/assets/blocks.js`、`page_design.js`、旧 `template_edit.php`/`entry_blocks.php`/`page_design_edit.php`、仅旧编辑器使用的 partial/路由/handler/样式；确认辅助端点（变体/AI/预览/模板标签/站点主题保存）仍可访问

## 6. 模板导入导出

- [x] 6.1 实现 `app/ElementPortability.php` 导出：`anglersites.elementor/v1`（`format/version/exported_at/templates[]/page_designs[]`），单条/批量/筛选，排除敏感信息，媒体保留 `/media/{id}`
- [x] 6.2 实现导入：≤2MB 与数量/结构校验、统一 normalize/条件/设置清洗、`copy|overwrite` 策略、ID 与 `template_ref` 重映射、原子事务、逐项错误/warnings、模板默认 draft、审计与站点隔离
- [x] 6.3 实现后台导出下载与导入界面（上传/粘贴 JSON + mode 选择）及路由；模板库/主题模板/整页设计入口
- [x] 6.4 新增 `tests/elementor_import_export_test.php`：roundtrip、copy 引用重映射、overwrite 更新/冲突回滚、非法/超限/跨站、条件/绑定/响应式保留

## 7. MCP、文档与自动化

- [x] 7.1 扩展 MCP 工具：`element_template_list/get/create/update/delete/duplicate/export/import`（kind=library|theme）、`page_design_list/get/save/delete`、`entry_blocks_get/save`，完整输入 schema 与 token/scope/站点隔离
- [x] 7.2 更新使用文档：`views/pages/docs.php` 与 `/skills.md`/MCP 文本补 Elementor 文档格式、模板库/主题模板与条件、全局令牌、绑定/loop、修订、导入导出、MCP 工具章节
- [x] 7.3 补充 MCP 冒烟/工具清单测试（工具 schema、按站点隔离、导出/导入结构一致）

## 8. 验证与收尾

- [x] 8.1 将全部新增测试接入 `scripts/verify.sh` 并全量回归既有测试（`page_design_test`、`home_design_test`、`blocks*`、`template_tags_test`、`layout_test`、`i18n_test`、`migrate_test`、`admin_test`、`e2e` 等）
- [x] 8.2 统一新编辑器/渲染样式与响应式规则（`.el-*`/`.elementor-*` 及 drawer/检查器/画布），清理旧 `.blk-*`/旧模板样式，并核查旧资源引用清零
- [x] 8.3 完成验收演示并记录：整页设计（嵌套容器 + 响应式）、条目正文统一编辑（变体/AI/整页预览）、模板库保存/插入/分离、主题模板 header/footer/single/404 条件命中与回退、站点+文档令牌、动态绑定/loop、导出→导入副本、修订恢复
