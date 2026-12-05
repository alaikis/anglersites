# Impetus Design Handoff

- Change: fill-test-gaps
- Phase: design
- Mode: compact
- Context hash: c53b5aedb52196cee061277ee7652882b26a6814d1f9af9e79a6579936577487

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/fill-test-gaps/proposal.md

- Source: openspec/changes/fill-test-gaps/proposal.md
- Lines: 1-48
- SHA256: 6f6346227d1e7ffc88c287b8b3c66f3cd31c9790a3891f98eff6021a9e8e2d4b

```md
# 提案：分身分层体系条件测试面板（前台内嵌）

## 背景

anglercms 有一套"分身分层体系"：按访客条件（地区/设备/OS/语言/来源/UTM/新老访客/实验桶/时间等，见 `Context::FIELDS`）对内容做分层呈现，链路为 `Gate（站点合规门禁）→ Souls（访客人格/分身）→ 入口/块/标签/字段变体（Variants：entry/block/tag/field）`。条件命中由 `Conditions::matches()/explain()` 求值，分身与变体由 `Souls`/`Variants` 管理。

项目已有测试面板的底子：
- 后台 `Admin::previewPage`（`views/pages/preview.php`）：可设置模拟条件（`Preview::presets()`/`overrides`）、生成预览 URL、并渲染 `Preview::diagnose()` 的分层结果（souls/entry/block/tag/field 的命中状态 + 逐条件 explain，含 Gate 决策）。
- 前台 `Preview::banner()`：预览态在页面底部注入一条只读提示条（当前模拟上下文摘要），不含分层诊断。

**缺口**：这些诊断目前**只在后台**。管理员在**真实前台**预览时，看不到"当前模拟条件下整条分身链路是如何命中的"——要回后台对照，体验割裂。需要一个**前台内嵌**的条件测试面板：预览态在页内直接展开/收起地看到 Gate 决策、命中的 Souls、各类变体的命中/生效与逐条件原因，并能切换模拟条件、跳转对应编辑入口。

## 目标

1. **前台内嵌诊断面板**：预览态（owner/admin + 有效签名）在前台页面内渲染一个可展开/收起的"分身分层诊断"面板，展示当前模拟条件下的完整链路结果。
2. **诊断做全**：`Preview::diagnose()` 覆盖完整链路——Gate 决策（decision/reason/geo_mode/rating）、Souls、以及 entry/block/tag/field 各类变体的 `conditional/matched/effective/status` 与逐条件 explain。
3. **条件切换**：面板内可切换模拟条件（复用 `presets()` + 自定义 overrides），切换即以新签名重载预览（无状态 GET，`urlFor()`）。
4. **编辑直达**：post 详情页能定位到具体条目时，面板给"编辑此条目"链接（`/admin/s/{site}/entries/{id}`）。

## 非目标

- 不做面向开发者的自动化测试基建（统一 runner / 覆盖率 / 补模块单测）——不在本变更范围。
- 不重写后台测试面板 `views/pages/preview.php`（已可用，本次仅按需复用/微调）。
- 不引入前端框架/构建链：面板仍是服务端渲染 HTML 片段 + 原生 JS。
- 不展示 `is_bot`/`risk_score`/审核员等机器判定字段，不提供任何审核规避入口（沿用 `Preview`/`Context` 现有安全边界）。
- 不改数据库 schema。

## 方案要点

- 扩展 `app/Preview.php`：在现有 `banner()` 之外新增 `adminbar()`（前台内嵌面板，含顶部工具条 + 可展开诊断区）；`diagnose()` 补全 Gate 层与各变体目标（已基本具备，按需补齐）。
- 注入点：前台 `PublicSite::render()` 在 `Preview::isActive()` 时，除 `banner()` 外注入 `adminbar()`。
- 条件切换：复用 `presets()`/`urlFor()`，无状态 GET，不新增写端点。
- 编辑直达：post 路径 slug → `Entries::publicFind()` → 编辑路由。

## 影响

- **数据库**：无新表、无迁移。
- **路由**：尽量零新增端点（诊断/切换走现有 `/preview/...` 与后台路由）；如前台内嵌面板需要独立取数，最多新增 1 条受签名/角色保护的只读端点。
- **后台**：测试面板保持不变，作为后台入口。
- **前台**：仅 owner/admin 带有效签名的预览请求渲染面板；普通访客与未签名请求零影响。
- **安全**：所有输出 `Str::h()` 转义；面板不含机器判定字段与审核规避入口。

## 验收

- owner/admin 在前台预览态看到内嵌面板，可展开查看 Gate/Souls/各变体的命中与生效 + 逐条件原因；可切换模拟条件并正确重载；post 页可直达条目编辑。
- 普通访客/未签名/签名过期请求完全看不到面板。
- 面板不含 `is_bot`/`risk_score`/审核字段，无审核规避入口。
- 现有后台测试面板与前台 `banner()` 行为不回归。
```

## openspec/changes/fill-test-gaps/design.md

- Source: openspec/changes/fill-test-gaps/design.md
- Lines: 1-60
- SHA256: a701d16ee7ce6bd16b5cbd5930aec2739f08b109c83fd4ac64ff117b870edaa7

```md
# 设计：分身分层体系条件测试面板（前台内嵌）

## 总体

把现有的"后台测试面板 + 前台只读 banner"升级为**前台内嵌的分身分层条件测试面板**：管理员在前台预览时，页内直接看到当前模拟条件下 `Gate → Souls → entry/block/tag/field 变体` 的完整命中与生效，并能切换条件、直达编辑。核心扩展点在 `app/Preview.php` 与前台注入点 `PublicSite::render()`。

## 关键决策（已与用户确认）

- **诊断入口**：前台内嵌诊断面板（非跳后台）。
- **编辑链接**：仅 post 详情页能定位条目时给"编辑此条目"；首页/列表页不强行解析。
- **覆盖率/自动化测试基建**：不在本变更（已从范围移除）。

## 架构

### 1. 诊断数据：扩展 `Preview::diagnose()`

现有 `diagnose()` 已返回分层结构，需确保覆盖完整链路：

- `gate`：`decision`/`reason`/`geo_mode`/`rating`（站点合规门禁对该模拟地理的决策）——已有，按需补齐字段。
- `souls[]`：每个 Soul 的 `label`/`status`/`conditional`/`matched`/`effective`/`detail`（逐条件 explain）/`text`。
- `entry[]`/`block[]`/`tag[]`/`field[]`：各变体的同结构结果（`Variants` 按 target 归类）。
- `ctx`：当前生效的模拟上下文（访客可见维度子集）。

`detail` 用 `Conditions::explain($conds, $ctx)`（逐条件的 `field/op/want/got/hit`），`matched` 用 `Conditions::matches()`。`effective = isActive && matched`。机器判定字段（`is_bot` 等）不进 `ctx` 诊断输出。

### 2. 前台渲染：新增 `Preview::adminbar()`

- **形态**：顶部固定工具条（`position:fixed;top:0;z-index:2147483647`）+ 可展开/收起的诊断抽屉。区别于底部 `banner()`（保留"不写入统计"合规提示）。
- **工具条内容**：站点名 + "预览模式" + 当前模拟上下文摘要（地区/设备/语言/来源/UTM/桶，`Str::h()` 转义）+ 展开按钮 + 条件预设下拉 + 关键操作。
- **诊断抽屉内容**：渲染 `diagnose()` 结果——Gate 决策一行；Souls 列表；entry/block/tag/field 分组列表；每项显示命中徽标（无条件生效/命中/未命中/停用）+ 条件文本 + 未命中原因（`field op want（实际 got）`）。
- **条件切换**：预设下拉（`presets()`）与自定义条件，切换即跳转 `urlFor($site, $path, $overrides)` 生成的带新 HMAC 签名的预览 URL（无状态 GET，复用现有 `/preview/{slug}/...` 通道，不新增写端点）。
- **编辑直达**：当前 `path` 匹配 `/post/{slug}` 时，用 `Entries::publicFind()` 定位条目，给 `编辑此条目` → `/admin/s/{site}/entries/{id}`；定位不到则不显示。
- **注入**：与 `banner()` 一致，`<body ...>` 后插入；原生 JS 处理展开/收起与下拉跳转，无构建链。

### 3. 注入点：`PublicSite::render()`

现有：`if ($preview && Preview::isActive()) { $out['html'] = Preview::banner(...); }`。改为同时注入 `adminbar()`（顶部）与 `banner()`（底部），二者职责不重叠：adminbar 承载操作与诊断，banner 仅合规提示。

### 4. 触发与安全边界（继承）

- 仅 `Preview::enabled()` + owner/admin（`Access::roleOf` ∈ `owner`/`admin`）+ 有效 HMAC 签名（`__pv`/`__sig`，TTL 1800s）时激活；激活入口为后台同源 `/preview/{slug}/...`。
- 普通访客/未签名/签名过期：完全不注入面板，行为与现状一致。
- 面板只出现访客可见维度；不含 `is_bot`/`risk_score`/审核员判定；无审核规避入口。
- 所有插值 `Str::h()`；富 HTML 走 `Render::sanitizeHtml()`。

## 数据流

预览请求 → `Preview::attach()` 校验签名 → 写 `Context` 模拟上下文 → `PublicSite::build()` 正常渲染 → 渲染后 `Preview::adminbar()`（用当前 `$site`/`$path`/`overrides()` 现算 `diagnose()`）注入顶部面板 + `banner()` 注入底部 → owner/admin 看到可操作诊断面板；非授权请求全程不注入。

## 权衡

- **无状态 GET 优先**：条件切换/诊断全走带签名 GET，零新增写端点、零 CSRF 写面；代价是"记住上次条件"这类便利需额外状态，本次不做。
- **前台现算 diagnose()**：面板在渲染时现算诊断，保证与页面实际上下文一致；诊断是只读复算，不写库不计数，开销可控。
- **不重写后台面板**：后台 `preview.php` 已可用，作为后台入口保留；本次只做前台内嵌，避免重复建设。

## 测试策略

- 新增 `tests/preview_adminbar_test.php`：覆盖激活条件（开关/角色/签名）、面板 HTML 注入位置、上下文摘要转义、预设 URL、Gate/Souls/变体分层字段、编辑链接（post 命中/未命中）、敏感字段（`is_bot`/`risk_score`）不出现。
- 复用现有 `tests/preview` 相关测试模式（临时 SQLite 副本 + `ok()` 断言）。
- 回归：现有后台 preview 面板与前台 `banner()` 测试不破坏。
```

## openspec/changes/fill-test-gaps/tasks.md

- Source: openspec/changes/fill-test-gaps/tasks.md
- Lines: 1-54
- SHA256: 979928647b778846bbee252db73902bc068ccb407612c515be88246bbdac0217

```md
# 任务：分身分层体系条件测试面板（前台内嵌）

> 目标：管理员在前台预览时，页内直接看到 `Gate → Souls → entry/block/tag/field` 在模拟条件下的命中与生效，并可切换条件、直达编辑。每个任务验收后勾选并补证据。

## 1. 诊断数据层

- [ ] **1.1 补全 `Preview::diagnose()` 覆盖完整链路**
  - 确认/补齐 `gate`（decision/reason/geo_mode/rating）、`souls[]`、`entry[]/block[]/tag[]/field[]` 的 `label/status/conditional/matched/effective/detail/text`。
  - `detail` 走 `Conditions::explain()`，`matched` 走 `Conditions::matches()`，`effective = isActive && matched`。
  - 确认 `ctx` 只含访客可见维度，排除 `is_bot` 等机器判定字段。
  - 验收：对一个含 Souls + 各类变体的站点，诊断输出覆盖全链路且字段正确。

## 2. 前台内嵌面板

- [ ] **2.1 `Preview::adminbar()` 工具条骨架**
  - 顶部固定条（`position:fixed;top:0`，高 z-index），`<body>` 后注入。
  - 仅 `enabled()` + owner/admin + 有效签名（`attach()` 已激活）时渲染。
  - 内容：站点名 + "预览模式" + 模拟上下文摘要（`Str::h()` 转义）+ 展开/收起按钮。
  - 验收：预览态 owner/admin 看到顶部工具条；未授权请求无输出。

- [ ] **2.2 诊断抽屉渲染**
  - 展开区渲染 `diagnose()`：Gate 决策一行；Souls 列表；entry/block/tag/field 分组。
  - 每项：命中徽标（无条件生效/命中/未命中/停用）+ 条件文本 + 未命中原因（`field op want（实际 got）`）。
  - 原生 JS 展开/收起，无构建链。
  - 验收：各分层命中状态与原因正确展示，转义无误。

- [ ] **2.3 条件切换**
  - 预设下拉（复用 `presets()`）+ 自定义条件，切换跳转 `urlFor($site, $path, $overrides)` 生成的带新签名预览 URL（无状态 GET，复用 `/preview/{slug}/...`）。
  - 验收：切换预设/条件后页面按新上下文渲染，面板摘要同步更新。

- [ ] **2.4 编辑直达**
  - `path` 匹配 `/post/{slug}` 时用 `Entries::publicFind()` 定位条目，给"编辑此条目" → `/admin/s/{site}/entries/{id}`；定位不到不显示。
  - 验收：post 页显示编辑链接且指向正确条目；首页/列表页不显示。

- [ ] **2.5 注入点接线 `PublicSite::render()`**
  - `Preview::isActive()` 时同时注入 `adminbar()`（顶）与 `banner()`（底），职责不重叠。
  - 验收：预览页同时有顶部诊断面板与底部合规提示条，互不遮挡。

## 3. 安全红线

- [ ] **3.1 安全复核**
  - 面板不含 `is_bot`/`risk_score`/审核员判定字段；无审核规避入口。
  - 所有插值 `Str::h()`；富 HTML 走 `Render::sanitizeHtml()`。
  - 验收：代码走查 + 测试断言敏感字段不出现。

## 4. 测试与回归

- [ ] **4.1 新增 `tests/preview_adminbar_test.php`**
  - 覆盖激活条件（开关/角色/签名）、注入位置、上下文摘要转义、预设 URL、Gate/Souls/变体分层字段、编辑链接（命中/未命中）、敏感字段不出现。
  - 验收：测试通过。

- [ ] **4.2 回归**
  - 现有后台 preview 面板与前台 `banner()` 相关测试不破坏。
  - 验收：相关测试全绿。
```

## openspec/changes/fill-test-gaps/specs/soul-test-panel/spec.md

- Source: openspec/changes/fill-test-gaps/specs/soul-test-panel/spec.md
- Lines: 1-87
- SHA256: 8dd443786cc35d636a53eb919367d2ada56a5c08f14b5affcd9553cbb9f5cfd8

[TRUNCATED]

```md
# soul-test-panel delta spec

## ADDED Requirements

### Requirement: 前台条件测试面板的激活边界
系统 SHALL 仅在站点 `preview_enabled` 开启、当前用户角色为 `owner` 或 `admin`、且预览请求携带有效 HMAC 签名（`__pv`/`__sig`，TTL 内）时，在前台渲染条件测试面板；普通访客、未签名或签名过期请求 MUST 完全不渲染面板，行为与无面板时一致。

#### Scenario: 授权管理员带有效签名访问预览

- **WHEN** owner/admin 通过后台同源 `/preview/{slug}/...` 通道携带有效签名的预览请求访问前台
- **THEN** 页面渲染前台条件测试面板

#### Scenario: 普通访客访问真实前台

- **WHEN** 未携带预览签名的普通访客请求同一前台页面
- **THEN** 页面不渲染条件测试面板，渲染结果与无面板时完全一致

#### Scenario: 签名过期或被篡改

- **WHEN** 预览请求的 `__pv`/`__sig` 超过 TTL 或签名校验失败
- **THEN** 面板不渲染，且不改变页面任何线上判定

### Requirement: 前台内嵌面板注入位置与形态
系统 SHALL 在前台渲染管线 `PublicSite::render()` 中、当 `Preview::isActive()` 为真时，向页面 `<body>` 后注入一个顶部固定工具条（`Preview::adminbar()`）与底部合规提示条（`Preview::banner()`）；顶部面板 SHALL 默认收起诊断抽屉，仅显示站点名、"预览模式"标识与当前模拟上下文摘要。

#### Scenario: 预览态页面同时具备顶部面板与底部提示条

- **WHEN** 授权预览请求渲染前台页面
- **THEN** 页面顶部出现固定工具条，底部出现"不写入统计"合规提示条
- **AND** 顶部面板默认收起诊断抽屉

#### Scenario: 顶部面板展示当前模拟上下文摘要

- **WHEN** 模拟条件包含地区、设备、语言、来源、UTM、实验桶
- **THEN** 顶部面板展示这些维度的摘要文本，且全部经 HTML 转义

### Requirement: 分身分层链路的完整诊断
系统 SHALL 在面板诊断区展示当前模拟条件下完整分层链路的求值结果：站点合规门禁 `Gate` 决策（decision/reason/geo_mode/rating）、`Souls` 列表、以及 `entry`/`block`/`tag`/`field` 各类变体；每个分身与变体 MUST 标注 `conditional`（是否有条件）、`matched`（条件是否命中）、`effective`（是否无条件或命中且启用）、`status`，并提供逐条件原因（`field op want（实际 got）`）。

#### Scenario: 查看命中的分身与变体

- **WHEN** 站点配置了命中当前模拟条件的 Souls 与 entry/block/tag/field 变体
- **THEN** 诊断区按 Gate、Souls、各类变体分组展示，命中的项标注为命中/生效

#### Scenario: 查看未命中的变体原因

- **WHEN** 某变体的条件未命中当前模拟上下文
- **THEN** 该项标注为未命中，并展示未命中的具体条件（字段、操作、期望值与实际值）

### Requirement: 模拟条件的无状态切换
系统 SHALL 允许在面板内通过预设（`Preview::presets()`）与自定义条件切换模拟上下文，切换 SHALL 以携带新 HMAC 签名的无状态 GET 请求跳转到 `Preview::urlFor()` 生成的预览 URL，复用现有 `/preview/{slug}/...` 通道，不新增写端点。

#### Scenario: 切换预设条件

- **WHEN** 管理员在面板中选择一个预设（如 iPhone Safari、北京·中国）
- **THEN** 页面跳转到按新模拟条件生成的预览 URL，页面内容与面板摘要按新上下文更新

#### Scenario: 条件切换不产生写操作

- **WHEN** 管理员切换模拟条件
- **THEN** 系统不新增写端点调用，不写入访问统计与 A/B 真实桶

### Requirement: post 页面的条目编辑直达
系统 SHALL 在预览路径匹配 `/post/{slug}` 且能通过 `Entries::publicFind()` 定位到具体条目时，在面板中提供"编辑此条目"链接，指向 `/admin/s/{site}/entries/{id}`；无法定位条目的路径 MUST 不显示该链接。

#### Scenario: post 详情页提供编辑链接

- **WHEN** 预览路径为 `/post/{slug}` 且对应条目存在
- **THEN** 面板提供"编辑此条目"链接，指向该条目的后台编辑页

#### Scenario: 首页或列表页不提供编辑链接

- **WHEN** 预览路径为首页或归档列表页，无法定位单一编辑条目
- **THEN** 面板不显示"编辑此条目"链接

### Requirement: 面板的安全红线
系统 SHALL 确保面板只展示访客可见维度，MUST NOT 展示 `is_bot`、`risk_score`、审核员判定等机器判定字段，MUST NOT 提供任何审核规避入口；所有插值输出 MUST 经 `Str::h()` 转义，富 HTML MUST 经 `Render::sanitizeHtml()` 净化。

#### Scenario: 面板不泄露机器判定字段

```

Full source: openspec/changes/fill-test-gaps/specs/soul-test-panel/spec.md

