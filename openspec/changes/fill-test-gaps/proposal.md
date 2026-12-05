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
