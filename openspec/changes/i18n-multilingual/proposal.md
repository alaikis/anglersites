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
