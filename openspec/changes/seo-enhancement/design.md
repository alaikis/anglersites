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
