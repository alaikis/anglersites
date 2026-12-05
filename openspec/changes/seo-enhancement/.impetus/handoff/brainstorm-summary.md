# Brainstorm Summary：seo-enhancement

> change: `seo-enhancement`。阶段：design。

## 已确认

- 全量版：设置修复+扩展、head 增强、sitemap/robots、条目级 SEO（`seo_json` 列）、社交图（复用媒体库）。
- 绝对 URL 默认取站点主域名，缺省回退请求 Host。
- JSON-LD：Organization + 文章 Article + BreadcrumbList。
- 条目 SEO 存附加列 `seo_json`（不塞 data_json，避免校验丢弃）。

## 关键点

- 修 `settingsSave` 未保存 seo_title/seo_description 的 bug。
- sitemap/robots 在 `PublicSite::render` 前置分支；抽 `Render::sitemap()/robots()` 纯函数便于测试。
- 迁移 `016_entry_seo.sql` 加 `seo_json`；Entries create/update/get 支持；Render::seo 条目覆盖优先。
- 测试 `seo_test`。

## 风险

- 加列迁移兼容旧库；Host/主域名推导正确性；条目表单 SEO 与 data 校验隔离。
