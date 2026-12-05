# Impetus Design Handoff

- Change: seo-enhancement
- Phase: design
- Mode: compact
- Context hash: f6d4bc9067a7612d833900d6fbf668bb00ede672f0380642dd4c533e17b2bd86

Generated-by: impetus-handoff.sh

OpenSpec remains the canonical capability spec. This handoff is a deterministic, source-traceable context pack, not an agent-authored summary.

## openspec/changes/seo-enhancement/proposal.md

- Source: openspec/changes/seo-enhancement/proposal.md
- Lines: 1-47
- SHA256: 966859662b4697291afbac138ad2bf8d9c5c9d0bc2fd6781b1e0f1e0de53ad19

```md
# 提案：站点信息与 SEO 优化（全量）

## 背景

现状（代码核查）：
- **设置页有 SEO 字段但未保存**：`views/pages/settings.php` 渲染 `seo_title`/`seo_description`，但 `Admin::settingsSave` 的 `$map` **未包含**这两个键 → 永远存不进（SEO 标题/描述实际失效）。
- 前台 `views/site.php` 仅输出 `title`、`meta description`、`robots noindex`（条件）、`og:site_name`、`og:title`、`og:type`；**缺 canonical、og:description、og:image、og:url、twitter card、JSON-LD**。
- **无 `sitemap.xml` / `robots.txt`**（`Routes.php` 只把它们当保留字，不生成）。
- **无条目级 SEO 覆盖字段**（`entries` 仅 `data_json`，校验会丢弃未知字段）；归档页可用分类 description。
- 站点级无可配 logo/默认社交图。

## 目标（全量）

1. **站点信息与 SEO 设置修复 + 扩展**：`settingsSave` 补 `seo_title`/`seo_description`/`site_description`；新增 `canonical_base`、`default_og_image`（媒体选择）、`twitter_site`、`robots_extra`（可选）；设置页补对应输入。
2. **前台 head 增强**（`views/site.php`）：`canonical`、`og:title/description/image/url/type`、`twitter:card/title/description/image`、`JSON-LD`（Organization + 文章页 Article + BreadcrumbList）。
3. **sitemap.xml + robots.txt**：在 `PublicSite::render` 处理 `/sitemap.xml`（站点已发布条目/归档，绝对 URL）与 `/robots.txt`（结合 indexable：可索引则 Allow + 指向 sitemap；否则全站 Disallow）。
4. **条目级 SEO 覆盖**：`entries` 新增 `seo_json` 列（迁移 016，存 `seo_title/seo_description/og_image_ref/canonical/noindex`）；`Entries::create/update/get` 支持；后台条目编辑页加"SEO"区块（含媒体选择 og_image）；`Render::seo()` 合并站点默认 + 条目覆盖；预览/不可索引联动 noindex。
5. **社交图**：复用现有媒体库选择 `default_og_image`（站点）与条目 `og_image_ref`；前台输出绝对 URL 的 og:image。

## 非目标

- 不做多语言 hreflang 全量 SEO、sitemap 分片/索引、关键词/排名工具。
- 不做结构化数据的全部类型（仅 Organization/Article/Breadcrumb）。
- 不重做媒体库（复用）。

## 方案要点

- 设置：扩展 `settingsSave` 的键表 + 设置视图；用 `Settings::set/all` 存储。
- 前台：`Render::seo()` 输出结构扩展（canonical/og/twitter/jsonld 字段），`site.php` 按字段渲染；`PublicSite::build` 传入站点 base URL（由 Host/domain 推导）。
- sitemap/robots：`PublicSite::render` 前置分支（`$path === '/sitemap.xml'` / `/robots.txt'`）直接输出并 `exit`；免登录、按 Host 定位站点。
- 条目 SEO：迁移 `016_entry_seo.sql` 加 `seo_json TEXT`；`Entries::get/publicFind` 带出 seo；`Render::seo` 合并；后台 `entry_edit`/`entry_form` 加 SEO 区（seo_json 序列化字段），媒体选择复用 media 列表。
- 安全：所有输出 `Str::h()`；JSON-LD 用 `json_encode(JSON_HEX_TAG|...)`；canonical/sitemap 使用站点绑定域名并转义。

## 影响

- **数据**：`entries` 加 `seo_json`（迁移 016，向后兼容，默认空）。
- **路由**：`/sitemap.xml`、`/robots.txt`（前台站点维度）。
- **视图**：`site.php`(head)、`settings.php`(新字段)、`entry_form.php`/`entry_edit`(SEO 区块)。
- **控制器**：`Admin::settingsSave`(键表)、`entryStore/entryUpdate`(seo_json)、`PublicSite::render`(sitemap/robots)。

## 验收

- 设置页保存后，SEO 标题/描述/默认社交图/canonical 生效并在前台 head 输出。
- `/sitemap.xml` 返回 XML（含站点已发布 URL）；`/robots.txt` 依据 indexable 正确（含 Sitemap 行）。
- 前台文章页含 canonical、og:description/image/url/type、twitter、JSON-LD（Article）。
- 条目级 SEO 覆盖（标题/描述/og_image/canonical/noindex）优于站点默认生效；不可索引/预览输出 noindex。
- 全量测试通过，现有页面不回归。
```

## openspec/changes/seo-enhancement/design.md

- Source: openspec/changes/seo-enhancement/design.md
- Lines: 1-56
- SHA256: f42dcafb23d6f09f3c09bb7ab3c86b539071ec6400e6a5a61cd95dc6e575e2a5

```md
# 设计：站点信息与 SEO 优化（全量）

## 总体

五块：设置修复/扩展、前台 head 增强、sitemap/robots、条目级 SEO 覆盖（`seo_json` 列）、社交图复用媒体库。无框架依赖，沿用服务端渲染。

## 1. 设置（修复 + 扩展）

- `Admin::settingsSave` 的 `$map` 增加：`seo_title`、`seo_description`、`site_description`（string）、`canonical_base`（string）、`default_og_image`（string=媒体 ref）、`twitter_site`（string）、`robots_extra`（string，可选）。flag 仍 `indexable`。
- `views/pages/settings.php` 基本设置区补：canonical 域名、默认社交图（媒体选择）、twitter、robots 附加。
- 存储：`Settings::set/all`（现成）。
- 媒体选择：复用现有 media 列表/资产引用（`default_og_image` 存媒体 ref，前台解析为绝对 URL）。

## 2. 前台 head（`views/site.php` + `Render::seo`）

`Render::seo()` 扩展返回：`canonical`、`og_title/og_description/og_image/og_url/og_type`、`twitter_*`、`jsonld`（数组）、`indexable`、`locale`。数据来源：站点 settings + 条目（+ `seo_json` 覆盖）+ 站点绑定域名/Host 拼绝对 URL。

`views/site.php` 渲染：`<link rel="canonical">`、`og:*`、`twitter:*`、`<script type="application/ld+json">`（Organization；文章页 Article + BreadcrumbList）。不可索引 → `robots noindex,nofollow`。

## 3. sitemap.xml / robots.txt（`PublicSite::render` 前置分支）

- `$path === '/sitemap.xml'`：按 Host 定位站点 → 收集已发布 entries（按集合 url_pattern/slug 生成绝对 URL）+ 归档 → 输出 `<urlset>`（`Content-Type: application/xml`），`exit`。
- `$path === '/robots.txt'`：`indexable` 为真 → `User-agent: *` + `Allow: /` + `Sitemap: <base>/sitemap.xml`；为假 → `Disallow: /`。`Content-Type: text/plain`，`exit`。
- 仅在 `!preview` 且站点匹配 Host 时生效。

## 4. 条目级 SEO 覆盖（`seo_json` 列）

- 迁移 `016_entry_seo.sql`：`ALTER TABLE entries ADD COLUMN seo_json TEXT`（兼容旧库；MySQL/SQLite 由 Migrator 处理）。
- `Entries::create/update`：接收 `seo` 数组（seo_title/seo_description/og_image_ref/canonical/noindex），校验后存 `seo_json`；`get/publicFind` 返回 `seo`。
- 后台 `partial/entry_form.php` 加"SEO"折叠区（四个字段 + noindex 勾选 + og_image 媒体选择）；`Admin::entryStore/entryUpdate` 传 `seo`。
- `Render::seo()`：条目 `seo` 覆盖站点默认（title/description/image/canonical/noindex 优先条目）。

## 5. 数据流

访问站点 → `PublicSite::render`：`/sitemap.xml`、`/robots.txt` 直接输出；其余 `build` → `Render::seo`（站点+条目覆盖）→ `site.php` 渲染 head（含 JSON-LD）。

## 约束

- 输出 `Str::h()`；JSON-LD `json_encode` 带 `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT`。
- 绝对 URL 由站点主域名/Host 推导，缺省回退相对。
- 不改其它集合字段语义；`seo_json` 为附加列，老数据为空即用站点默认。

## 测试策略

- `tests/seo_test.php`：
  - `Render::seo` 合并：站点默认 vs 条目覆盖（title/desc/og_image/canonical/noindex）。
  - `settingsSave` 持久化 seo_title/seo_description（解决"未保存"bug）。
  - sitemap.xml/robots.txt：`PublicSite` 分支函数对给定站点输出合法 XML/文本（可拆出 `Render::sitemap()/robots()` 纯函数便于单测）。
  - head 必含 canonical/og:description/og:image/twitter/jsonld 关键串（对样例 seo 数组渲染断言）。
- 回归：现有 preview/access/variant/theme 等。

## 权衡

- 条目 SEO 用附加列 `seo_json` 而非塞进 `data_json`（后者校验会丢弃未知字段）。
- sitemap/robots 放在 `PublicSite::render` 前置分支，天然按 Host 定位站点、免登录。
- JSON-LD 仅核心类型，避免过度。
```

## openspec/changes/seo-enhancement/tasks.md

- Source: openspec/changes/seo-enhancement/tasks.md
- Lines: 1-42
- SHA256: 5b508b1ac11e91ca26f782220962107214cbc3d19042fd127bb6547729e32c6a

```md
# 任务：站点信息与 SEO 优化（全量）

> 每个任务验收后勾选并补证据。核心交付：设置修复+扩展、head 增强、sitemap/robots、条目级 SEO 覆盖、社交图。

## S. 设置（修复 + 扩展）

- [ ] **S1 修复并扩展设置保存**
  - `Admin::settingsSave` 的 `$map` 增加 seo_title/seo_description/site_description/canonical_base/default_og_image/twitter_site/robots_extra；`settings.php` 补输入与媒体选择。
  - 验收：保存后 `Settings::all` 能取到 seo_title/seo_description；默认社交图存媒体 ref。

## H. 前台 head 增强

- [ ] **H1 `Render::seo()` 扩展 + `site.php` 渲染**
  - seo 返回 canonical/og:*/twitter:*/jsonld/indexable/locale；site.php 输出 canonical、og:description/image/url/type、twitter card、JSON-LD（Organization + 文章 Article + BreadcrumbList）。
  - 验收：文章页 head 含上述标签；JSON-LD 可解析；noindex 规则正确。

## M. sitemap / robots

- [ ] **M1 `PublicSite::render` 前置 `/sitemap.xml`、`/robots.txt`**
  - 抽 `Render::sitemap($site)/robots($site)` 纯函数；收集已发布条目/归档生成绝对 URL；robots 依 indexable + Sitemap 行。
  - 验收：`seo_test` 断言 sitemap XML 合法、robots 内容随 indexable 变化。

## E. 条目级 SEO 覆盖

- [ ] **E1 迁移 + `Entries` 支持 seo**
  - `migrations/016_entry_seo.sql` 加 `seo_json TEXT`；`Entries::create/update` 接收 `seo` 并校验存储；`get/publicFind` 返回 `seo`。
  - 验收：创建/更新带 seo 的条目，读取还原；老条目无 seo 正常。

- [ ] **E2 后台条目编辑 SEO 区块**
  - `partial/entry_form.php` 加 SEO 折叠区（seo_title/seo_description/og_image[媒体选择]/canonical/noindex）；`Admin::entryStore/entryUpdate` 传 seo。
  - 验收：后台保存 SEO 字段后前台 head 以条目覆盖优先。

## G. 社交图

- [ ] **G1 站点默认社交图 + 条目 og_image**
  - 复用媒体库：站点 `default_og_image`、条目 `og_image_ref` 解析为绝对 URL 输出 og:image/twitter:image。
  - 验收：设置默认图/条目图后 head 输出绝对 URL 图。

## T. 测试与回归

- [ ] **T1 `tests/seo_test.php`**：seo 合并、settingsSave 持久化、sitemap/robots、head 关键标签。
- [ ] **T2 回归**：现有 preview/access/variant/theme/shortuuid 等全绿；`php -l` 全通过。
```

## openspec/changes/seo-enhancement/specs/seo/spec.md

- Source: openspec/changes/seo-enhancement/specs/seo/spec.md
- Lines: 1-61
- SHA256: c7aa8e93d6864072ad12043268530f9d2961fff4eaed92f18f790ede70d43da2

```md
# seo delta spec

## ADDED Requirements

### Requirement: 站点 SEO 设置可保存并生效
系统 SHALL 保存站点级 SEO 设置（SEO 标题、SEO 描述、canonical 域名、默认社交图、twitter、robots 附加、可索引），并在前台渲染中生效。此前无法保存 SEO 标题/描述的问题 MUST 修复。

#### Scenario: 保存 SEO 标题与描述
- **WHEN** 管理员在设置页填写 SEO 标题/描述并保存
- **THEN** 设置被持久化
- **AND** 前台页面 `<title>` 与 `<meta name="description">` 反映该设置

#### Scenario: 关闭可索引
- **WHEN** 站点关闭"允许搜索引擎收录"
- **THEN** 前台输出 `robots noindex,nofollow`
- **AND** robots.txt 全站 Disallow

### Requirement: 前台 head 输出完整 SEO 元数据
前台页面 SHALL 输出 canonical 链接、Open Graph（title/description/image/url/type）、Twitter card、以及 JSON-LD（Organization；文章页 Article 与 BreadcrumbList）。

#### Scenario: 文章页完整社交元数据
- **WHEN** 访问一个已发布文章页
- **THEN** head 含 `<link rel="canonical">`、`og:title/og:description/og:image/og:url/og:type`、`twitter:card`
- **AND** 含可解析的 `application/ld+json`（Article/Breadcrumb）

#### Scenario: 首页基础元数据
- **WHEN** 访问站点首页
- **THEN** head 含 canonical、og:title/description/url/type 与 Organization JSON-LD

### Requirement: 生成 sitemap.xml
系统 SHALL 在站点维度提供 `/sitemap.xml`，返回包含已发布内容（条目/归档）绝对 URL 的合法 XML（`application/xml`）。

#### Scenario: 访问 sitemap
- **WHEN** 请求站点 `/sitemap.xml`
- **THEN** 返回 `<urlset>` XML，包含本站已发布 URL

### Requirement: 生成 robots.txt
系统 SHALL 在站点维度提供 `/robots.txt`，依据可索引开关输出规则，并在可索引时包含 `Sitemap:` 行指向 `/sitemap.xml`。

#### Scenario: 可索引时 robots 指向 sitemap
- **WHEN** 站点允许收录并请求 `/robots.txt`
- **THEN** 返回 `User-agent: *`、`Allow: /` 与 `Sitemap: <base>/sitemap.xml`

### Requirement: 条目级 SEO 覆盖优先于站点默认
系统 SHALL 支持条目级 SEO 覆盖（标题、描述、og:image、canonical、noindex）；存在覆盖时前台 MUST 以条目覆盖优先生效，否则回退站点默认。

#### Scenario: 条目覆盖标题与社交图
- **WHEN** 某条目设置了 SEO 标题/描述/og_image
- **THEN** 该条目前台 head 使用条目的 SEO 值（而非站点默认）
- **AND** og:image 输出为该图的绝对 URL

#### Scenario: 无覆盖回退默认
- **WHEN** 条目未设置 SEO 覆盖
- **THEN** 使用站点级 SEO 设置与内容标题/摘要

### Requirement: 社交图输出绝对 URL
站点默认社交图与条目社交图 SHALL 解析为绝对 URL 后输出到 `og:image`/`twitter:image`。

#### Scenario: og:image 为绝对地址
- **WHEN** 站点或条目配置了社交图
- **THEN** `og:image` 为可被外部抓取的绝对 URL
```

