# 任务：分身分层体系条件测试面板（前台内嵌）

> 目标：管理员在前台预览时，页内直接看到 `Gate → Souls → entry/block/tag/field` 在模拟条件下的命中与生效，并可切换条件、直达编辑。每个任务验收后勾选并补证据。

## 1. 诊断数据层

- [x] **1.1 补全 `Preview::diagnose()` 覆盖完整链路**
  - 确认/补齐 `gate`（decision/reason/geo_mode/rating）、`souls[]`、`entry[]/block[]/tag[]/field[]` 的 `label/status/conditional/matched/effective/detail/text`。
  - `detail` 走 `Conditions::explain()`，`matched` 走 `Conditions::matches()`，`effective = isActive && matched`。
  - 确认 `ctx` 只含访客可见维度，排除 `is_bot` 等机器判定字段。
  - 验收：对一个含 Souls + 各类变体的站点，诊断输出覆盖全链路且字段正确。

## 2. 前台内嵌面板

- [x] **2.1 `Preview::adminbar()` 工具条骨架**
  - 顶部固定条（`position:fixed;top:0`，高 z-index），`<body>` 后注入。
  - 仅 `enabled()` + owner/admin + 有效签名（`attach()` 已激活）时渲染。
  - 内容：站点名 + "预览模式" + 模拟上下文摘要（`Str::h()` 转义）+ 展开/收起按钮。
  - 验收：预览态 owner/admin 看到顶部工具条；未授权请求无输出。

- [x] **2.2 诊断抽屉渲染**
  - 展开区渲染 `diagnose()`：Gate 决策一行；Souls 列表；entry/block/tag/field 分组。
  - 每项：命中徽标（无条件生效/命中/未命中/停用）+ 条件文本 + 未命中原因（`field op want（实际 got）`）。
  - 原生 JS 展开/收起，无构建链。
  - 验收：各分层命中状态与原因正确展示，转义无误。

- [x] **2.3 条件切换**
  - 预设下拉（复用 `presets()`）+ 自定义条件，切换跳转 `urlFor($site, $path, $overrides)` 生成的带新签名预览 URL（无状态 GET，复用 `/preview/{slug}/...`）。
  - 验收：切换预设/条件后页面按新上下文渲染，面板摘要同步更新。

- [x] **2.4 编辑直达**
  - `path` 匹配 `/post/{slug}` 时用 `Entries::publicFind()` 定位条目，给"编辑此条目" → `/admin/s/{site}/entries/{id}`；定位不到不显示。
  - 验收：post 页显示编辑链接且指向正确条目；首页/列表页不显示。

- [x] **2.5 注入点接线 `PublicSite::render()`**
  - `Preview::isActive()` 时同时注入 `adminbar()`（顶）与 `banner()`（底），职责不重叠。
  - 验收：预览页同时有顶部诊断面板与底部合规提示条，互不遮挡。

## 3. 安全红线

- [x] **3.1 安全复核**
  - 面板不含 `is_bot`/`risk_score`/审核员判定字段；无审核规避入口。
  - 所有插值 `Str::h()`；富 HTML 走 `Render::sanitizeHtml()`。
  - 验收：代码走查 + 测试断言敏感字段不出现。

## 4. 测试与回归

- [x] **4.1 新增 `tests/preview_adminbar_test.php`**
  - 覆盖激活条件（开关/角色/签名）、注入位置、上下文摘要转义、预设 URL、Gate/Souls/变体分层字段、编辑链接（命中/未命中）、敏感字段不出现。
  - 验收：测试通过。

- [x] **4.2 回归**
  - 现有后台 preview 面板与前台 `banner()` 相关测试不破坏。
  - 验收：相关测试全绿。

