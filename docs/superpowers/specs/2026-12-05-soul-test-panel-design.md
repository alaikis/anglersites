---
impetus_change: fill-test-gaps
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-05-fill-test-gaps
status: final
---

# 技术设计：分身分层体系条件测试面板（前台内嵌）

> canonical spec = OpenSpec delta spec `openspec/changes/fill-test-gaps/specs/soul-test-panel/spec.md`。本文件只做技术实现设计，不重定义需求。

## 意图与为什么

管理员需要在前台预览时，页内直接看到"当前模拟条件下，分身分层体系（`Gate → Souls → entry/block/tag/field` 变体）如何命中与呈现"，并可切换条件、直达编辑。现状是诊断只在后台 `views/pages/preview.php`，前台只有只读 `banner()`，体验割裂。本设计把诊断内嵌到前台。

## 目标 / 非目标 / 反目标

- 目标：前台内嵌诊断面板；诊断覆盖完整链路；条件无状态切换；post 页编辑直达。
- 非目标：不做自动化测试基建（runner/覆盖率/模块单测）；不重写后台 preview 面板；不引入前端框架/构建链；不改 DB schema。
- 反目标（做了即失败）：面板泄露 `is_bot`/`risk_score`/审核员判定字段；提供任何审核规避入口；未授权请求看到面板。

## 约束

- 复用现有 `Preview` 的签名（HMAC + TTL 1800s）、角色（owner/admin）、`presets()`、`ctxPreview()`、`diagnose()`、`urlFor()`。
- 复用后台同源 `/preview/{slug}/...` 通道；零新增写端点。
- 输出全部 `Str::h()` 转义；富 HTML 走 `Render::sanitizeHtml()`。
- 机器判定字段（`is_bot` 等）不在 `Context::FIELDS`，禁止进入诊断 `ctx`。

## 方案（已确认取舍）

### 数据层：扩展 `Preview::diagnose()`
确保返回完整链路：`gate`（decision/reason/geo_mode/rating）、`souls[]`、`entry[]/block[]/tag[]/field[]`，每项 `label/status/conditional/matched/effective/detail/text`。`detail = Conditions::explain($conds,$ctx)`（逐条件 `field/op/want/got/hit`），`matched = Conditions::matches()`，`effective = isActive && matched`。

### 渲染：新增 `Preview::adminbar()`
- 顶部固定工具条（`position:fixed;top:0;z-index:2147483647`）：站点名 + "预览模式" + 模拟上下文摘要（转义）+ 展开按钮。
- 诊断抽屉：**默认收起**（已确认）；展开后渲染 `diagnose()`——Gate 一行 + Souls + entry/block/tag/field 分组，命中徽标 + 条件文本 + 未命中原因。
- 条件切换：预设下拉（`presets()`）+ 自定义条件，跳转 `urlFor($site,$path,$overrides)`（无状态 GET）。
- 编辑直达：`path` 匹配 `/post/{slug}` 且 `Entries::publicFind()` 命中时给"编辑此条目"→ `/admin/s/{site}/entries/{id}`。

### 注入：`PublicSite::render()`
`Preview::isActive()` 时注入 `adminbar()`（顶）+ `banner()`（底，**保留**合规提示，已确认）。二者职责不重叠。

### 触发边界（继承）
仅 `enabled()` + owner/admin + 有效签名时激活；普通访客/未签名/过期完全不注入。

## 留给实现者

- `adminbar()` 的具体 HTML/CSS/原生 JS（展开收起、下拉跳转）——按现有后台 UI 风格实现，无构建链。
- `diagnose()` 若个别字段（如 `gate`）尚缺，按 spec 补齐。
- 面板样式与 `views`/`public/assets/app.css` 的协调。

## 测试策略

新增 `tests/preview_adminbar_test.php`：激活条件、注入位置、摘要转义、预设 URL、Gate/Souls/变体分层字段、编辑链接（命中/未命中）、敏感字段不出现。复用现有 `ok()` + 临时 SQLite 副本模式。回归后台 preview 面板与 banner。

## Approaches（取舍记录）

- 诊断入口：选**前台内嵌面板**（用户定），非跳后台——为的是在前台就地看全链路，代价是需在前台现算 `diagnose()`。
- 编辑链接：选**仅 post 页精准定位**（用户定），非全页解析——避免 archive/自定义页解析不到的边界噪音。
- 条件切换：选**无状态 GET**，非新增写端点——零 CSRF 写面；代价是不做"记住上次条件"。
- 底部 banner：选**保留**（用户定），非合并——合规提示常驻，顶部面板专注操作与诊断。
