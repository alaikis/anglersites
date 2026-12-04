---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_bbefe105ef5d11f1a20652540072b1e8
    ReservedCode1: MFYqqmSbVxAOJ32F3LazaD6V58Oxt68qagx7A5uqB/E/YuI6gcAhsFmkiG72aw2yCLXY9iFCvVeR0PIpx9eEqY2oP/avP1CYLZk4TwhavS7iVdrWemVT/OZa5yL+FiIjV9stwjg4EZbvq3UF4DPKyVmt5rKb2OYB/L6tdaBy7DGDjk+Gzfd4+PbXnyE=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_bbefe105ef5d11f1a20652540072b1e8
    ReservedCode2: MFYqqmSbVxAOJ32F3LazaD6V58Oxt68qagx7A5uqB/E/YuI6gcAhsFmkiG72aw2yCLXY9iFCvVeR0PIpx9eEqY2oP/avP1CYLZk4TwhavS7iVdrWemVT/OZa5yL+FiIjV9stwjg4EZbvq3UF4DPKyVmt5rKb2OYB/L6tdaBy7DGDjk+Gzfd4+PbXnyE=
---

# 任务：可配置 PHP Agent 内核（内容生成 / 页面美化）+ 小白化

> 状态：P0 / P1 / P2 / P3 已实施并通过测试（2026-12-04）。
> 实现落点与清单略有差异：内核集中在单文件 `app/Ai.php`（内含 AiCrypto / AiHttp / AiProviders / AiAgents / AiTools / AiRuns / AiClient / Ai 八个类），未拆多文件目录，行为与任务描述一致。

## 阶段 P0：内核与第一个 agent（已完成）

- [x] 1.1 `migrations/014_ai_agents.sql`：`ai_providers` / `ai_agents` / `ai_runs` / `ai_steps`
- [x] 1.2 `AiHttp`（`app/Ai.php`）：OpenAI 兼容 `/chat/completions`，支持 base_url / model / key / timeout，失败分类（超时、限流、鉴权、内容拒答）
- [x] 1.3 `AiAgents` + `Ai::extractJson()`：从 `ai_agents` 装角色配置，拼 messages，JSON 输出容错截取
- [x] 1.4 `AiRuns`：run 生命周期 + steps 落表，失败可在运行记录页回看与重放
- [x] 1.5 `AiTools`：工具注册表（site_context / entry_context / fetch_url 等）+ 参数校验 + 只读/写标记；沿用 `Conditions::MACHINE_FIELDS` 拒绝机器判定字段
- [x] 1.6 后台「AI 助手」页：Provider 表单（Key 只回显尾 4 位）、Agent 表单、总开关（默认关，未配模型不允许打开）
- [x] 1.7 `writer` 打通：块编辑页「用 AI 写初稿」→ 块 JSON → `Blocks::normalizeDocument()` → 存草稿，不自动发布
- [x] 1.8 `tests/ai_test.php`：43 项通过（Provider 假通道、JSON 容错、工具白名单、机器字段拒绝、加密不自明文落库）

## 阶段 P1：深度编辑与页面美化（已完成）

- [x] 2.1 块动作菜单：润色 / 扩写 / 精简 / 翻译 / 换语气（生成建议存 ai_runs，人点采纳才写块）
- [x] 2.2 大纲生成：主题 + 可选大纲 → 逐节生成块
- [x] 2.3 `styler`：只输出 `Templates::SLOTS` token 值 + `[[tag:]]` 骨架，骨架过 `Render::sanitizeHtml($body, true)`，不写 CSS 文件、不落 `<script>`
- [x] 2.4 参考资料：`ref_urls` 最多抓 3 个页面进工具上下文；正文段落末尾标「（来源：域名）」，原文摘录用 `quote` 组件独立成块，`cite` 放署名、`cite_url` 放抓取时的真实链接（`fetch_url` 返回 `domain` 与 `url`，提示词禁止模型自拼链接，`Ai::guardCitations()` 只放行本次资料里出现过的域名，其余剥链接留引文）；`quote` 块渲染为带 `rel="noopener nofollow"` 的外链出处。离线端到端（mock Provider + 真实抓取）17/17 通过
- [x] 2.5 总开关关闭时：块编辑页 / 模板页 AI 面板显示「未开启」且不渲染表单，后端 `Ai::ready()` 直接拒绝

## 阶段 P2：文档解析与多模态（已完成）

- [x] 3.1 媒体上传即解析：txt / md / csv / json / html 直读，docx 走 ZipArchive 抽 `word/document.xml`，pdf 抽文本层，图片走视觉模型，产出素材卡（摘要 + 要点 + 原文）
- [x] 3.2 生成时可引用素材卡：块编辑页勾选素材，正文注入 `materials`
- [x] 3.3 长文 → PPT / 文档大纲：`Ai::outline()` 生成 8-14 页大纲，导出文件落 `ai/exports`，运行记录页下载

## 阶段 P3：小白化收尾（已完成）

- [x] 4.1 四步开通向导：建站 → 选皮肤 → 建第一条内容 → 绑域名。落在 `/admin/s/{site}/setup`，`Admin::setupState()` 算完成度，侧栏「开通向导」入口 + 仪表盘顶部「开通进度 x/4 + 下一步」提示
- [x] 4.2 每个后台页面顶部一句「这页能做什么 / 下一步点什么」。`views/_hints.php` 统一配文案，`admin_shell.php` 在 flash 之后插入 `.page-hint`，覆盖 dashboard/setup/ai/collections/entries/taxonomy/media/responses/souls/routes/analytics/templates/domains/settings/docs 及 entry/collection/template 等子页前缀兜底
- [x] 4.3 清掉剩余 JSON 输入框，统一为表单或「一行一条」协议：
  - `Conditions::fromText()/toText()/fromRequest()` 新增一行一条解析，操作符支持中英别名（`在 / 包含 / 开头是 / 介于 / 为真` 等），机器判定字段仍在 `assert()` 被拦
  - 响应页：内容改为按类型的表单字段（`payload_html/payload_asset/payload_url`），完整 JSON 收进「高级」；条件改 `conditions_text`
  - 短链页、灵魂页、分身页：条件统一 `conditions_text`；分身内容改 `payload_text`（`字段=值` 一行一条）
  - AI 页「输出结构」收进「高级：输出结构样例（给 AI 看的，通常不用改）」
  - 列表页不再把 `conditions_json/payload_json` 原文糊给用户看，改成中文句子（如「device = mobile」「自定义 HTML（12 字）」）

## 验证记录（2026-12-04）

本地 `php -S 127.0.0.1:8100 -t public public/index.php` 起服务后逐项跑：

| 测试 | 结果 |
| --- | --- |
| `tests/ai_test.php` | 43 通过 / 0 失败 |
| `tests/ai_admin_test.php`（本次新增） | 38 通过 / 0 失败 |
| `tests/blocks_test.php` | 22 通过 / 0 失败 |
| `tests/blocks_render_test.php` | 13 通过 / 0 失败 |
| `tests/template_tags_test.php` | 通过（无 FAIL 汇总） |
| `tests/variant_test.php` | 68 通过 / 0 失败 |
| `tests/admin_test.php` | 34 通过 / 0 失败 |
| `tests/entry_page_test.php` | 49 通过 / 0 失败 |
| `tests/response_test.php` | 87 通过 / 0 失败 |
| `tests/soul_test.php` | 49 通过 / 0 失败 |
| `tests/analytics_test.php` | 21 通过 / 0 失败 |
| `tests/compliance_test.php` | 40 通过 / 0 失败 |
| `tests/bot_test.php` | 48 通过 / 0 失败 |
| `tests/doppel_test.php` | 71 通过 / 0 失败 |

新增测试覆盖：注册建站 → AI 页开关与会话保护 → Provider 保存与 Key 脱敏 → 打开开关的出网提示 → 块编辑页就绪/未就绪两态 → 模型不可达时生成不 500 且回跳带提示 → 模板页 AI 外观入口与无效 run 拒绝 → 媒体页素材区。

未做线上发布：需人工确认后再 push 触发 Jenkins。
*（内容由AI生成，仅供参考）*

## 验证记录补充：P3（2026-12-04）

| 测试 | 结果 |
| --- | --- |
| `tests/p3_test.php`（本次新增） | 29 通过 / 0 失败 |

覆盖：注册建站 → 仪表盘开通进度与向导入口 → 向导四步与 x/4 计数、页面不出现 JSON 字样 → 15 个后台页面都带 `.page-hint` → 灵魂/响应/短链/分身页都无 `name="conditions_json"` 输入框 → 条件一行一条能落成结构化 DSL（`language 开头是 es` + `country 在 ES, MX` 两条件，`#` 注释被忽略）→ 机器判定字段 `bot_score` 被拒 → 响应表单内容拼成 `{"html":...}`、条件落 `device = mobile`。

回归：`variant 68/0`、`response 87/0`、`entry_page 49/0`、`analytics 21/0`、`compliance 40/0`、`bot 48/0`、`doppel 71/0`、`admin 34/0`、`ai_admin 38/0`、`ai 43/0`、`blocks 22/0`、`blocks_render 13/0`、`soul 49/0`、`template_tags` 无 FAIL。
