---
impetus_change: i18n-multilingual
role: technical-design
canonical_spec: openspec
archived-with: 2026-12-16-i18n-multilingual
status: final
---

# Design Doc: i18n-multilingual（技术设计）

## 1. 意图与范围
把多语言做成 CMS 一等公民：访客语言偏好（cookie）+ 自动默认 + 按语言取内容/路由/SEO + 后台语言管理。复用既有 `entries.locale`，不新造翻译大表；旧站点零行为变化。

## 2. 决策（已确认）
- **D3 路由**：前缀 `/ja/…` + query `?lang=ja` 双支持。前缀为对外 SEO 主形态；query 用于切换/回退；裸路径 = 站点默认语言。
- **D2 默认语言**：`languages.is_default` 覆盖 `sites.locale`（未设则回退）。
- **条目唯一性**：同 `(site_id, collection_id, slug, locale)` 唯一（SQLite 部分索引，`locale` 含 NULL 视为「默认版」）；建多版本自动去重。
- **D5 面板**：侧边栏「系统」组加「多语言」一项（不新增顶级组）。

## 3. 架构与数据流
```
请求
 → index.php 前台分支：Host 定位站点（SiteContext::byHost）
 → I18n::resolveLang(site, req):  语言前缀/?lang → cookie lang_pref → Accept-Language 首选 → 站点默认(is_default/locale)
 → I18n::pickEntryVersion(site, collection, slug, lang): 命中该 lang 版 → 回落默认版 → 回落唯一版
 → PublicSite::render(..., lang): 按 lang 取版本 + <html lang>
 → Render::seo(...): 该页有 ≥2 语言版本 → 输出 rel=alternate hreflang
 → ?lang / 前缀切换时 setcookie(lang_pref) 后 303 回原页
```
机器判定字段（is_bot/risk）不参与语言分流（合规红线，沿用 `TemplateTags::when` 的拒绝语义）。

## 4. 组件改动（精确到文件/函数）
### 4.1 数据层
- `migrations/018_languages.sql`（幂等）：
  - `CREATE TABLE IF NOT EXISTS languages(id, site_id, tag, label, is_default INTEGER, created_at, updated_at, deleted_at)`；唯一 `(site_id, tag) WHERE deleted_at IS NULL`；`(site_id) WHERE is_default=1 AND deleted_at IS NULL` 部分唯一。
  - `entries.locale` 已存在（001_init.sql:102）；加部分唯一索引 `ux_entries_locale ON entries(site_id, collection_id, slug, COALESCE(locale,'')) WHERE deleted_at IS NULL`（SQLite 用表达式索引）。
- `app/Repo.php`：`Sites::languages($siteId)`、`Sites::upsertLanguage`、`Sites::deleteLanguage`、`Sites::setDefaultLanguage`；`Sites::update` 移除对多语言的覆盖（locale 单值仅当未开多语言时写）。
- `app/Support.php`（或新 `app/I18n.php`）：`I18n` 类（见 4.2）。

### 4.2 语言解析（路线 2）
- `app/Context.php::language()`（:136-145）改为：
  ```
  $pref = Req::cookie('lang_pref');               // 白名单 ^[a-z]{2,3}(-[a-z]{2,8})?$
  if ($pref !== '') return $pref;                  // cookie 优先（记住选择）
  $first = ... Accept-Language 首选 tag ...;        // 既有逻辑
  if ($first !== '') return $first;
  return I18n::defaultTag(site);                   // 站点默认
  ```
  首跑写 cookie：仅当**无 cookie 且**（`?lang` 显式指定 **或** 首访自动），仿 `bucket()`（:184-202）`setcookie('lang_pref', …, SameSite=Lax, expires 一年, secure 跟随 APP_URL, httponly=true)`。
- `I18n::normalizeTag($s)` 白名单校验；`I18n::defaultTag($site)` = `languages.is_default` 或 `sites.locale`。

### 4.3 路由/渲染/SEO（路线 3）
- `app/I18n.php`：`pickEntryVersion($siteId,$col,$slug,$lang)`；`hreflang($site,$entry)`（对同 slug 的 ≥2 语言版本出 `alternate`，含 `x-default`）；`routeLang($path)` 解析 `/{tag}/…` 前缀（仅当 tag ∈ 该站点注册语言且剩余路径匹配）。
- `public/index.php` 前台分支（:375-398）：`byHost` 后，若 `I18n::routeLang($path)` 命中或 `?lang` 指定 → 写 cookie + 选定 lang，剥离前缀后 `PublicSite::render($site, $restPath, lang)`。
- `app/Controllers/PublicSite.php::render`：按 lang 选 `entries` 版本（`pickEntryVersion`）；`<html lang>` 用 lang。
- `app/Render.php::seo`（:262-306）：当该页有 ≥2 语言版本，输出 `hreflang` 标签数组（`views/site.php` 增 `<link rel=alternate>` 渲染；`Render` 增 `hreflang` 字段）。

### 4.4 面板
- `app/Controllers/Admin.php` 新 handler：`languages`（GET/列表+表单）、`languageCreate`、`languageDelete`、`languageDefault`；条目编辑加「语言版本」切换（同 slug 不同 locale 的新建/查看）。
- `views/pages/languages.php` + 侧边栏 `_sidebar.php`「系统」组加「多语言」。
- 复用 `Auth::assertCsrf` + `self::ctx(...,'languages')` 权限（owner/admin）。

## 5. 测试策略（tests/i18n_test.php）
- 语言解析优先级：cookie > Accept-Language > 默认；白名单非法回落。
- 记住选择：`?lang=ja` 写 cookie，二次请求带 cookie → 仍 ja。
- 自动默认：`Accept-Language: ja-JP` → 日文版；`en` → 英文版。
- 非 cloaking：无 cookie 无 Accept-Language 的「爬虫」与真实用户得到**同一默认**内容（不写 cookie 分支不影响内容）。
- 路由：`/ja/p/slug` 消费前缀渲染日文版；未知前缀回退原路由。
- hreflang：≥2 语言版本出 `rel=alternate`+`x-default`；单语言不出。
- 零变化回归：未开多语言站点（`zhng`）所有前台/SEO 与改动前一致。
- 构建：`php -l`（build_command）；`scripts/verify.sh 8100`（verify_command）。

## 6. 风险 / 缓解
- [SQLite 表达式部分索引] → `COALESCE(locale,'')` 表达式索引；迁移前建索引幂等。
- [前缀与保留路径冲突] → 仅当 tag 属于该站点注册语言且剩余路径可解析时消费；`/r/`、`/go/`、`/preview/` 等保留前缀优先不消费。
- [cookie 写放大] → 仅首访/显式 `?lang` 写；`httponly`。
- [旧站点回归] → 所有新分支以「站点已注册多语言或条目有 locale 版本」为开关，否则走原路径。

## 7. 交付边界
本设计仅到「可在 build 阶段按 tasks 实现 + 测试通过」。部署到 91.208.197.3 容器是 build/verify 之后的独立步骤（`deploy/container` 重建镜像）。
