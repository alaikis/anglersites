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
