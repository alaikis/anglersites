---
change: fill-test-gaps
design-doc: docs/superpowers/specs/2026-12-05-soul-test-panel-design.md
base-ref: 131f15c75e9609c03a46d76c5b16aeb5c05e8e3f
archived-with: 2026-12-05-fill-test-gaps
---

# 分身分层体系条件测试面板（前台内嵌）Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 在前台预览态注入一个可展开的"分身分层诊断面板"，让 owner/admin 在真实前台看到 `Gate → Souls → entry/block/tag/field` 在模拟条件下的命中与生效，并可切换条件、直达条目编辑。

**Architecture:** 扩展 `app/Preview.php`（`diagnose()` 补全链路 + 新增 `adminbar()` 渲染），在 `PublicSite::render()` 的 `Preview::isActive()` 分支注入顶部 `adminbar()` 与底部 `banner()`；条件切换复用 `presets()`/`urlFor()` 无状态 GET。

**Tech Stack:** PHP 8.3（无框架），原生 HTML/CSS/JS 片段，自研测试脚本（`ok()` 断言 + 临时 SQLite 副本）。

**Spec:** `openspec/changes/fill-test-gaps/specs/soul-test-panel/spec.md`（canonical）；设计见 `docs/superpowers/specs/2026-12-05-soul-test-panel-design.md`。

## Global Constraints

- 面板仅在 `Preview::enabled()` + 角色 ∈ {owner, admin}（`Access::roleOf`）+ 有效 HMAC 签名（`__pv`/`__sig`，TTL 1800s）时渲染；普通访客/未签名/过期 MUST 零输出。
- 诊断 `ctx` 与面板输出 MUST NOT 含 `is_bot`/`risk_score`/审核员判定字段；MUST 无审核规避入口。
- 所有插值 MUST `Str::h()`；富 HTML MUST `Render::sanitizeHtml()`。
- 零新增写端点；条件切换走带签名 GET（`/preview/{slug}/...`）。
- 不引入前端框架/构建链；不改 DB schema。
- 注释/文案用中文，匹配现有 `app/` 与 `views/` 风格。

## Review Focus

- 未授权访问：面板是否在普通访客/签名过期时彻底不渲染 → Task 7 断言。
- 机器判定字段泄露：面板/诊断是否误出 `is_bot`/`risk_score` → Task 7 断言。
- 转义：模拟上下文/标签含特殊字符是否经 `Str::h()` → Task 7 断言。
- 注入位置：是否 `<body>` 后注入、与底部 banner 共存不冲突 → Task 3/7。
- 编辑链接边界：非 post 页是否不显示、post 页是否指向正确条目 → Task 5/7。

archived-with: 2026-12-05-fill-test-gaps
---

### Task 1: 扩展 `Preview::diagnose()` 覆盖完整链路

**Files:**
- Modify: `app/Preview.php`（`diagnose()` 方法，约 280 行起）

**Interfaces:**
- Consumes: `Gate::forSite($site,$geo)`、`Souls::listOf()/conditionsOf()`、`Variants::listOf()/effectiveConditions()/conditions()`、`Conditions::explain()/matches()`、`Context::collect()`。
- Produces: `diagnose(array $site, array $ctx, string $path='/'): array`，返回键 `path`、`ctx`（仅 `Context::FIELDS` 子集）、`gate{decision,reason,geo_mode,rating}`、`souls[]`、`entry[]/block[]/tag[]/field[]`；每项 `one()` 结构 `{kind,label,status,conditional,matched,effective,detail,text}`。

- [ ] **Step 1: 写失败测试**（`tests/preview_adminbar_test.php` 先建骨架，本任务先加 diagnose 用例）——构造含 Gate 规则 + 1 个 Soul + entry/block/tag/field 各 1 个变体的站点，断言 `diagnose()` 输出含 `gate.decision` 与四类变体分组且各含 `matched/effective/detail`。运行见 Step 2。

- [ ] **Step 2: 运行确认失败**

Run: `php tests/preview_adminbar_test.php`
Expected: FAIL（`gate` 或某变体分组缺失）

- [ ] **Step 3: 实现**——按需补齐 `diagnose()` 中 `gate` 字段与 entry/block/tag/field 归类（复用现有 `Variants::listOf()` + `target` 分派；缺 `effectiveConditions` 时回退 `conditions()`）。

- [ ] **Step 4: 运行确认通过**

Run: `php tests/preview_adminbar_test.php`
Expected: PASS

### Task 2: 新增 `Preview::adminbar()` 渲染（工具条 + 默认收起抽屉）

**Files:**
- Modify: `app/Preview.php`（新增 `adminbar(array $site, string $path): string`）

**Interfaces:**
- Consumes: `self::$overrides`、`self::$active`、`presets()`、`urlFor()`、`diagnose()`、`Str::h()`。
- Produces: `adminbar(array $site, string $path): string`——返回顶部固定工具条 HTML（站点名 + "预览模式" + 摘要 + 展开按钮）与默认收起的诊断抽屉（含 Gate/Souls/变体分组）；未激活时返回空串。

- [ ] **Step 1: 写失败测试**——断言激活时 `adminbar()` 输出含"预览模式"、上下文摘要（转义后）、Gate 决策文案；未激活（`$active=false`）时返回空串。

- [ ] **Step 2: 运行确认失败**

Run: `php tests/preview_adminbar_test.php`
Expected: FAIL（`adminbar` 未定义）

- [ ] **Step 3: 实现**——`adminbar()` 在 `!self::$active` 时返回 `''`；否则渲染工具条 + 抽屉（抽屉 `hidden` 默认收起），摘要与诊断文本全部 `Str::h()`；条件预设下拉项用 `urlFor()` 生成跳转 URL；原生 JS 仅做展开/收起。

- [ ] **Step 4: 运行确认通过**

Run: `php tests/preview_adminbar_test.php`
Expected: PASS

### Task 3: 接线注入点 `PublicSite::render()`

**Files:**
- Modify: `app/Controllers/PublicSite.php:36-40`（现有 `banner()` 注入处）

**Interfaces:**
- Consumes: `Preview::isActive()`、`Preview::banner()`、`Preview::adminbar()`。
- Produces: 预览态页面 `<body>` 后同时注入 `adminbar()`（顶）与 `banner()`（底）。

- [ ] **Step 1: 写失败测试**——用现有 HTTP/渲染测试模式断言：预览态渲染 HTML 同时含 `id="ac-preview-bar"`（底）与 adminbar 顶部容器标识；非预览态两者都不含。

- [ ] **Step 2: 运行确认失败**

Run: `php tests/preview_adminbar_test.php`
Expected: FAIL（adminbar 未注入）

- [ ] **Step 3: 实现**——将 `if ($preview && Preview::isActive())` 分支改为先 `$out['html'] = Preview::adminbar($site, $path)` 注入顶部、再 `Preview::banner()` 注入底部（保持 `<body>` 后插入逻辑）。

- [ ] **Step 4: 运行确认通过**

Run: `php tests/preview_adminbar_test.php`
Expected: PASS

### Task 4: 条件切换（预设/自定义，无状态 GET）

**Files:**
- Modify: `app/Preview.php`（`adminbar()` 内预设下拉 + 自定义条件表单，均 GET 跳转 `urlFor()`）

**Interfaces:**
- Consumes: `presets()`、`urlFor(array $site, string $path, array $overrides)`、现有 `/preview/{slug}/...` 路由与 `Admin::overridesFromInput()` 接受的 `o_*` 参数。
- Produces: 面板内切换条件 = 跳转带新签名的预览 URL；不新增写端点。

- [ ] **Step 1: 写失败测试**——断言 `adminbar()` 输出中每个预设项的 `href` 指向 `/preview/{slug}/...&__pv=...&__sig=...`，且当前 `path` 被保留。

- [ ] **Step 2: 运行确认失败**

Run: `php tests/preview_adminbar_test.php`
Expected: FAIL（预设 URL 缺失/错误）

- [ ] **Step 3: 实现**——预设下拉每项 `href = Preview::urlFor($site, $path, $preset['o'])`；自定义条件用 GET 表单提交到预览通道（字段名对齐 `o_*`）。

- [ ] **Step 4: 运行确认通过**

Run: `php tests/preview_adminbar_test.php`
Expected: PASS

### Task 5: post 页编辑直达

**Files:**
- Modify: `app/Preview.php`（`adminbar()` 内编辑链接逻辑）

**Interfaces:**
- Consumes: 当前 `$path`、`Entries::publicFind($siteId, $collection, $slug)`、后台编辑路由 `/admin/s/{site}/entries/{id}`。
- Produces: `path` 匹配 `/post/{slug}` 且条目存在时输出"编辑此条目"链接；否则不输出。

- [ ] **Step 1: 写失败测试**——`path='/post/foo'` 且库中存在 `foo` 条目时断言输出含 `/admin/s/{site}/entries/{id}`；`path='/'` 时断言不含编辑链接。

- [ ] **Step 2: 运行确认失败**

Run: `php tests/preview_adminbar_test.php`
Expected: FAIL（编辑链接缺失）

- [ ] **Step 3: 实现**——正则取 slug → `Entries::publicFind()` → 拼编辑 URL（`Str::h()`）；未命中不渲染链接。

- [ ] **Step 4: 运行确认通过**

Run: `php tests/preview_adminbar_test.php`
Expected: PASS

### Task 6: 安全红线复核

**Files:**
- Modify: `app/Preview.php`（`adminbar()`/`diagnose()` 输出审计）

**Interfaces:**
- Consumes: `diagnose()` 的 `ctx` 与面板输出。
- Produces: 面板/诊断不含 `is_bot`/`risk_score`/审核字段；无审核规避入口；全量转义。

- [ ] **Step 1: 写失败测试**——断言 `adminbar()` 与 `diagnose()` 输出字符串不含 `is_bot`、`risk_score`；含 `<script` 的模拟标签经转义后不出现裸 `<script>`。

- [ ] **Step 2: 运行确认失败/通过**——若现实现已合规则此步用于固化断言；若发现泄露则先修 `diagnose()`/`adminbar()` 再重跑。

Run: `php tests/preview_adminbar_test.php`
Expected: PASS（敏感字段断言通过）

- [ ] **Step 3: 实现/修正**——确保 `diagnose()` 的 `ctx` 只取 `Context::FIELDS`；面板所有插值 `Str::h()`。

### Task 7: 汇总测试与回归

**Files:**
- Modify: `tests/preview_adminbar_test.php`（完整用例集）

- [ ] **Step 1: 汇总断言**——覆盖激活条件（开关/角色/签名）、注入位置、摘要转义、预设 URL、Gate/Souls/变体分层字段、编辑链接（命中/未命中）、敏感字段不出现。

- [ ] **Step 2: 运行本测试**

Run: `php tests/preview_adminbar_test.php`
Expected: 全 PASS

- [ ] **Step 3: 回归相关测试**——运行现有 preview / banner / 变体相关测试，确认未破坏。

Run: `php tests/variant_test.php` 与 `php tests/p3_test.php`（含预览/banner 用例者）
Expected: 全 PASS

archived-with: 2026-12-05-fill-test-gaps
---

## 提交策略（Impetus 覆盖 Superpowers 默认）

本计划**不含逐任务 commit**。任务进度保留在工作区；待全部任务完成、Task 6/7 验收通过、且通过 Step 6 实现评审窗口后，按 `impetus/reference/commit-convention.md` 做一次变更级 build 提交。`issue_id` 为 null，最终是否提交/如何提交由用户在评审窗口确认。
