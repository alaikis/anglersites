# 条目 HTML 元素化编辑（命名槽位）Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: 使用 superpowers:executing-plans 逐 task 实现。步骤用 `- [ ]` 勾选。
> 本计划由主会话直接执行（用户已批准设计稿并说"直接开工"），不走 subagent。

**Goal:** 让条目 `body`（原始 HTML）里的可编辑元素被自动提取成命名槽位字段，用户改字段 → 系统按 `data-as-slot` 锚点精准写回，傻瓜式改文案/链接/图片，其余 HTML 原样保留。

**Architecture:** 纯字符串/正则核心 `app/HtmlSlots.php`（extract 注入幂等锚点、apply 按锚点局部替换叶子/`<a>`/`<img>`）；后台 `Admin` 两个端点 + `?basic=1` 的"元素化编辑"Tab（视图 partial + `public/assets/slots.js`）；`Mcp` 两工具复用同一核心。`body` 为唯一事实源，槽位纯派生、不入库（`Entries::update` 会丢未声明字段，故不存 `_slots`）。

**Tech Stack:** PHP 8.4（`declare(strict_types=1)`），无 DOM 扩展；既有 `HtmlAssets::parseAttrs`（提为 public 复用）、`Render::sanitizeHtml`（输出侧剥锚点）、`Entries::update`（`_rev` CAS）。

**Spec:** `docs/superpowers/specs/2026-12-18-html-slot-editor-design.md`

## Global Constraints
- 纯字符串/正则，不依赖 DOM/libxml；PHP 仅 `extension_loaded('zip')`。
- 写回**只**替换叶子文本 / `<a>` 的 href / `<img>` 的 src·alt / `title`，**不改标签结构**，不深度遍历嵌套元素（首版跳过含嵌套的候选）。
- 锚点属性名固定 `data-as-slot`（避开 Elementor 的 `data-el-*`）；注入幂等（已有同名则复用，不重复加；被 sanitizer 剥过则按规则重注入）。
- 路由须插在 `public/index.php:196`（`GET/POST /admin/s/{site}/entries/{id}`）**之前**（路由表按注册顺序首匹配）。
- MCP 工具在 `Mcp::definitions()` 定义 + `callTool` switch 分发；未知→404 `TOOL_NOT_FOUND`、未实现→501。
- `HtmlSlots.php` 需在 `public/index.php` 顶部 `require_once`（与 `HtmlAssets` 相邻）。
- 复用 `HtmlAssets::parseAttrs`（把它从 `private` 提为 `public`，不复制正则）。
- 无 schema 变更；`body` 已声明为 `portableText`（`portable()` 对字符串原样保留 → 存 HTML 安全）。
- 保存走 `Entries::update`（写 `draft_json`，`_rev` CAS）；发布才同步 `data_json`。
- 遵循发布纪律：单一发布链，push main 触发 Jenkins，不并行手动 dispatch Actions。
- 测试命令：`php tests/html_slots_test.php`（CLI 纯断言，风格同 `element_presets_html_test.php`）；全量 `bash scripts/verify.sh`（须 PASS 156 / FAIL 0）。

## Review Focus
1. **嵌套元素误伤**：apply 遇到含子标签的候选（如 `<p><a>..</a></p>`）必须**跳过**而非 depth-walk 乱改 → 测试：嵌套候选不出现在 slots 列表。
2. **锚点被 sanitizer 剥掉后 apply**：对"已剥离 `data-as-slot`"的 HTML apply 也能重注入并定位 → 测试：剥锚点后 apply 仍改中目标。
3. **写回不误伤其余字节**：只改目标槽位，其它标签/顺序/空白不变 → 测试：apply 前后 diff 仅目标槽位。
4. **缺失 key 不瞎改**：apply 传入定位不到的 key 时记入 `missing`、不写盘 → 测试：missing 正确且 html 不变。
5. **`<a>`/`<img>` 属性写回**：link 改 href 同时改文字；image 改 src/alt；值经 `Str::h` 防注入 → 测试：href/src 含 `"` 不破坏标签。

---

### Task 1: `HtmlSlots.php` 核心（extract / apply / 复用 parseAttrs）

**Files:**
- Create: `app/HtmlSlots.php`
- Modify: `app/HtmlAssets.php:242`（`parseAttrs` 由 `private` 改 `public`）
- Modify: `public/index.php:45`（`require_once HtmlSlots.php`，在 `HtmlAssets` 行后）
- Test: `tests/html_slots_test.php`

**Interfaces:**
- Produces（供 Task 2/3 用）：
  - `HtmlSlots::extract(string $html): array` → `{ slots: [{key,label,selector,kind,value,attrs?}], html_anchored: string }`，`kind ∈ {text,link,image}`；`link` 的 `value` 为文字、`attrs=['href']`；`image` 的 `value` 为 src、`attrs=['src','alt']`；`text` 的 `value` 为元素内文本。
  - `HtmlSlots::apply(string $html, array $values, array $rules = self::defaultRules()): array` → `{ html, changed: int, missing: string[] }`。
  - `HtmlSlots::defaultRules(): array` → 规则集（h5l-hero 组 + 通用叶子兜底）。
- Consumes: `HtmlAssets::parseAttrs(string): array`（Task 1 先提为 public）。

- [ ] **Step 1: 写失败测试 `tests/html_slots_test.php`**
  - `require_once` 载入 `HtmlSlots.php`（参照 `element_presets_html_test.php` 的加载方式，`require` 各依赖后 `require` 本类）。
  - 用**真实 hero-fb HTML**（写进测试文件的常量，即 `C:\...\Temp\kilo\hero_fb_body.txt` 的内容，含 `.h5l-title/.h5l-eyebrow/.h5l-lead/.h5l-btn-primary/.h5l-btn-line/.h5l-social-text` 与 3×`.h5l-card` 的 `.h5l-tag/.h5l-card-name/.h5l-card-price`）。
  - 断言：
    1. `extract` 命中 key：`title,eyebrow,lead,btn1,btn2,social,card1_name,card1_price,card1_tag,card2_*,card3_*`（数量 ≥ 15）。
    2. `title` 的 `value` === `"Your next favourite piece is one tap away."`。
    3. `btn1` 的 `kind==='link'`、`attrs` 含 `href`。
    4. `html_anchored` 含 `data-as-slot="title"` 且 `data-as-slot="lead"`。
    5. **嵌套跳过**：造一段 `<p><a href="/x">t</a></p>` 作候选，`extract` 的 slots **不含**该 `<p>` 的 key（叶子规则下）。
    6. `apply` 改 `title` 为 `NEW TITLE` → `changed===1`，结果含 `NEW TITLE`，且**不含**其它标签被删（`h5l-lead` 仍原样在）。
    7. `apply` 改 `btn1`（`['text'=>'新','href'=>'/new']`）→ 结果 `<a class="h5l-btn h5l-btn-primary" data-as-slot="btn1" href="/new">新</a>`。
    8. `apply` 传入不存在的 key `nope` → `missing===['nope']`，`html` 不变。
    9. **幂等**：`apply(apply(html,{'title':'A'}),{'title':'B'})` → 最终含 `B`，且全文 `data-as-slot="title"` 只出现 1 次。
    10. **剥锚后仍可 apply**：对 `str_replace(' data-as-slot="title"','',$html_anchored)` 再 `apply({'title':'Z'})` → 含 `Z`（重注入）。
    11. **注入安全**：`apply(html_anchored, ['title'=>'<script>x</script>'])` → 结果**不含** `<script>`（文本经 `Str::h` 转义）。
- [ ] **Step 2: 运行确认失败**
  - `php tests/html_slots_test.php` 期望 FAIL（`Class "HtmlSlots" not found`）。
- [ ] **Step 3: 把 `HtmlAssets::parseAttrs` 提为 `public`**
  - `app/HtmlAssets.php:242` `private static function parseAttrs` → `public static function parseAttrs`（body 不变）。
- [ ] **Step 4: 实现 `app/HtmlSlots.php`**
  - `defaultRules()`：h5l-hero 命中（`.h5l-hero` 存在）时启用整组选择器；否则通用兜底（首个叶子 `<h1>/<h2>` → `title`，叶子 `<p>` 前若干 → `lead_N`，叶子 `<a>` → `link_N`（text+href），叶子 `<img>` → `img_N`（src+alt）。
  - `extract`：对每个规则用**叶子定位**——`<tag( class|...)=...>` 里含目标 class 的开标签，且该开标签到其闭标签之间**不含子元素**（用 `parseAttrs` 拿 attrs + 取开标签内文本作 value）。命中即把 `data-as-slot="key"` 注入开标签（幂等：开标签已含 `data-as-slot` 则沿用其值，不重复注入）。
  - `apply`：先 `extract` 得到锚点映射；对每个 `key` 找开标签 `data-as-slot="key"`，`text` 类替换开闭标签间文本（`Str::h` 转义），`link` 改开标签 `href` 与文字，`image` 改 `src`/`alt`；定位不到的 key 进 `missing`。绝不全页盲替。
  - 文本转义用 `Str::h`（`app/Support.php` 已有）；不引入新依赖。
- [ ] **Step 5: 运行确认通过**
  - `php tests/html_slots_test.php` 期望 PASS（全部 11 项 ok）。
- [ ] **Step 6: 提交**
  ```
  git add app/HtmlSlots.php app/HtmlAssets.php public/index.php tests/html_slots_test.php
  git commit -m "feat(slots): HtmlSlots 命名槽位提取/写回核心（data-as-slot 幂等锚点）"
  ```

### Task 2: 后台两个端点 + `?basic=1` 元素化编辑 Tab

**Files:**
- Modify: `app/Controllers/Admin.php`（新增 `entrySlots` GET / `entrySlotsSave` POST，放在 `entryBlocksSave` 附近）
- Modify: `public/index.php:196` 前插入两条 slots 路由
- Create: `views/partial/slot_editor.php`
- Modify: `views/pages/entry_edit.php`（`?basic=1` 页内引入 slot_editor Tab）
- Create: `public/assets/slots.js`
- Test: `tests/html_slots_admin_test.php`（HTTP 级，参照 `elementor_editor_test.php` 起内置服务器打 `/admin/s/{site}/entries/{id}/slots`）

**Interfaces:**
- Consumes: `HtmlSlots::extract/apply`（Task 1）、`Entries::get/update`、`Req/Res/Views/Auth`。
- Produces:
  - `Admin::entrySlots` → JSON `{ slots, html_anchored, rev }`。
  - `Admin::entrySlotsSave`（JSON，body `{html_anchored, values:{key:val}, _rev}`）→ `HtmlSlots::apply` 得新 HTML → `Entries::update($sid,$col,$id,['body'=>$newHtml],$_rev)` → `{ rev, changed, missing }`；`_rev` 冲突返回 409 `REV_CONFLICT`。

- [ ] **Step 1: 写失败测试 `tests/html_slots_admin_test.php`**
  - 起 `php -S` 内置服务器（参照 `elementor_editor_test.php`），带 CSRF，GET `/admin/s/{site}/entries/{id}/slots` 断言 `slots[]` 与 `html_anchored` 含 `data-as-slot`；POST `entrySlotsSave` 改一个 title，断言 200 且 `rev` 递增、`missing==[]`；再 GET 条目 `?basic=1` 断言 body 里已含新 title。
- [ ] **Step 2: 运行确认失败**（端点 404）。
- [ ] **Step 3: 加路由**（`public/index.php`，`196` 行 `GET /entries/{id}` **之前**）：
  ```
  $r->get('/admin/s/{site}/entries/{id}/slots', [Admin::class, 'entrySlots']);
  $r->post('/admin/s/{site}/entries/{id}/slots', [Admin::class, 'entrySlotsSave']);
  ```
- [ ] **Step 4: 实现 `Admin::entrySlots` / `entrySlotsSave`**（参照 `entryBlocksSave` 的 JSON/CAS 骨架 + `elementorHtml` 的 `expectsJson`/`jsonOk`）。body 取 `$entry['draft']['body'] ?? $entry['data']['body']`。
- [ ] **Step 5: 视图 + JS**：`slot_editor.php` 渲染 slots 为下拉/文本/链接表单；`slots.js` 拉取 `GET /slots` → 渲染字段 → 改值 → 预览高亮 `data-as-slot` → 保存 `POST /slots`。`entry_edit.php` 的 basic 页加"元素化编辑"Tab 引 `slot_editor.php` + `slots.js`。
- [ ] **Step 6: 运行确认通过**（`tests/html_slots_admin_test.php` PASS）。
- [ ] **Step 7: 提交**
  ```
  git add app/Controllers/Admin.php public/index.php views/partial/slot_editor.php views/pages/entry_edit.php public/assets/slots.js tests/html_slots_admin_test.php
  git commit -m "feat(slots): 后台元素化编辑端点 + ?basic=1 Tab（GET/POST /entries/{id}/slots）"
  ```

### Task 3: MCP 工具 `entry_slots_extract` / `entry_slots_apply`

**Files:**
- Modify: `app/Controllers/Mcp.php`（`definitions()` 两条 entries 簇内 + `callTool` switch 两 case）

**Interfaces:**
- Produces（MCP）：
  - `entry_slots_extract {site, entry}` → `{ slots, html_anchored }`。
  - `entry_slots_apply {site, entry, values:{key:val}, rev?}` → `{ changed, missing, rev }`（走 `HtmlSlots::apply` + `Entries::update`，`_rev` 可选防冲突）。
- Consumes: Task 1 核心 + `Entries`。

- [ ] **Step 1: 写失败测试**（在 `tests/html_slots_admin_test.php` 或新 `tests/mcp_slots_test.php`）：MCP JSON-RPC `tools/call entry_slots_extract` 断言 slots；`entry_slots_apply` 改 title 断言 `changed`、`missing==[]`、`rev` 递增。
- [ ] **Step 2: 运行确认失败**（`TOOL_NOT_FOUND` / `unknown tool`）。
- [ ] **Step 3: 加工具定义**（`Mcp::definitions()` entries 簇 `:540-584` 内，字段描述用中文，参照 `entry_update` 的 `rev` 说明）。
- [ ] **Step 4: 加 dispatch**（`callTool` 的 `entry_*` switch 簇 `:1111-1135`）：两 case 复用 Task 2 的保存逻辑（可抽 `Admin` 私有或 `Mcp` 内联，统一走 `HtmlSlots::apply`+`Entries::update`，rev 冲突返回 409 `REV_CONFLICT`）。
- [ ] **Step 5: 运行确认通过**。
- [ ] **Step 6: 提交**
  ```
  git add app/Controllers/Mcp.php tests/mcp_slots_test.php
  git commit -m "feat(slots): MCP entry_slots_extract / entry_slots_apply 工具"
  ```

### Task 4: 全量验证 + 发布 + 部署

- [ ] **Step 1: 全量验证**
  - `bash scripts/verify.sh 8113`（从 `E:\workspace\angaler-sites`）→ 须 `PASS: 156+  FAIL: 0  VERIFY PASSED`（含新增 3 个测试文件）。
  - `php -l` 全部改动 PHP 文件 + `node --check public/assets/slots.js`（若有）。
- [ ] **Step 2: bump 小版本 + 提交推送**
  - `VERSION` 1.1.149 → **1.1.150**；`git add -A`（仅本 feature 文件）→ commit `feat(slots): 条目 HTML 元素化编辑（命名槽位提取/写回 + 后台Tab + MCP）` → `git push origin main`。
  - 单一发布链：push 触发 Jenkins/GH Actions，**不**并行手动 dispatch。
- [ ] **Step 3: 等 release 就绪后部署 vintedl.live**
  - 待 `anglersites-1.1.150.zip` 发布后，用 `python C:\...\kilo\deploy_opt.py <zip_url> <sha_url> <expected_sha>`（备份→PHP 解包只覆盖运行目录→chown→migrate→重启→校验 `/app/VERSION=1.1.150`）。
- [ ] **Step 4: 线上校验**
  - `podman exec anglersites cat /app/VERSION` == 1.1.150；`/admin/s/rerwesoerfe33/entries/hhJidvnVhbmstWjsFRbmE7?basic=1` 出现"元素化编辑"Tab；MCP `entry_slots_extract` 对该条目返回 slots；改一个 title 后前台 `/post/hero-fb`（或对应 slug）显示新文案。
  - 记录部署前已有备份 `/angler/rerwesoerfe33-backup.tar.gz` 可回滚。

## Self-Review
- **Spec 覆盖**：决策 1（幂等锚点）→Task1 `data-as-slot`；决策 2（通用+默认规则）→`defaultRules()`；决策 3（MCP）→Task3；阻断项（不存 `_slots`）→Task2 保存只写 `body`；叶子限制→Task1 跳过嵌套；sanitizer 剥锚点→Task1 step9/10 测试。无缺口。
- **类型一致**：`extract` 返回 `slots[].key/label/selector/kind/value/attrs?`、`apply` 返回 `{html,changed,missing}`，Task2/3 全程沿用，无漂移。
- **步骤单一动作**：每个 step 一个可检查动作；无"处理边界情况"式空话。
- **Review Focus 落点**：5 条分别落在 Task1（嵌套跳过/剥锚后 apply/不误伤/missing/注入安全）与 Task2/Task4（HTTP+线上）。
- **比例**：计划略长于 spec（因要写清 11 项断言与路由插入位置），但代码体用签名+测试钉死，未整段誊写实现。
