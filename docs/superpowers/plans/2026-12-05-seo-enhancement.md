---
change: seo-enhancement
design-doc: docs/superpowers/specs/2026-12-05-seo-enhancement-design.md
base-ref: 0b6816c0cdcbd3f8f36f9bf35b0c6ee0f882da5a
archived-with: 2026-12-05-seo-enhancement
---

# 站点信息与 SEO 优化 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: use superpowers:executing-plans. Steps use `- [ ]`.

**Goal:** 修复并扩展 SEO 设置；前台 head 输出 canonical/OG/twitter/JSON-LD；生成 sitemap.xml/robots.txt；支持条目级 SEO 覆盖；社交图复用媒体库。

**Architecture:** 扩展 `Admin::settingsSave` 键表 + 设置页；扩展 `Render::seo()` 并入 `views/site.php`；新增 `Render::sitemap/robots` 纯函数并由 `PublicSite::render` 前置分支输出；迁移 `016` 加 `entries.seo_json`，`Entries` 存取并在 `Render::seo` 覆盖优先；后台条目表单加 SEO 区块。

**Tech Stack:** PHP 8.3、服务端渲染、SQLite、自研测试。

**Spec:** `openspec/changes/seo-enhancement/specs/seo/spec.md`；设计 `docs/superpowers/specs/2026-12-05-seo-enhancement-design.md`。

## Global Constraints

- 输出 `Str::h()`；JSON-LD `json_encode` 带 `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT`。
- 绝对 URL：站点主域名优先，缺省回退请求 Host。
- `seo_json` 为附加列，老数据为空回退站点默认；不混入 `data_json`。

## Review Focus

- settingsSave 仍未保存 seo_title/desc → S1 测试。
- sitemap/robots 未按 Host 定位站点或输出非法 → M1。
- 条目 seo_json 写入被 data 校验丢弃 → E1。
- head 缺 canonical/og:image 或 XSS（JSON-LD/属性注入）→ H1/G1。
- 老库无 seo_json 列导致读取报错 → E1（迁移 + 兼容读）。

### Task S1：设置修复+扩展
- Files: `app/Controllers/Admin.php`(settingsSave $map)、`views/pages/settings.php`。
- 验收：保存后 `Settings::all` 含 seo_title/seo_description/canonical_base/default_og_image/twitter_site/robots_extra。

### Task H1：Render::seo 扩展 + site.php head
- Files: `app/Render.php`(seo)、`views/site.php`、`app/Controllers/PublicSite.php`(传 baseUrl)。
- 验收：文章页 head 含 canonical/og:description/image/url/type、twitter、JSON-LD（Article/Breadcrumb）；首页 Organization；noindex 规则。

### Task M1：sitemap/robots
- Files: `app/Render.php`(sitemap/robots 纯函数)、`app/Controllers/PublicSite.php`(render 前置分支)。
- 验收：`/sitemap.xml` 合法 XML；`/robots.txt` 随 indexable + Sitemap 行。

### Task E1：迁移 + Entries seo
- Files: `migrations/016_entry_seo.sql`、`app/Repo.php`(Entries create/update/get/publicFind)、`app/Migrator.php`(REQUIRED_TABLES 无需改)。
- 验收：带 seo 创建/更新/读取还原；老数据无 seo 正常。

### Task E2：后台条目 SEO 区块
- Files: `views/partial/entry_form.php`、`app/Controllers/Admin.php`(entryStore/entryUpdate 传 seo)。
- 验收：后台保存 SEO 后前台 head 条目覆盖优先。

### Task G1：社交图
- Files: `app/Render.php`(媒体 ref→绝对 URL)、`views/pages/settings.php`(媒体选择)、entry_form(og_image)。
- 验收：默认图/条目图 → og:image/twitter:image 绝对 URL。

### Task T1/T2：测试与回归
- `tests/seo_test.php`：seo 合并、settingsSave 持久化、sitemap/robots、head 关键标签。
- 回归：preview/access/variant/theme/shortuuid；`php -l`。

archived-with: 2026-12-05-seo-enhancement
---

## 提交策略（Impetus 覆盖）
不含逐任务 commit。全部完成、T2 验收、通过实现评审窗口后，按 `commit-convention.md` 一次变更级 build 提交。`issue_id` 为 null，提交方式由用户确认。
