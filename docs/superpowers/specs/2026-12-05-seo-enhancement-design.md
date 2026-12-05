---
impetus_change: seo-enhancement
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-05-seo-enhancement
status: final
---

# 技术设计：站点信息与 SEO 优化（全量）

> canonical spec = `openspec/changes/seo-enhancement/specs/seo/spec.md`。

## 意图

修复 SEO 设置未保存的 bug；增强前台 head（canonical/OG/twitter/JSON-LD）；生成 sitemap.xml 与 robots.txt；支持条目级 SEO 覆盖；站点/条目社交图复用媒体库。

## 约束

- 服务端渲染、无框架；输出 `Str::h()`；JSON-LD 用 `json_encode` 带 HEX 标志。
- 绝对 URL 默认站点主域名，缺省回退请求 Host。
- `seo_json` 为 entries 附加列（迁移 016），老数据为空回退站点默认。

## 1. 设置（`Admin::settingsSave` + `views/pages/settings.php`）

- `$map` 增加：`seo_title`、`seo_description`、`site_description`、`canonical_base`、`default_og_image`、`twitter_site`、`robots_extra`（均 string；`indexable` 保持 flag）。
- 设置页补输入；默认社交图用媒体选择（存媒体 ref）。
- 存储 `Settings::set/all`。

## 2. head（`Render::seo` + `views/site.php`）

- `Render::seo($site,$settings,$entry,$collectionSlug,$entrySeo)` 返回：`title/description/canonical/og_title/og_description/og_image/og_url/og_type/twitter_card/twitter_title/twitter_description/twitter_image/indexable/locale/jsonld`。
- 合并：站点默认 → 条目 `seo_json` 覆盖（title/description/og_image/canonical/noindex）。
- `site.php` 渲染 canonical、og:*、twitter:*、`<script type="application/ld+json">`（Organization；文章页 Article + BreadcrumbList）；不可索引/预览 → `robots noindex,nofollow`。
- 绝对 URL：`self::baseUrl($site)`（主域名优先，回退 Host）。

## 3. sitemap / robots（`Render::sitemap/robots` + `PublicSite::render`）

- `Render::sitemap($site): string`：收集已发布 entries（按集合 url_pattern 或默认 /post|/p）+ 归档，生成 `<urlset>`（绝对 URL、lastmod）。
- `Render::robots($site): string`：indexable → `User-agent: *` + `Allow: /` + `Sitemap: <base>/sitemap.xml`；否则 `Disallow: /`。
- `PublicSite::render`：`$path==='/sitemap.xml'` 输出 XML（`application/xml`）、`/robots.txt'` 输出文本（`text/plain`），`exit`。仅非预览。

## 4. 条目级 SEO（迁移 + Entries + 后台）

- `migrations/016_entry_seo.sql`：`ALTER TABLE entries ADD COLUMN seo_json TEXT`（Migrator 兼容）。
- `Entries::create/update`：接收 `seo`（seo_title/seo_description/og_image_ref/canonical/noindex），校验后存 `seo_json`；`get/publicFind` 解析返回 `seo`。
- `partial/entry_form.php`：加 SEO 折叠区（4 字段 + noindex + og_image 媒体选择）；`Admin::entryStore/entryUpdate` 传 seo。
- `Render::seo` 条目覆盖优先。

## 5. 社交图

- 站点 `default_og_image`、条目 `og_image_ref` → 解析媒体为绝对 URL，输出 og:image/twitter:image。

## 数据流

Host 定位站点 → `PublicSite::render`：sitemap/robots 直接输出；否则 build → `Render::seo`（站点+条目覆盖+绝对 URL）→ site.php head（含 JSON-LD）。

## 测试策略

- `tests/seo_test.php`：`Render::seo` 合并与覆盖；`settingsSave` 持久化 seo_title/desc；`Render::sitemap/robots` 合法性与 indexable 分支；head 关键标签（对样例 seo 数组）。
- 回归现有测试。

## 权衡

- 条目 SEO 用 `seo_json` 列（data_json 校验丢未知）。sitemap/robots 前置分支按 Host 定位、免登录。JSON-LD 仅核心类型。
