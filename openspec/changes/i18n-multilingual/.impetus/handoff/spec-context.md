# Impetus Spec Projection

- Change: i18n-multilingual
- Phase: design
- Mode: beta
- Context hash: f5d7bedfa70770ffb764b862ce6629982b573540647479ae706a9bec4e15e3a3

Generated-by: impetus-handoff.sh

OpenSpec delta specs remain canonical. This file is a deterministic full-text projection for lower-token Build handoff; regenerate it when source artifacts change.

## openspec/changes/i18n-multilingual/proposal.md

- Role: proposal
- Source: openspec/changes/i18n-multilingual/proposal.md
- Lines: 1-43
- SHA256: abf2e4e6ba8de8d0f37bf4d42becc09b48886a7872b08ca90ff0255b898ce5b8

```md
# Proposal: i18n-multilingual

## Problem

渔夫建站（angler-sites）当前对「多语言」的支持是**碎片化、站点级单一 `locale`**：

- 站点只有一个 `sites.locale`（`zh-CN`/`en`/`ja`/`ru`），只影响 `<html lang>` 与 SEO 语言标记，**不是**按访客语言切文案的机制。
- 已有 `Context::language()`（`app/Context.php:136`）能从 `Accept-Language` 取访客语言，`TemplateTags` 的 `when="language in …"` 也能做**标签级**条件，但：
  - 没有「按访客语言**自动默认**渲染页面文案」的通用能力（`when` 只能挂在 `[[field]]/[[site]]/[[token]]/[[list]]` 等取值标签上，无法对自由 HTML 区块做语言条件）。
  - 没有「**记住访客手动选择**」的机制（无语言偏好 cookie，无 per-visitor override）。
  - 没有集中的「语言注册 + 翻译管理」，多语言内容只能靠「多份内容 + 条件」手工拼，且无 `hreflang`。

对外承接 Meta 广告落地页（如 Mercari 下载页）时，spec 要求「按浏览器语言默认日/英 + 手动切换并记住选择」，当前 CMS 无法原生满足，只能退回静态并排双语文案（不自动、不记住）。

## Goals

把多语言做成 CMS 的**一等公民**，覆盖路线 2 + 路线 3 合并目标：

1. **访客语言偏好**（路线 2）：cookie 优先 → `Accept-Language` 回落 → 站点默认 `locale`；首次无选择写 cookie。提供**无 JS** 的手动切换（`?lang=xx` 服务端写 cookie 后 303 回原页）。
2. **按语言自动默认**（路线 3 渲染层）：页面/条目文案按解析出的访客语言渲染；对 `Accept-Language`/cookie 缺失的爬虫与真实用户行为一致（**非 cloaking**）。
3. **集中式多语言**（路线 3 数据层）：站点语言注册（`languages`）+ 条目按语言字段（复用既有 `entries.locale`）+ 按语言路由（`/ja/…` 或 query）+ `hreflang` SEO + 后台语言管理面板。

## Non-Goals

- 不做机器翻译、不接翻译 API。
- 不改 `mercari-download-landing` 既有静态站方案；本变更只增强 CMS 本身。
- 不引入前端 JS（保持「关键资源自托管/无脚本」的既有合规口径）；手动切换走服务端 cookie。
- 不动 `block-editor-immersive-canvas` 的未提交改动（构建阶段分支隔离）。

## Scope

- `app/Context.php`：`language()` 增加 cookie 偏好 + `?lang` 处理。
- 新增 `app/I18n.php`（语言注册、解析、路由、hreflang 取数）。
- `migrations/018_languages.sql`：`languages` 表 + `entries.locale` 语义启用（列已存在）。
- `Render.php`（`entryBody`/`seo` hreflang）、`Templates`/`PublicSite`（按语言取内容 + 路由）、`Admin`/`views`（语言管理面板）。
- 测试：`tests/i18n_test.php`（语言解析、cookie、路由、hreflang、自动默认 + 记住选择 + 非 cloaking 场景）。
- 部署：`deploy/container` 重新构建镜像上目标机（构建阶段之后）。

## Success

- 同一 URL 在 `Accept-Language: ja` 下渲染日文、`Accept-Language: en` 下渲染英文；`?lang=ja` 写入 cookie 后刷新仍保持日文（「记住选择」达成）。
- 爬虫（无 cookie/无 Accept-Language）与真实用户看到的是同一套「默认语言」内容，无按 UA 分流（非 cloaking）。
- 后台可增删站点语言、给条目按语言填内容、看到 `hreflang` 输出；构建 `php -l` + `scripts/verify.sh 8100` 通过。
```

## openspec/changes/i18n-multilingual/design.md

- Role: open-design-notes
- Source: openspec/changes/i18n-multilingual/design.md
- Lines: 1-53
- SHA256: 4a937087f3c3a1125fc2e967671e822998796229def12a516d902114d6025dd5

```md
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
```

## openspec/changes/i18n-multilingual/tasks.md

- Role: tasks
- Source: openspec/changes/i18n-multilingual/tasks.md
- Lines: 1-32
- SHA256: ae3134dfe2f1796ee8e39376f151777e431c0721606b1ca01669e3ba2a909a91

```md
# Tasks: i18n-multilingual

## Open / 设计
- [x] 1.1 proposal/design（open 阶段骨架）
- [ ] 1.2 design 阶段 brainstorming 定 Open Questions（前缀 vs query、唯一性约束、默认语言覆盖、面板入口）→ Design Doc
- [ ] 1.3 delta spec（`specs/i18n-multilingual/spec.md`）定稿

## 数据层
- [ ] 2.1 `migrations/018_languages.sql`：`languages` 表（site_id/tag/label/is_default/deleted_at，唯一 (site_id,tag) 未删），幂等
- [ ] 2.2 启用 `entries.locale`：同 (site_id,collection_id,slug,locale) 唯一（部分索引）；建语言版本条目
- [ ] 2.3 `Sites::languages(siteId)` / 建删语言、设默认；`Sites::update` 不再覆盖多语言

## 语言解析（路线 2）
- [ ] 3.1 `Context::language()`：cookie `lang_pref`（白名单）→ `Accept-Language` → 站点默认；首跑写 cookie（仿 `bucket()`）
- [ ] 3.2 手动切换：`index.php` 前台分支解析 `?lang=xx`（白名单）→ 写 cookie → 303 回原页；无前缀时保持
- [ ] 3.3 合规：爬虫（无 cookie/无 Accept-Language）与真实用户同默认内容，机器判定不参与

## 渲染 / 路由（路线 3）
- [ ] 4.1 `app/I18n.php`：`resolve(site, ctx)` 取语言版本条目（命中→默认→唯一）；`routePrefix(host,path)` 解析 `/ja/…`；`hreflang(site,entry)`
- [ ] 4.2 `PublicSite::render` 按解析语言选条目版本 + `<html lang>`；语言前缀路由消费
- [ ] 4.3 `Render::seo` 出 `rel=alternate hreflang`（≥2 语言版本时）
- [ ] 4.4 模板/`Templates::active` 按语言取 `hero_title`/`footer_text` 等（可选多语言 token，最小化）

## 面板
- [ ] 5.1 后台「多语言」页：语言增删/设默认；条目按语言编辑（locale 切换）
- [ ] 5.2 `Admin` 新 handler + `views/pages/languages.php`（CSRF/权限同既有）

## 测试与验证
- [ ] 6.1 `tests/i18n_test.php`：语言解析优先级、cookie 写/读、`?lang` 切换、自动默认、记住选择、非 cloaking（爬虫==用户默认）、hreflang 输出、旧站点零变化
- [ ] 6.2 构建 `php -l`（build_command）+ `scripts/verify.sh 8100`（verify_command）
- [ ] 6.3 部署：`deploy/container` 重建镜像上 91.208.197.3（构建通过后再做）
- [ ] 6.4 目标机验证：`Accept-Language: ja`→日文、`?lang=en`→记住英文、`hreflang` 在 DOM、旧 `zhng` 站行为不变
```

## openspec/changes/i18n-multilingual/specs/i18n-multilingual/spec.md

- Role: delta-spec
- Source: openspec/changes/i18n-multilingual/specs/i18n-multilingual/spec.md
- Lines: 1-73
- SHA256: 9cd1f7b563ef9239bdd401f4ce59214fdaa3f130eaff01b9641983753ed6fef0

```md
## ADDED Requirements

### Requirement: Visitor Language Preference (Cookie)

站点 SHALL 支持访客语言偏好：以 cookie `lang_pref`（白名单 `^[a-z]{2,3}(-[a-z]{2,8})?$`）为最高优先级，其次 `Accept-Language` 首选语言标签，最后站点默认语言（`languages.is_default` 覆盖 `sites.locale`）。首次无选择时写入 cookie（`SameSite=Lax`、`httponly`、`secure` 跟随 `APP_URL`、一年）。手动切换 SHALL 通过服务端 `?lang=<tag>` 写 cookie 后 303 回原页，不依赖前端 JS。

#### Scenario: 记住手动选择
- **WHEN** 访客访问 `?lang=ja`
- **THEN** 服务端写入 `lang_pref=ja` cookie 并 303 回当前页；此后携带该 cookie 的请求渲染日文

#### Scenario: 无 cookie 时按浏览器语言默认
- **WHEN** 新访客无 `lang_pref` cookie，`Accept-Language: ja-JP`
- **THEN** 渲染日文版本，且首访写入 `lang_pref=ja`

#### Scenario: 非法语言回落
- **WHEN** cookie 或 `?lang` 值不在白名单
- **THEN** 忽略该值，按 `Accept-Language` / 站点默认回落，不写 cookie

### Requirement: Per-Language Content Resolution

站点 SHALL 支持条目按语言多版本：同一 `(site_id, collection_id, slug)` 下可存在不同 `locale` 的条目版本（唯一性约束，含 `locale=NULL` 的默认版）。渲染时 SHALL 按解析语言取对应版本；该语言无版本时回落站点默认版本；再无版本时回落该 slug 唯一版本。未启用多语言的站点 SHALL 行为完全不变。

#### Scenario: 命中语言版本
- **WHEN** 解析语言为 `ja`，存在 `locale='ja'` 的条目版本
- **THEN** 渲染该日文版

#### Scenario: 缺失回落默认
- **WHEN** 解析语言为 `ru`，无 `locale='ru'` 版本，但有默认版（`locale IS NULL`）
- **THEN** 渲染默认版

### Requirement: Language Route Prefix

前台 SHALL 支持 `/{lang}/…` 语言前缀路由与 `?lang=<tag>` 双形态。前缀仅在「该 tag 属于该站点已注册语言 且 剩余路径可解析」时消费，否则回退既有路由；保留路径（`/r/`、`/go/`、`/preview/`、`/_e` 等）优先不消费。

#### Scenario: 语言前缀命中
- **WHEN** 站点注册 `ja`，访问 `/ja/p/about`
- **THEN** 以 `ja` 渲染 `about` 页面（剩余路径 `/p/about`）

#### Scenario: 未知前缀回退
- **WHEN** 访问 `/xx/p/about`，`xx` 非该站点注册语言
- **THEN** 按原路由处理（`xx` 不当语言前缀）

### Requirement: Hreflang SEO

页面在存在 ≥2 个语言版本时 SHALL 输出 `rel=alternate` `hreflang` 链接（各语言版本 + `x-default`）；仅 1 个语言版本时 SHALL NOT 输出。

#### Scenario: 多语言输出 hreflang
- **WHEN** 该 slug 有 `ja` 与 `en` 两版
- **THEN** `<head>` 输出两条 `rel=alternate`（`hreflang=ja`、`hreflang=en`）及 `x-default`

#### Scenario: 单语言不输出
- **WHEN** 该 slug 仅有 1 个语言版本
- **THEN** 不输出 `hreflang`

### Requirement: Anti-Cloaking Consistency

语言分流 SHALL NOT 使用机器判定字段（`is_bot`/`risk_score` 等）。爬虫与真实用户访问同一 URL、且都无 `lang_pref` cookie 时 SHALL 得到相同的「默认语言」内容；差异仅来自 `Accept-Language` 与 cookie，且爬虫场景下不写 cookie 亦不影响其所得内容。

#### Scenario: 爬虫与用户一致
- **WHEN** 爬虫（无 cookie、无 `Accept-Language`）与真实用户（无 cookie、无 `Accept-Language`）访问同一 URL
- **THEN** 二者均渲染站点默认语言内容，且互不影响

### Requirement: Language Management Panel

后台「系统」组 SHALL 提供「多语言」入口：增删站点语言（`languages` 表）、设默认语言、按语言编辑条目版本。操作 SHALL 受 CSRF 与 owner/admin 权限约束，并写审计日志。

#### Scenario: 增删语言
- **WHEN** owner 在「多语言」页新增 `ja`
- **THEN** `languages` 表插入 `(site_id, 'ja')` 行，站点前台即可出现 `/ja/` 语言路由

#### Scenario: 权限约束
- **WHEN** 非 owner/admin 成员访问语言管理
- **THEN** 拒绝（403），不执行增删
```

