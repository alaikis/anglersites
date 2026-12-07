# Design: i18n-multilingual（高层）

## Context

现状（已读代码定位）：
- 站点单语言：`sites.locale`（`migrations/001_init.sql:27`），`Sites`（`app/Repo.php:25/41/339`）只在建站时写 `zh-CN`、更新时改 `locale` 单值。
- 条目已有 `locale` 列（`001_init.sql:102`，可空），但目前无按语言取数/路由逻辑，属预留未用。
- 访客语言：`Context::language()`（`app/Context.php:136-145`）只读 `Accept-Language` 首选 tag；`Context::bucket()`（`:184-202`）已有「cookie + 首跑写」范式可复用。
- 条件渲染：`TemplateTags::when()`（`app/TemplateTags.php:429-469`）支持 `when="language in ja"`，但**仅作用于取值标签**（field/site/token/list/media/term/terms/slot/asset/route），无「自由 HTML 区块按语言」的原语。
- SEO：`Render::seo()`（`app/Render.php:262-306`）只出一个 `locale`，无 `hreflang`。
- 前台路由：`public/index.php:375-398` 按 **Host** 定位站点（`SiteContext::byHost`），再 `PublicSite::render`；语言维度目前缺。

## Goals / 原则

- 复用既有 `entries.locale`，避免新造大表；语言维度是「条目按语言的多版本 + 站点语言注册」。
- 合规优先：爬虫与真实用户同 URL 同默认内容（非 cloaking）；机器判定字段不参与语言分流。
- 无前端 JS：手动切换 = 服务端 `?lang` 写 cookie；自动默认 = 解析语言。
- 增量、可回滚：新迁移幂等；旧站点（未开多语言）行为不变。

## 关键决策（Approaches）

**D1 语言解析优先级（路线 2 核心）** — `Context::language()` 改为：
`cookie lang_pref（白名单校验）→ Accept-Language 首选 → 站点默认 locale`。
首跑（无 cookie 且无手动）时写 `lang_pref` cookie（仿 `bucket()`，`SameSite=Lax`，一年，`secure` 跟随 `APP_URL`）。
- 备选：仅 `Accept-Language`（不记住，弃）；仅 cookie（新用户无默认，弃）。

**D2 语言注册与取数（路线 3 数据层）** — 新表 `languages(site_id, tag, label, is_default, deleted_at)`（`018_languages.sql`，幂等）；`Sites` 增 `languages()` 取数。条目按语言 = 同 `collection`+`slug` 下不同 `locale` 的行（复用 `entries.locale`，已预留）。渲染时：请求语言命中某语言版本用之，缺失回落站点默认版本，再无回落唯一版本。
- 备选：字段级多语言（`data_<lang>` 列，需迁移且复杂）→ 本次不做，留 v2。

**D3 按语言路由** — 前台支持 `/{lang}/{原路径}` 前缀（如 `/ja/blog/x`）或 `?lang=xx`；`index.php` 前台分支在 `byHost` 后解析语言前缀，写/读 cookie。保留裸路径 = 站点默认语言。
- 备选：纯 query（`/blog/x?lang=ja`）更易做但 URL 不友好 → 采用前缀 + query 双支持。

**D4 hreflang** — `Render::seo` 对「有 ≥2 个语言版本的页面」输出 `rel=alternate hreflang`；单语言不出。

**D5 面板** — 后台新增「语言」页：增删站点语言、设默认、给条目按语言填内容（复用现有条目编辑 + locale 切换）。

## 数据流

请求 → Host 定位站点 → 解析语言（cookie/`Accept-Language`/默认）→ 选语言版本条目 → 渲染（`Templates` + `entryBody` 按语言）→ SEO（`hreflang`）；`?lang`/前缀切换 → 写 cookie。

## Risks / Trade-offs

- [多版本条目语义变更] → 严格保持「未开多语言的站点零行为变化」；仅当 `languages` 有 ≥2 语言或条目有 `locale` 值时启用新逻辑。
- [语言前缀路由与现有 slug 路由/`_e`/`r`/`dl`/`go` 冲突] → 前缀仅在「该前缀是注册语言 tag 且路径剩余匹配」时消费，否则回退原路由。
- [cookie 偏好被爬虫误写] → 仅 `?lang` 显式指定时写；自动默认首跑写 cookie 对爬虫无影响（爬虫不反复访问/无 cookie 持久化即按 `Accept-Language` 每次解析，合规一致）。
- [部署窗口] → 迁移幂等 + 容器重建可回滚镜像。

## Open Questions（需 design 阶段 brainstorming 定）

- 语言前缀是 `/ja/…` 还是 `?lang=ja` 为主？（建议双支持，前缀为对外 SEO 主形态）
- `entries.locale` 与「条目多版本」的唯一性约束（同 site+collection+slug+locale 唯一）？
- 站点默认语言能否由 `languages.is_default` 覆盖 `sites.locale`？
- 面板入口放「系统」组还是新增「多语言」组？
