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
