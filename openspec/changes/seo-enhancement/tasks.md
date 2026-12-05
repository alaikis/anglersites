# 任务：站点信息与 SEO 优化（全量）

> 每个任务验收后勾选并补证据。核心交付：设置修复+扩展、head 增强、sitemap/robots、条目级 SEO 覆盖、社交图。

## S. 设置（修复 + 扩展）

- [x] **S1 修复并扩展设置保存**
  - `Admin::settingsSave` 的 `$map` 增加 seo_title/seo_description/site_description/canonical_base/default_og_image/twitter_site/robots_extra；`settings.php` 补输入与媒体选择。
  - 验收：保存后 `Settings::all` 能取到 seo_title/seo_description；默认社交图存媒体 ref。

## H. 前台 head 增强

- [x] **H1 `Render::seo()` 扩展 + `site.php` 渲染**
  - seo 返回 canonical/og:*/twitter:*/jsonld/indexable/locale；site.php 输出 canonical、og:description/image/url/type、twitter card、JSON-LD（Organization + 文章 Article + BreadcrumbList）。
  - 验收：文章页 head 含上述标签；JSON-LD 可解析；noindex 规则正确。

## M. sitemap / robots

- [x] **M1 `PublicSite::render` 前置 `/sitemap.xml`、`/robots.txt`**
  - 抽 `Render::sitemap($site)/robots($site)` 纯函数；收集已发布条目/归档生成绝对 URL；robots 依 indexable + Sitemap 行。
  - 验收：`seo_test` 断言 sitemap XML 合法、robots 内容随 indexable 变化。

## E. 条目级 SEO 覆盖

- [x] **E1 迁移 + `Entries` 支持 seo**
  - `migrations/016_entry_seo.sql` 加 `seo_json TEXT`；`Entries::create/update` 接收 `seo` 并校验存储；`get/publicFind` 返回 `seo`。
  - 验收：创建/更新带 seo 的条目，读取还原；老条目无 seo 正常。

- [x] **E2 后台条目编辑 SEO 区块**
  - `partial/entry_form.php` 加 SEO 折叠区（seo_title/seo_description/og_image[媒体选择]/canonical/noindex）；`Admin::entryStore/entryUpdate` 传 seo。
  - 验收：后台保存 SEO 字段后前台 head 以条目覆盖优先。

## G. 社交图

- [x] **G1 站点默认社交图 + 条目 og_image**
  - 复用媒体库：站点 `default_og_image`、条目 `og_image_ref` 解析为绝对 URL 输出 og:image/twitter:image。
  - 验收：设置默认图/条目图后 head 输出绝对 URL 图。

## T. 测试与回归

- [x] **T1 `tests/seo_test.php`**：seo 合并、settingsSave 持久化、sitemap/robots、head 关键标签。
- [x] **T2 回归**：现有 preview/access/variant/theme/shortuuid 等全绿；`php -l` 全通过。

