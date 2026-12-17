---
impetus_change: elementor-editor-system
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-17-elementor-editor-system
status: final
---

# Design Doc: Elementor 编辑器体系（内容 + 模板）

## 1. 意图与背景

anglercms 当前的内容与模板编辑是三套割裂实现：条目正文块编辑器（`entries.data_json._blocks` + `app/Blocks.php` + `public/assets/blocks.js`）、整页设计器（`page_designs` + `app/PageDesign.php` + 极简 `page_design.js`）、主题外观模板（`templates` 的 12 个 token + CSS + HTML 骨架表单）。缺少统一的文档模型、可复用模板库、主题部件模板与显示条件、全局令牌统一覆盖、动态内容绑定和模板导入导出。

本设计在**不迁移旧数据、不破坏旧渲染**的前提下，用一套 Elementor 式文档模型、统一渲染器与统一编辑器覆盖内容与模板，并补齐上述能力。用户已在 Open 阶段确认范围与增量策略，在 Design 阶段确认了本提案（见 `openspec/changes/elementor-editor-system/.impetus/handoff/brainstorm-summary.md`）。

## 2. Goals / Non-Goals / Anti-Goals

**Goals**

- 统一文档模型 v2：兼容 `page_designs` 的 `sections[].columns[].blocks[]`，新增可嵌套 `container`、`template_ref`、`loop`、响应式 `style`、`bindings`、节点级 `when`。
- 统一渲染：`ElementRenderer` 复用 16 个组件（`Blocks::renderBlock`）、`Conditions`、`Variants`、`TemplateTags`、自由画布与样式白名单；`PageDesign::render`、`Render::entryBody`、`PublicSite::build` 接入，旧路径可回退。
- 模板体系：`element_templates` 承载 library（page/section/container/widget）与 theme（header/footer/single/archive/page/404），支持显示条件、优先级、状态、预览、修订。
- 全局令牌：`DesignTokens` 在 `Templates::SLOTS` 基础上统一站点 `design.tokens` 与文档 `settings.tokens` 覆盖并输出 CSS 变量。
- 动态内容：字段绑定（entry/site/term/token/template_tag）+ `loop` 集合循环 + 全节点 `when` 门控。
- 统一编辑器：三栏原生 JS 编辑器（服务端同源渲染 + 片段刷新）、Content/Style/Advanced 检查器、设备/响应式、拖拽/键盘兜底、导航器、撤销重做（50 步）、全局样式、模板插入/存为模板、整页预览、保存/冲突处理、修订恢复。
- 模板导入导出：`anglersites.elementor/v1` JSON，校验、ID 重映射、`copy|overwrite`、原子事务、逐项错误、审计。
- MCP/后台/文档/测试全面接入；旧入口 URL 迁移到统一编辑器，旧编辑器实现删除。

**Non-Goals**

- 不兼容 WordPress Elementor 原生 `.json` 模板格式或第三方插件/小工具。
- 不做实时多人协同、评论/审阅流、独立移动端内容。
- 不做媒体文件打包迁移/跨站媒体 ID 重写（保 `/media/{id}` 引用并提示）。
- 不引入前端框架/打包链；不提供 PHP 视图代码的可视化编辑。
- 不重写 WordPress 级别的全局模板条件引擎（复用现有 `Conditions` 字段/操作符）。

**Anti-Goals**

- 不能出现画布与前台渲染分叉（两套渲染逻辑输出不一致）。
- 不能破坏存量 `entries._blocks`、`page_designs`、`templates` 的渲染结果或数据读取。
- 不能引入任意 CSS/JS/HTML 注入或跨站访问（所有输入走既有白名单净化与站点隔离）。
- 不能留下旧编辑器死代码/死路由（删除是本次范围），同时必须保留现有后端辅助能力（变体、AI、预览、模板标签页）。

## 3. 约束

- PHP 8 + SQLite，无框架；后台为服务端渲染 `views/` + 原生 JS，无构建链。
- 多站点：所有查询/写入带 `site_id`；所有后台写操作校验登录权限 + CSRF + 站点归属 + `_rev`/`rev` CAS。
- 现有安全底线：`Str::h`、`Render::sanitizeHtml`、`Blocks::cleanStyle`/`safeUrl`、`Conditions`（拒绝机器判定字段 `MACHINE_FIELDS`）、`TemplateTags` 净化、尺寸/数量上限。
- 迁移器按文件名字典序应用 `migrations/*.sql`；新迁移必须幂等（`IF NOT EXISTS`），不改已有表。
- 现有 URL/表单契约尽量兼容；后台辅助端点（如 `/blocks/variants/*`、`/entries/{id}/blocks/ai/*`、`/templates/preview`、`/templates/tags*`、`/preview/*`）继续可用。
- 测试为 `tests/*.php` 脚本 + `scripts/verify.sh`，断言风格为 `ok(label, cond)`；新测试需接入 verify 脚本。

## 4. 方案取舍（Approaches）

**A. 文档模型：原地扩展 `page_designs` vs 新表统一 vs 直接改写 Elementor 结构**

- **选定 A1（原地兼容扩展 + 新模板表）**：`ElementDocument` 以 `page_designs` 的三层结构为基础扩展 v2；`entries._blocks` 走适配器保持扁平存储；模板用新表 `element_templates`。
  - 优点：旧数据/旧渲染零迁移、复用最多；无法表示的旧字段被忽略/保留兼容。
  - 代价：适配器层（entry 文档 ↔ 扁平 `_blocks`）需维护；v2 规范化要兼容无 `version` 的旧文档。
- 否决 A2（新 `element_documents` 表统一存内容+模板）：需要双写/迁移/回退，破坏增量与零回归约束。
- 否决 A3（直接改写为原生 Elementor 容器结构并迁移旧数据）：回归面大且不兼容旧 `page_designs`/`_blocks`。

**B. 编辑器画布渲染：服务端片段刷新 vs 纯前端镜像 vs 引入前端框架**

- **选定 B1（服务端首屏 + 同源 AJAX 片段刷新）**：首屏 PHP 用 `ElementRenderer` 输出真实画布；拖拽松手/属性修改后防抖（约 250ms）调用同源片段渲染端点刷新。原生 JS，无构建链。
  - 优点：画布 = `ElementRenderer` = 前台，零分叉；复用全部 PHP 净化/组件/条件/绑定。
  - 代价：编辑时有网络往返（防抖/加载态），需要渲染端点权限/体积限制与乐观 UI。
- 否决 B2（前端 JS 镜像渲染）：16 组件/净化/模板引用双份实现，长期分叉风险高。
- 否决 B3（React/Vite 重写）：与仓库无构建链、SSR 后台风格冲突，范围膨胀。

**C. 修订范围：通用 `element_revisions` 覆盖全部文档**

- **选定 C1**：模板（template）、整页设计（page_design）、条目块文档（entry_blocks）统一写入 `element_revisions`，每目标保留最近 20 条，可恢复（恢复产生新 rev/快照）。客户端另存 50 步撤销栈。
- 否决仅模板修订或无服务端修订：内容/整页误操作无法恢复，不满足"完整体系"。

**D. 主题模板类型：全量**

- **选定 D1**：library：`page|section|container|widget`；theme：`header|footer|single|archive|page|404`。首版全量实现，测试与后台页面均覆盖。

**E. 旧编辑器处置：完成迁移后删除**

- **选定 E1**：保留 URL 入口并渲染统一编辑器；旧 `blocks.js`/`page_design.js`/旧模板表单视图与仅供旧编辑器使用的路由/handler/partial/样式在平价验收后删除；后台辅助能力路由保留。
- 注意：不保留旧 JS 作为运行时回退；回滚依赖新表纯新增 + 代码回退，旧数据未被改写。

## 5. 架构与数据流

```
                         ┌──────────────────── 统一编辑器（elementor.js，原生 JS）────────────────────┐
                         │ state: {doc, settings, mode, device, selection, dirty, rev, history[50]}          │
                         │ 顶栏: 设备 | 预览 | 全屏 | 撤销/重做 | 存为模板 | 保存/发布 | 冲突提示             │
                         │ 左: 组件/结构/模板库面板   中: 真实画布(可拖拽)   右: Content/Style/Advanced 检查器   │
                         └───────────┬──────────────────────────────┬─────────────────────────────────────────┘
                                     │ 保存 JSON (CSRF + _rev)       │ 片段渲染请求 (防抖)
                                     ▼                              ▼
   Admin 路由 ──► ElementDocument::normalize ──► 存储适配器 ──► element_revisions 快照   ElementRenderer::render
     │              (v2 规范/白名单/上限)         (page_designs / entries._blocks /          ▲
     │                                            element_templates)                          │ 复用 Blocks::renderBlock / Conditions /
     │                                                                                       │ Variants / TemplateTags / DesignTokens
     ▼                                                                                       │
   PublicSite::build ──► ElementTemplates::resolveTheme(part) ──► 命中: ElementRenderer::render(theme doc, ctx)
     │                         (主题模板条件/优先级)                     ├─ header/footer 注入 site.php
     │                                                                  ├─ body 替换 theme_body
     │                                                                  └─ 404 渲染
     └─ 未命中 / 旧路径 ──► 现有 page_designs.home / /design/{slug} / Render::entryBody / Templates.body / views/site.php 回退
```

## 6. 统一文档模型（`ElementDocument`）

### 6.1 格式

```json
{
  "version": 2,
  "sections": [
    {
      "id": "sec_a1b2c3d4",
      "settings": { "bg": "#f5f5f5", "padding": "60 0", "max_width": 1200, "gap": 16 },
      "style": {},
      "responsive": { "tablet": {}, "mobile": {} },
      "when": null,
      "columns": [
        {
          "id": "col_e5f6a7b8",
          "width": 1,
          "style": {},
          "responsive": {},
          "when": null,
          "blocks": [ /* widget 或 structure 节点 */ ]
        }
      ]
    }
  ]
}
```

- **结构节点**（位于 `blocks[]` 中，可嵌套）：
  - `container`：`{id, type:"container", settings:{direction:"column|row", gap:0..100, align:"stretch|flex-start|center|flex-end", justify:"flex-start|center|flex-end|space-between", wrap:bool, max_width:320..1400}, style, responsive, when, bindings?: no, blocks:[...]}`。可嵌套 container，最大嵌套深度 3（容器自身深度，section/column 不计）；不能放在 section 层以外的非法位置（统一规范化时丢弃非法节点）。
  - `template_ref`：`{id, type:"template_ref", template_id:"etpl_...", style, responsive, when, layout?}`（`template_id` 必须匹配 `element_templates` id 形态；渲染时同一请求解析缓存 + 环检测 + 深度 ≤ 5；缺失模板输出空并返回诊断供编辑器提示）。
  - `loop`：`{id, type:"loop", settings:{collection:"posts", limit:1..50, offset:0..1000, order:"recent|oldest"}, style, responsive, when, blocks:[...], empty_blocks:[...]}`。`collection` 为集合 slug（按站点解析，禁止跨站）；loop 内不允许再嵌套 loop（v1 限制，规范化拒绝内层 loop 或丢弃其 blocks 并保留错误解析？——规范化丢弃内层 loop 节点以免歧义）。loop 内 `loopItem` 为当前条目。
- **组件节点**（16 种，沿用 `Blocks::defs()`）：`{id, type, data, style, layout?, note?, when?, responsive?, bindings?}`。
  - `style` 基础样式白名单沿用 `Blocks::cleanStyle`：`bg,color,font_size,font_family,line_height,padding,margin,radius,max_width,align`。
  - `responsive`：`{tablet?: styleSubset, mobile?: styleSubset}`，同一白名单；生成 `@media (max-width:1024px)` / `@media (max-width:640px)` 作用域 CSS（选择器 `[data-blkref="<id>"]` / `[data-el-id="<id>"]`）。无 `responsive` 时不产出额外 CSS，旧数据输出保持兼容。
  - `bindings`：`{fieldKey: {source, key, args?}}`（见 §9）。
  - `when`：内联条件数组（`Conditions` 结构）或字符串 `soul:<name>` 或 JSON 字符串（沿用现有逻辑）；合入 `MACHINE_FIELDS` 拒绝。
- **兼容与规范化**：
  - 无 `version` 的 `{sections:[...]}` 视为 v1，规范化后补 `version: 2`；旧 section/column 字段保留，无 `settings` 默认 `{}`。
  - `entries.data_json._blocks` 扁平数组读入时包装为 `{"version":2,"sections":[{"id":"sec_entry","settings":{},"columns":[{"id":"col_entry","width":1,"blocks":[...]}]}]}`；保存时若文档仅含单 section/单 column 且无 v2-only 顶层设置，则取出 `columns[0].blocks` 写回 `_blocks`（保持条目存储与旧读取兼容）；若编辑出多 section/column（entry 模式 UI 不提供新建顶层 section/column），保存仍回退包平或拒绝（实现按模式只允许 flat blocks + 可嵌套 container/loop/template_ref）。因此 entry 模式 API 校验：顶层仅一个 section、一个 column，块内允许结构节点。
  - 旧页设计文档（v1）读入自动补 `version:2`，`normalizeDoc` 保持三层结构；非法节点丢弃/裁剪，超上限抛 422。
- **上限（设计值，可在实现中按测试定稿）**：sections ≤ 100；每 section columns ≤ 4；每个 blocks 列表 ≤ 300；doc 总节点 ≤ 1000；container 嵌套深度 ≤ 3；template_ref 嵌套深度 ≤ 5；loop limit ≤ 50、offset ≤ 1000；JSON 字节：`entry_blocks` 文档 ≤ 240000（沿用 `Blocks::MAX_BYTES`），模板/整页设计文档 ≤ 512000；绑定字段数 ≤ 组件字段数、key 长度 ≤ 100；ID 匹配 `^[A-Za-z0-9_\-]{4,40}$`（模板 id `etpl_` + hex；页面/节点 ID 保留现有前缀 `pd_/sec_/col_/blk_/`，新结构节点 `el_` 前缀）。
- **API**：`normalizeDoc(mixed): array`（带 `version`）、`normalizeTemplateDoc`、`fromEntryBlocks(array): array`、`toEntryBlocks(array): array`、`normalizeStyle`/`normalizeResponsive`/`normalizeBindings`/`normalizeWhen`、`diagnostics` 收集。

## 7. 存储与迁移

**迁移 `migrations/29_element_templates.sql`**（幂等，仅新增）：

```sql
CREATE TABLE IF NOT EXISTS element_templates (
  id              TEXT PRIMARY KEY,          -- etpl_ + 12 hex
  site_id         TEXT NOT NULL,
  kind            TEXT NOT NULL DEFAULT 'library', -- library | theme
  type            TEXT NOT NULL,             -- library: page|section|container|widget ; theme: header|footer|single|archive|page|404
  name            TEXT NOT NULL DEFAULT '',
  doc_json        TEXT NOT NULL DEFAULT '{}',
  settings_json   TEXT NOT NULL DEFAULT '{}',
  conditions_json TEXT NOT NULL DEFAULT '{}',
  status          TEXT NOT NULL DEFAULT 'draft', -- draft | published
  priority        INTEGER NOT NULL DEFAULT 100,
  _rev            INTEGER NOT NULL DEFAULT 1,
  created_at      TEXT NOT NULL,
  updated_at      TEXT NOT NULL,
  deleted_at      TEXT
);
CREATE INDEX IF NOT EXISTS ix_element_templates_site ON element_templates(site_id, kind, type, status);
CREATE INDEX IF NOT EXISTS ix_element_templates_updated ON element_templates(site_id, updated_at);

CREATE TABLE IF NOT EXISTS element_revisions (
  id            TEXT PRIMARY KEY,            -- erev_ + 12 hex
  site_id       TEXT NOT NULL,
  target_type   TEXT NOT NULL,               -- template | page_design | entry_blocks
  target_id     TEXT NOT NULL,
  rev           INTEGER NOT NULL,            -- 目标对象保存后版本号（模板/页设计 _rev；条目用 rev）
  label         TEXT NOT NULL DEFAULT '',
  doc_json      TEXT NOT NULL DEFAULT '{}',
  settings_json TEXT NOT NULL DEFAULT '{}',
  created_at    TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_element_revisions_target ON element_revisions(site_id, target_type, target_id, rev);
```

- **不修改** `entries`/`page_designs`/`templates` 表结构。
- **站点全局令牌**：`Settings::set(siteId, 'design.tokens', [...])`；无配置时回退默认/当前生效模板 tokens。
- **修订**：模板/页设计/条目块保存成功后同事务写入 `element_revisions`（保留每目标最新 20 条，超出的旧记录删除）；恢复时读出快照经 `ElementDocument` 规范化后走正常保存路径（产生新 `_rev` + 新快照）；`element_revisions.doc_json` 存文档，`settings_json` 存该目标的 settings（条目块为空对象或 `_blocks_settings`）。
- **模板删除**：软删（`deleted_at`），保留修订；被引用模板缺失时 `template_ref` 渲染空并返回诊断；编辑器/列表提示引用关系或缺失状态。
- **状态**：模板 `draft|published`；`template_ref` 引用 draft 模板仅编辑器/预览可见？——首版：前台渲染 `template_ref` 要求模板 `status=published` 且未软删，否则按缺失处理；编辑器画布允许渲染 draft（预览上下文 `editor=true`）并提示。主题模板解析仅取 `status=published`。
- **CAS**：模板/页设计用 `_rev`；条目块保存沿用 `entries.rev` + `_blocks_rev`（`Blocks::saveDocument` 的 CAS 乐观锁）；所有 JSON API 冲突返回 409 及当前 rev。

## 8. 渲染管线（`ElementRenderer`）

### 8.1 入口

- `ElementRenderer::render(array $doc, array $ctx): string`，`$ctx` 至少包含：`site`（站点行）、`siteId`、`ctx`（`Context::collect` 访客/条件上下文）、`entry`（当前条目或 null）、`loopItem`（循环当前条目或 null）、`term`（归档分类/标签或 null）、`tokens`（`DesignTokens::resolve` 结果）、`locale`、`editor`（bool，是否编辑器/预览渲染，默认 false）、`templateDepth`/`templateStack`（内部）。
- `ElementRenderer::renderEditorCanvas(...)`（或同方法编辑器装饰模式）输出带 `data-el-id` / `data-blkref` / `data-node-type` 的画布 HTML 与编辑器诊断，仅供后台编辑器。
- 委托关系：
  - `PageDesign::render($doc, $siteId, $ctx)` → 构造 ctx → `ElementRenderer::render`；保持签名与已有行为（`when`、自由画布、全局 token CSS 仍按现有测试）。
  - `Render::entryBody($entry, $ctx, $allowTemplateLayout)`：若 `data._blocks` 存在则 `ElementDocument::fromEntryBlocks` → `ElementRenderer::render`（entry 上下文，loopItem/entry 可用）；否则回落现有 portableText/process 路径。
  - `PublicSite::build`：主题模板解析（§10）优先提供 header/footer/body/404；其余回退现有逻辑。
- 节点渲染：
  - `section`：`<section class="pd-section" data-el-id="sec_x" style=...>`，应用 `settings.bg/padding/max_width/gap` + `style` + `responsive`；columns 按现有 12 栅格比例（`width 1-4`）渲染；`when` 不命中整节跳过。
  - `column`：保留 `.pd-col pd-col--{w}` + `style/width` 计算 + `when`。
  - `container`：`<div class="el-container" data-el-id="el_x" style="display:flex;flex-direction:...;gap...">` 并按 `settings` 输出 flex 布局；`responsive`/`style` 覆盖；子节点递归。
  - `widget`：先做绑定解析（复制 `data` 并覆盖绑定字段，再走类型净化/`Blocks::renderBlock`）；块级 `when` 条件先判定；自由画布 `layout.mode=free` 保留现有逻辑（容器/段内自由定位按现有 `Blocks::freeCss`/`freeDocHeight`），`style`/responsive CSS 用 `[data-blkref="<id>"]` 作用域。
  - `template_ref`：解析 `template_id`（`ElementTemplates::find` 含 site 校验；前台要求 published、editor 允许 draft）；在 `templateStack` 中检测循环、深度 > 5 停止；命中则加载其 `doc_json` 用当前 ctx 递归渲染，叠加 `template_ref` 自身 `when/style/responsive/layout`；保留请求内模板解析缓存；缺失/未发布/循环输出空（编辑器输出占位 + 诊断）。
  - `loop`：按 `settings.collection` 查站点集合 slug；用站点隔离查询已发布条目（`site_id`, `collection_id`, `status=published`, `deleted_at IS NULL`，locale 匹配当前浏览语言或 NULL 默认，`order` recent/oldest，`limit` 1..50，`offset`），逐项把 `loopItem` 放入 ctx 渲染 `blocks`；无结果时渲染 `empty_blocks`；limit 超限按上限钳制；不写统计。
- **CSS 输出**：
  - 现有内联 `style` 输出保留（以便旧测试/旧数据输出控制）；`responsive` 覆盖收集到文档级/片段级 `<style>`，选择器使用 `[data-el-id="..."]` / `[data-blkref="..."]`，值走受控白名单生成，不允许任意 CSS。
  - 自由定位/窄屏降级沿用现有 `app.css` 规则并覆盖 `.el-container`/`.pd-doc`。
- **when 门控**：统一辅助方法（复用现有 `soul:xxx` 解析与 `Conditions::matches`；`MACHINE_FIELDS` 拒绝在 Conditions 内已有，保持一致）；对 section/column/container/template_ref/loop/widget 全部节点生效；模板条件也用同一条件清洗/匹配。
- **兼容输出**：无 `version`、无新节点/新字段的旧 `_blocks`/`page_designs` 输出结构保持现有 DOM 类名与顺序；新增 `data-el-id` 等属性仅在需要定位（editor 模式或有响应式/新节点）时输出或允许作为非破坏性增量；测试覆盖旧渲染语义不回归。

## 9. 动态内容绑定与循环（`ElementBindings`）

- **存储**：组件/loop 结构节点的 `bindings` 字段（仅对支持绑定的字段生效）。表单：
  ```json
  "bindings": {
    "title": { "source": "entry_field", "key": "title" },
    "image": { "source": "entry_field", "key": "cover", "args": { "fallback": "" } },
    "button_text": { "source": "site_field", "key": "name" },
    "color_hint": { "source": "token", "key": "accent" }
  }
  ```
- **source 白名单**：
  - `entry_field`：当前条目（loop 内为 `loopItem`，否则 `entry`）`data[key]`；key 必须匹配 `[A-Za-z0-9_\-]{1,64}` 且非 `_blocks` 等保留键；不得读取其他站点/条目。
  - `site_field`：站点白名单字段（`name`, `slug`, `locale` 等；不返回敏感字段）。
  - `term_field`：当前归档 term（slug/name 等白名单，若存在）。
  - `token`：`DesignTokens` 解析后的值（key 为令牌名白名单）。
  - `template_tag`：`key` 为 `TemplateTags` 目录中的标签表达（如 `field:title`、`site:name`、`token:accent`、`list:posts limit=5` 受长度与 `PATTERN` 限制），经 `TemplateTags` 在当前 ctx 展开并净化。
- **fallback**：绑定缺失/空值/非法 source→ 保留 `data[fieldKey]` 字面值；再为空即空串。绑定结果按目标字段类型经过 `Blocks` 的同款清洗（文本/URL/图片/富文本/HTML/列表列等），不绕过净化。
- **解析时机**：`renderBlock` 前由 `ElementBindings::resolveNodeData($block, $ctx)` 生成合并值；变体 `Variants::forBlock` 在渲染前照旧应用；绑定后的值仍参与变体/条件？顺序：`when` 判定 → `applyVariant` → 绑定解析 → `renderBlock`（与现有变体覆盖字段行为兼容；编辑器预览同顺序）。
- **loop 上下文**：`loopItem` 为当前条目数组；`loop` 子节点内 `entry_field`/`template_tag` 的 field 优先读 `loopItem`；递归渲染使用子 ctx（拷贝父 ctx 并设置 `loopItem`），不污染外层 ctx。
- **上限**：绑定每节点仅限该组件 `fields` 中键（结构节点仅允许其支持的 `settings` 字段? v1 仅组件绑定 + loop `settings` 可用 site/token 绑定：为简化，v1 绑定仅组件字段；loop 的 collection/limit 为固定配置，不支持绑定）。

## 10. 模板库与主题模板（`ElementTemplates` / `ElementPortability`）

### 10.1 服务与 CRUD

- `ElementTemplates`：
  - `listOf(siteId, filters: kind?, type?, status?, q?)`（未软删，按 updated_at desc）；
  - `get(siteId, id)`（含软删过滤；site 归属校验，不存在/跨站 404）；
  - `create(siteId, kind, type, name, doc, settings, conditions?, status?, priority?)`：校验 kind/type 组合（library: page/section/container/widget；theme: header/footer/single/archive/page/404），`ElementDocument` 规范化 doc，`DesignTokens`/settings 清洗，条件清洗，CAS 初始 `_rev=1`，写审计。
  - `update(siteId, id, patch, rev)`：CAS 校验；doc/settings/conditions/name/status/priority 更新；生成 `element_revisions` 快照。
  - `remove(siteId, id)`：软删；修订保留；审计。
  - `duplicate(siteId, id)`：复制文档/设置/条件，生成新 id，name 加「副本」；用于模板库/主题模板。
  - `saveAsTemplate(...)`：将编辑器传入的 doc/子树 doc 规范化为 library 模板（type 由调用方选 section/container/widget/page），默认 draft。
  - `revisions(siteId, type, targetId)`、`restoreRevision(...)`：列表与恢复（恢复经 `ElementDocument` 规范化，保存生成新 `_rev` 并写新快照，保留上限 20）。
  - `resolveTheme(siteId, part, ctx): ?array`：见 10.2。
- 模板库复用：`template_ref` 节点校验模板存在（创建/更新时校验同站 library 模板存在；缺失可保存但编辑器警告）；编辑器插入模板默认创建 `template_ref` 节点（保留链接）；「分离/展开」把模板 doc 顶层节点复制进当前位置并重新生成所有节点 ID（不保留链接），不修改源模板。

### 10.2 主题模板显示条件与解析

`conditions_json` 结构（全部可选，空对象 = 任意匹配）：

```json
{
  "targets": ["front", "page", "post", "archive", "404"],
  "collections": ["posts"],
  "entries": ["slug-a"],
  "languages": ["en", "ja"],
  "when": { "all": [ ... Conditions ... ] }
}
```

- 清洗：targets 白名单（`front|page|post|archive|404`），collections 为站点存在的集合 slug（保存时不存在也保留字符串但仅允许 slug 形态），entries slug 字符串（≤120 字符），languages 标签（≤20 字符、≤20 个），`when` 走既有条件清洗（可内联条件数组或 `soul:<name>` 字符串；`MACHINE_FIELDS` 拒绝）。
- 匹配（`resolveTheme($siteId, $part, $ctx)`）：
  1. 候选：`site_id=当前站点`、`kind='theme'`、`type=$part`、`status='published'`、`deleted_at IS NULL`。
  2. `targets` 非空必须有交集当前上下文 `page_type`（由 `PublicSite` 传入：`front` 首页/首页设计？——首页已有 home 设计优先，主题 `page` target 对应 `page`；`front` 匹配根路径首页；`post` 对应 `/post/{slug}`；`page` 对应 `/p/{slug}`/pages slug/通用页面；`archive` 对应集合/归档列表上下文；`404` 对应未找到页面）；`collections` 非空则当前 collection slug 必须在列（对 `post`/`archive` 有 collection 上下文）；`entries` 非空则当前条目 slug 必须在列；`languages` 非空则当前 `locale`/`lang` 在列（空语言按站点默认语言匹配）；`when` 递归用 `Conditions::matches($when, $ctx)`（`soul:` 先解析灵魂条件）。
  3. 排序：`priority ASC`（数值小优先级高，与现有变体"小的先看"一致），其次条件精确度（约束字段数多者优先），再 `updated_at DESC`、`id ASC` 确定性兜底。命中第一条。
- 前台接入（`PublicSite::build`）：
  - 计算 `page_type` 与上下文；分别解析 `header`、`footer`、以及 body 对应（`post`→`single`；`page`→`page`；集合/归档列表→`archive`；未命中先 fallback 但若存在 `404` 模板则将 404 输出其 doc）。
  - `header`/`footer` 命中：`ElementRenderer::render` 结果注入 `views/site.php` 的新可选变量 `header_html`/`footer_html`（非空替换旧 header/footer；空走旧 header/footer）。
  - `single`/`archive`/`page` 命中：渲染结果作为 `theme_body`（或 dedicated 容器），覆盖旧 body 渲染路径（首页设计 `home` 仍优先，首页设计优先于主题 page/front 模板——保持 `/` 现行为；若想用主题 front 模板需移除 home design，文档明确）；未命中回退现有逻辑（`homeDesign`、模板 body、`Render::entryBody`、旧 `site.php`）。
  - 404：`PublicSite` 不存在的页面/集合路径统一经 `themeNotFound($site)` 尝试 `404` 主题模板，未命中用现有内置 404 HTML；`/design/{slug}` 不存在保持现有返回。
  - 预览：`Preview`/编辑器模板预览传入 `editor`/`preview` 标记，使用样例上下文（选样例条目/集合）调用同一解析但带指定模板 ID 时直接渲染该模板，不写统计/审计。
  - 兼容：`/design/{slug}` 独立 html 输出、`page_designs.slug=home`、`Templates.body` + `[[tag]]`、i18n 版本、合规门禁等现有路径不变。

### 10.3 后台页面

- 模板库：`/admin/s/{site}/templates/library`（列表/搜索/筛选 kind=library+type、新建、复制、删除、导入导出入口）；`/templates/library/new` 与 `/templates/library/{id}/edit`（统一编辑器 template 模式 + 模板属性栏）。
- 主题模板：`/admin/s/{site}/templates/theme`（按 type 分组列表、状态/条件摘要、优先级、预览、新建/复制/删除）；`/templates/theme/{id}/edit`（统一编辑器 + 条件编辑器 + 优先级/状态/预览）。
- 全局样式：编辑器内的「全局样式」面板 +（可选）独立 `/admin/s/{site}/design/tokens` 入口保存站点 `design.tokens`；首版可只做编辑器面板 + 保存端点（后台模板/页设计编辑器均可用）。
- 修订：编辑器/列表提供「历史版本」抽屉/页（列表、预览、恢复，恢复需确认）。
- 删除旧模板表单 `template_edit.php` 的编辑职责：路由 `/templates/{id}`、`/templates/new` 改渲染统一编辑器（mode=template_theme? 旧 `templates` 是站点皮肤主题 tokens/CSS/body；需要保留编辑站点主题）——**重要**：现有 `templates` 是站点皮肤（tokens/css/body/layout），不是新 `element_templates`。用户选择统一内核 + 删除旧模板表单。如何迁移站点皮肤编辑？
  - 方案：保留 `templates` 表及其 tokens/css/body 语义（非目标不改），但把旧表单编辑迁移到统一编辑器吗？统一编辑器的文档模型是 `element_templates`，站点皮肤 `templates` 仍含 tokens/css/body（HTML 骨架）。删除旧模板表单需提供替代编辑入口：可将 `templates` 的 tokens/css/body 编辑迁到新后台页面/统一编辑器壳的「站点主题」模式（非文档画布）：tokens 与 CSS/body 仍表单化；或者把站点主题纳入 element_templates 主题模板？这可能过度。
  - 重新审视：旧模板表单 `views/pages/template_edit.php` 是「外观模板（tokens+CSS+body）」，本次统一模板体系是新增 `element_templates`（library/theme），两者用途不同（站点皮肤 vs 页面部件/模板）。用户选择"删除旧编辑器"主要指旧块编辑器/整页设计器/旧模板表单？他选择的选项原文："完成迁移并删除旧编辑器（blocks.js/page_design.js/模板表单/不再使用的旧路由与样式）"。所以旧模板表单也要删除/迁移。要删除旧模板表单，必须将站点皮肤编辑迁到统一体系。最清晰的设计：**将站点皮肤 `templates` 也纳入统一编辑器/模板体系**：保留 `templates` 表和现有 `Templates::active` 逻辑以兼容，但编辑器入口 `/templates/{id}` 改用统一编辑器壳的「站点主题」模式：外观令牌编辑（DesignTokens）+ 自定义 CSS + 骨架 body（可保留为代码/高级模式），不再使用旧 `template_edit.php` 表单（或新视图取代）。或者更彻底：把 `templates.body` 骨架迁为 `element_templates` kind=theme 的 `page` 模板？风险高且会改变现有 skin 行为；用户选择增量，所以保留 `templates` 数据表但新编辑器提供「站点主题」模式。
  - 决定：统一编辑器支持第 5 种模式 `site_theme`（站点皮肤）：左/中画布展示站点主题关键区块？但 `templates.body` 是整页 HTML 骨架，不是文档。统一编辑器对 `site_theme` 模式可以只提供「设计令牌 + 自定义 CSS + 骨架源码/可视化静态预览」（非三栏文档树），或将其视为 `templates` 的编辑页整合进模板页。为不复杂化，设计为：站点主题（`templates`）保留独立编辑页但改用新壳/新视图（`views/pages/site_theme_edit.php` 或统一编辑器 shell 的 `site_theme` 模式）：令牌面板 + CSS + body 文本域/标签插入 + 预览；删除旧 `template_edit.php` 及其 JS。后台模板列表 `/templates` 保留（站点皮肤列表，可跳转新编辑页）。模板库/主题模板是新的 `element_templates` 页面（`/templates/library`、`/templates/theme`）。
  - 这样删除旧模板表单（`template_edit.php`）同时保留站点皮肤功能；统一编辑器主体用于 element 文档，站点皮肤页使用统一壳/样式但不强行转为文档树。在 Design Doc 中明确这一边界，避免实现时误会。任务 5.8/8.2 要体现站点皮肤新编辑页。
- 删除清单（平价验收后）：`public/assets/blocks.js`、`public/assets/page_design.js`、`views/pages/entry_blocks.php`（由统一编辑器视图替代）、`views/pages/page_design_edit.php`、`views/pages/template_edit.php`（由站点主题新视图替代）、`views/partial/block_field.php`?（若新编辑器用 JS 元数据渲染，旧 partial 可能仅 AI/其他页面用——按引用检查后删/保留必需）、旧编辑相关 CSS（`.blk-*`/`.pd-editor` 等）与只被旧编辑器使用的 Admin handler（如 `entryBlocks` 保留为通用 editor 入口函数名或重定向到新路由；旧路由 URL 保留映射）。变体/预览/AI/模板标签路由与 handler 保留。
- 路由映射（保持旧 URL 可用）：
  - `GET /admin/s/{site}/page-designs/{id}/edit` → 统一编辑器（mode=page_design）
  - `GET /admin/s/{site}/page-designs/home` → 创建/跳转首页设计编辑（统一编辑器）
  - `GET /admin/s/{site}/entries/{id}/blocks` → 统一编辑器（mode=entry_blocks）
  - `GET /admin/s/{site}/templates/{id}` → 站点主题编辑新页（mode=site_theme, `templates` 表）；`/templates/new` 同
  - 新: `/admin/s/{site}/templates/library`, `/library/new`, `/library/{id}/edit`, `/templates/theme`, `/theme/new`, `/theme/{id}/edit`
  - 辅助保留: `/blocks/variants/*`、`/entries/{id}/blocks/ai*`、`/templates/preview`、`/templates/tags*`、`/pages`? `/preview/*`、`/templates/apply|save|delete` 等（保存站点主题仍用现有 `templateSave` 或新 JSON 端点）。
- 新 HTTP 端点（命名最终实现可微调）：
  - `GET /admin/s/{site}/elementor/config` → 元数据 JSON（widgets/style slots/structures/tokens/template catalog/modes/limits）
  - `POST /admin/s/{site}/elementor/render` → 请求 `{mode, doc, settings?, context?:{entry_id?,collection?,lang?}}`，返回 `{html, css, tokens, diagnostics}`；CSRF、站点权限、体积/规范化上限；不写统计/审计。
  - `POST /admin/s/{site}/page-designs/{id}`（支持 `Accept: application/json`/`X-Elementor: 1` 返回 `{ok, rev, updated_at}`，否则沿用 303 重定向）、`POST /admin/s/{site}/entries/{id}/blocks`（同理 JSON/redirect；`Blocks::saveDocument` 或新统一保存保留 CAS）、`POST /admin/s/{site}/templates/library/{id}`、`/templates/theme/{id}`、`/templates/library/{id}/duplicate|delete|restore-revision` 等。
  - `POST /admin/s/{site}/elementor/import`（`payload` 或上传文件 + `mode`）与 `GET/POST /admin/s/{site}/elementor/export`（或 `/templates/export`）。
  - 所有 JSON 写请求校验 `_csrf`/CSRF 头/字段、`Auth` 站点权限、`site_id` 归属、`_rev` CAS；失败返回统一 `{ok:false,error,code?,rev?}` + 4xx。

## 11. 统一编辑器前端（原生 JS）

- **入口视图** `views/pages/elementor_editor.php`：接收 `mode`（`entry_blocks|page_design|template_library|theme_template|site_theme`）、`entity`（entry/design/template 行）、`doc`、`settings`、`tokens`、`rev`、`saveUrl`、`renderUrl`、`configUrl`、`previewUrl`、`examples`（样例上下文选项）、`canPublish` 等；输出壳 DOM（顶栏、左面板、画布容器、右检查器、弹窗/抽屉容器、隐藏 JSON 表单/CSRF）并注入 `window.__ELEMENTOR`；加载 `/assets/elementor.js`（及 `elementor.css` 或并入 `app.css`）。
- **JS 结构（`public/assets/elementor.js`，命名空间 IIFE/全局 `window.ElementorEditor`）**：
  - `state`：`doc/settings/tokens/selection(路径或节点 id)/device('desktop'|'tablet'|'mobile')/dirty/rev/history/redo 栈/panelTab/mode/entity`。
  - `store`：不可变式更新 + 快照历史（≤50；文本输入合并 debounce）、脏标记、事件总线。
  - `api`：fetch 封装（CSRF、JSON、错误/409 处理、超时、片段渲染并发取消/序号）。
  - `canvas`：首屏使用服务端渲染的 HTML；render 请求防抖 250ms（拖拽中显示 drop indicator，松手后提交）；保留选区/滚动；包裹节点 click/hover 浮层（浮动工具条 + 选中轮廓）；缩放/平移/全屏/设备宽度切换（复用现有 CSS 概念）。
  - `panels`：左侧 tab（组件按 `Blocks::grouped()` 分组 + 结构节点 + 模板库列表/搜索）；拖拽（HTML5 DnD + `dataTransfer` 类型）与键盘/点击添加；导航器树（可展开、点击选中、上/下移）。
  - `inspector`：右栏 tabs（Content / Style / Advanced）；由 `config.widgets[type].fields`、样式 schema、高级 schema 生成控件；修改 field → 更新 `state.doc` 对应节点 → 触发画布刷新与序列化；设备非 desktop 时 Style 控件写入节点 `responsive[device]`；Advanced 含 anchor、条件 `when`、绑定 `bindings`、`template_ref`/`loop`/`container` 设置；站点主题/文档令牌面板（「全局样式」抽屉）。
  - `template`：存为模板（弹窗 name/type/scope 选区或整文档 → 创建 library 模板）；插入模板（默认 `template_ref` 链接 / 「分离展开」复制节点并重映射 ID）；替换/去链接/缺失模板警告。
  - `dialogs`：整页预览浮层（保留 `data-open-canvas` / `#blk-fp` / `#blk-fp-frame` 入口与关闭）；AI 面板/动作（复用现有 AI 接口/表单，按 entry 模式显示）、变体配置（复用 `/blocks/variants/*` 端点，内联或模态——满足画布内变体配置与命中预览）；历史版本抽屉（列表/预览/恢复）。
  - `save`：提交 `{doc, settings, tokens?, _rev, _csrf}` 到对应保存端点；成功更新 rev/清除脏标记；409 弹窗「重新加载最新版本 / 放弃本次修改」；离开页面前 `beforeunload` 提示。
- **站点主题模式 `site_theme`**：复用统一壳的顶栏/预览/令牌/CSS/body 编辑与保存到现有 `templates` 表（tokens + css + body）；不参与文档树拖拽；用于替代旧 `template_edit.php` 表单（保留 token 控件 + 标签选择器 + iframe 实时预览能力）。
- **可访问性/键盘**：节点选中、上移/下移、删除、复制、撤销/重做快捷键、检查器控件标签与必填校验；移动端后台窄屏布局最小可用（单栏折叠）。
- **样式**：新 `elementor-*.` 类 + 统一节点渲染样式，独立 `public/assets/elementor.css`（或并入 `app.css`）；旧 `.blk-editor`/`.pd-editor`/模板表单 CSS 迁完后删除。

## 12. 模板导入导出（`ElementPortability`）

- **格式** `anglersites.elementor/v1`：
  ```json
  {
    "format": "anglersites.elementor/v1",
    "version": 1,
    "exported_at": "2026-12-17T10:00:00+08:00",
    "templates": [
      {
        "kind": "library",
        "type": "section",
        "name": "Hero Banner",
        "doc": { "version": 2, "sections": [] },
        "settings": {},
        "conditions": {},
        "status": "draft",
        "priority": 100
      }
    ],
    "page_designs": [
      {
        "name": "首页",
        "slug": "home",
        "doc": { "version": 2, "sections": [] },
        "settings": {}
      }
    ]
  }
  ```
- **导出**：后台（模板库/主题模板/整页设计列表勾选或单条）与 MCP 工具；选项：ids 或 filters（kind/type）/单条；`page_designs` 导出不含站点仅有的敏感设置（无）；`element_templates` 导出不含 id 时？可带 `source_id`（仅用于 tracking，不用于覆盖除 overwrite 显式策略）；不导出站点密钥/令牌/用户数据；媒体保留 `/media/{id}` 引用；响应 `Content-Type: application/json` + `Content-Disposition: attachment`（后台）。
- **导入**：
  - 输入：上传 `.json` 文件（限 ≤ 2MB）或粘贴 JSON；`mode`: `copy`（默认）| `overwrite`；限定目标站点当前管理员。
  - 校验：`format` 精确匹配；`templates`/`page_designs` 数组、每条 kind/type/name/doc 结构；总条目上限（如 200 模板 + 100 文档）；逐项经 `ElementDocument::normalize` + `ElementTemplates` 条件/settings 清洗；非法结构/超限直接失败（整批事务回滚），返回逐项错误列表 `{index,target,path,message}`。
  - `copy`：为每个模板生成新 id（`etpl_...`）、所有节点 ID 重新生成、`template_ref` 引用在本批导入模板范围内按旧 id→新 id 重映射；不在本批的 `template_ref` 保留但标记警告/（或置空？）——设计：保留原 template_id，若目标站不存在对应模板则保存成功但编辑器/列表给出缺失警告；`page_designs` 生成新 id，slug 冲突自动加 `-import-2` 等后缀；`status` 导入为 `draft`（避免直接把未知模板发布到线上）除非导出项为 theme 且显式 `preserve_status=true`? 简化：导入模板状态一律 draft，审计。
  - `overwrite`：仅当条目包含 `target_id`（或导出源 id 与目标站同 id）且目标存在且 kind/type 一致时更新；乐观锁以当前 `_rev` 为基础（单事务内串行读取更新），冲突则整批失败报告；模板节点 ID 仍重映射? 为了稳定性，overwrite 保留原目标模板 id，但文档内节点 ID 按新生成（避免与旧引用不一致？若外部 template_ref 指向节点 id 不依赖，变体 target_ref 可能指向块 id —— 重映射会导致变体失效）。综合：overwrite 模式保留模板 id 但重生成节点 ID；copy 亦然（导入不会携带变体关联，v1 不导入 variants）。
  - 事务：DB 事务包裹全部写入；任一错误回滚；成功写审计 `element.import`（counts/mode/source）；返回 `{ok, created:{templates,page_designs}, errors:[], warnings:[]}`。
  - 跨站：所有写入 `site_id=当前站点`；模板 id 若与目标站其他 kind/id 冲突则按 copy 处理或报错；不可引用其他站点数据。
- **MCP**：`element_template_export` / `element_template_import` 接受/返回同样结构；导入大小限制同后台。

## 13. 全局样式令牌（`DesignTokens`）

- `DesignTokens::SLOTS` = `Templates::SLOTS` 现有 12 项保留键名/控件/默认值 + 新增（名称在实现定稿，建议）：
  - `space`（range 0–64，默认 16，单位 px → `--t-space`）
  - `heading_font_size`（range 20–72，默认 36，px → `--t-heading-size`）
  - `small_font_size`（range 10–18，默认 13，px → `--t-small-size`）
  - `shadow`（choice: `none|soft|strong`，默认 `soft` → `--t-shadow` 对应受控值）
- 解析优先级：`DesignTokens` 内置默认 < 当前生效站点主题模板 tokens（`Templates::active()['tokens']`，已在 skin 中使用）< 站点设置 `design.tokens`（全局样式面板）< 文档 `settings_json.tokens`（page_design/element_template；entry 无文档级）。
- 输出：`DesignTokens::css($resolved)` 生成 `:root{--t-*}`（现有 12 项 CSS 变量名不变，新增属性追加；默认值兜底）；`Templates::css()` 继续负责站点 skin 基础 CSS 并兼容旧调用（内部可复用 DesignTokens 的 sanitize/CSS 变量生成，输出保持旧站点不回归）；页面/模板文档级别可通过作用域 CSS 覆盖（如 `.pd-doc` 容器或 `<style>` 中 `[data-el-scope]`）；渲染时把 `var(--t-*)` 可用性接入文档样式（新节点容器可消费 `--t-*`）。
- 编辑器「全局样式」面板：作用域切换（站点全局 / 当前文档），控件由 `DesignTokens::SLOTS` 元数据生成；保存站点全局走 `POST /admin/s/{site}/design/tokens`（或合并到编辑器保存），保存后全站生效；修改即时刷新画布（片段渲染带上新 tokens）。

## 14. 安全、兼容与边界

- **安全**：所有文档/绑定/条件/设置服务端规范化 + 白名单；渲染输出文本/URL/富文本/HTML/CSS 沿用现有净化；响应式 CSS 由受控值生成并用属性选择器限定；模板引用/loop 站点隔离与上限/环检测；导入不信任外部 JSON（先校验后写、体积/数量限制）；后台/MCP 写操作 CSRF/权限/站点归属/CAS；编辑器预览/渲染端点不写统计、不改变线上判定。
- **兼容**：
  - `entries._blocks` 旧读取与渲染路径（`Render::entryBody` 先块后 body）保持；`portableText` 回退保留；条目 rev/CAS 保留。
  - `page_designs` 旧文档（含 `sections` 为空/单 section/旧字段）由 `ElementDocument` 兼容并正常渲染；`PageDesign::render/css` 签名不变（可加可选参数）。
  - `Templates` 站点皮肤表/`templates.ACTIVE_KEY`、`TemplateTags`、`body` 骨架、`layout` 预设、`i18n`、`PublicSite` 旧路由（`/`、`/p/`、`/post/`、`/design/`、政策页、slug 路由、合规门禁）不变；主题模板未命中即旧行为。
  - 旧 URL 后台入口保持可访问；`templates`（站点皮肤）用新视图保留功能；旧编辑器文件删除但相关后端辅助端点保留。
- **性能**：模板解析请求内缓存；`template_ref` 每请求最多解析 50 次/深度 5；`loop` limit ≤ 50；画布片段渲染防抖 + 全量文档限制 512KB；编辑器首屏由 PHP 一次渲染；避免 N+1（loop 查询一次批量/逐项渲染可接受，上限 50）。
- **数据/审计**：模板创建/更新/删除/复制/导入/导出/恢复修订写 `Audit::log`（复用现有 Audit 类，target/template 或 document）。

## 15. 测试策略

- **单元/集成（无 HTTP）**
  - `tests/elementor_document_test.php`：v2 规范化、v1/legacy `_blocks` 兼容与往返、嵌套容器/上限/深度、非法样式/条件/绑定丢弃/裁剪、ID 稳定、`Diagnostics`。
  - `tests/elementor_binding_test.php`：五类数据源、fallback、字段类型清洗、loop 查询（site/published/locale/limit/order/空态/上限）、循环上下文、when（含 soul）与机器字段拒绝、XSS/非法 URL 净化。
  - `tests/elementor_template_test.php`：`element_templates` CRUD/CAS/软删/复制/站点隔离、模板库存/插/分离、条件清洗与主题解析匹配/优先级/精确度/回退、缺失/草稿/循环引用降级、`element_revisions` 快照/恢复/保留 20。
  - `tests/elementor_import_export_test.php`：导出→导入 roundtrip、copy ID 重映射与 `template_ref` 重映射、overwrite 更新/冲突、非法格式/超限/事务回滚、条件/绑定/响应式保留、跨站隔离。
  - `tests/elementor_render_test.php`（可合并入 document/template）：统一渲染器各节点 CSS/响应/自由画布/旧输出兼容、PublicSite 主题模板 header/footer/body/404 注入与回退（HTTP 或调用 `PublicSite::build`）。
- **HTTP/后台**
  - `tests/elementor_editor_test.php`：编辑器壳各入口（page-design/home/entry blocks/templates/library/theme/site_theme）返回 200/包含 `__ELEMENTOR`+`elementor.js`；config 端点元数据；render 端点鉴权/CSRF/大小限制/输出；保存 JSON/redirect、`_rev` 409、CSRF 拒绝；后台模板库/主题模板/导入导出/修订恢复/权限与站点隔离；旧编辑器资源/视图删除后旧 URL 仍指向统一编辑器；保留辅助路由（变体预览/模板标签/preview）可用。
  - 更新/新增到 `scripts/verify.sh`，并全量回归 `page_design_test`、`home_design_test`、`blocks_test`、`blocks_render_test`、`blocks_editor_test`、`blocks_design_test`、`blocks_wysiwyg_test`、`template_tags_test`、`layout_test`、`i18n_test`、`theme_default_test`、`migrate_test`、`admin_test`、`e2e`。
- **手工验收演示**：整页设计嵌套容器+响应式；条目正文统一编辑（含变体/AI/整页预览）；模板库保存/插入/分离；主题模板 header/footer/single 条件命中与未命中回退；全局令牌站点+文档覆盖；动态绑定+loop；导出→导入副本恢复；历史版本恢复。

## 16. 交付分期（供 Build 计划）

1. 数据与模型：迁移、`ElementDocument`、`DesignTokens`、适配器、测试。
2. 渲染：`ElementRenderer`、`ElementBindings`、`PageDesign`/`Render` 接入、PublicSite 主题模板解析与回退、渲染/绑定测试。
3. 模板服务与后台：`ElementTemplates`、`element_revisions`、模板库/主题模板 CRUD/条件/解析端点、导入导出服务 + 后台页面 + 测试。
4. 统一编辑器：配置/片段渲染/保存 JSON 端点、编辑器壳视图、`elementor.js`/CSS（画布/检查器/拖拽/导航器/历史/模板/预览/冲突）、旧入口切换与旧文件删除、HTTP 测试。
5. MCP/文档/收尾：MCP 工具与 schema、`docs.php`/skills 文档、测试接入 verify、全量回归与验收演示。

## 17. 留给实现者的决策

- 具体类/方法命名与是否将部分辅助方法并入现有 `Blocks`/`PageDesign`（遵循现有风格即可，本设计给出的 `Element*` 命名为建议）。
- 新增令牌的最终清单/命名/默认值（须保持旧键名与默认不变）。
- 编辑器 JS 内部是否再拆多文件、渲染防抖精确毫秒、历史栈具体长度实现细节（满足设计目标即可）。
- `loop` 排序实现细节（recent/oldest 与 i18n/locale 过滤的实现方式须与 `Entries::publicList` 语义一致）。
- 站点主题（`templates`）新编辑页是否复用统一壳部分组件还是独立简洁视图（需保留 tokens/CSS/body 功能并删除旧表单）。
