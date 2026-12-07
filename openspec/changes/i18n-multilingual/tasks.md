# Tasks: i18n-multilingual

## Open / 设计
- [x] 1.1 proposal/design（open 阶段骨架）
- [x] 1.2 design 阶段 brainstorming 定 Open Questions → Design Doc
- [x] 1.3 delta spec（`specs/i18n-multilingual/spec.md`）定稿

## 数据层
- [x] 2.1 `migrations/018_languages.sql`：`languages` 表 + 放开 entries 非语言唯一索引为 (site,collection,slug,COALESCE(locale,''))
- [x] 2.2 启用 `entries.locale`：locale 维度唯一（018 替换 001 的 ux_entries_slug）；`Entries::create` 按 `data['locale']` 建语言版本
- [x] 2.3 `Sites::languages/upsertLanguage/deleteLanguage/setDefaultLanguage/defaultTag`

## 语言解析（路线 2）
- [x] 3.1 `Context::language()` cookie `lang_pref` 优先（白名单），回落 Accept-Language；`I18n::writePrefCookie`
- [x] 3.2 `?lang` 手动切换：`index.php` 前台分支解析 → 写 cookie → 303 回原页
- [x] 3.3 合规：机器判定字段不参与；爬虫（无 cookie/无 Accept-Language）与用户同默认（i18n_test 零变化回归）

## 渲染 / 路由（路线 3）
- [x] 4.1 `app/I18n.php`：`resolveLang`/`routeLang`/`pickEntryVersion`/`hreflang`/`normalizeTag`/`writePrefCookie`
- [x] 4.2 `index.php` 消费语言前缀 + `PublicSite::render/build($lang)` 按语言选条目版本 + `<html lang>`
- [x] 4.3 `Render::seo` 出 `rel=alternate hreflang`（≥2 语言版本）+ `views/site.php` 渲染
- [x] 4.4 `Templates` 按语言取 token（本次未做多语言 token，属可选；保持最小化）

## 面板
- [x] 5.1 后台「系统 → 多语言」：语言增删/设默认（`views/_nav.php` 加项）
- [x] 5.2 `Admin::languages/languageCreate/languageDelete/languageDefault` + `views/pages/languages.php`（CSRF + guardAccess + Audit）

## 测试与验证
- [x] 6.1 `tests/i18n_test.php`：解析优先级/cookie/?lang/自动默认/记住选择/非cloaking/前缀路由/hreflang/旧站点零变化（41 断言全过）
- [x] 6.2 `php -l`（build_command）全绿 + `scripts/verify.sh 8100`（verify_command）VERIFY PASSED（156 项 + i18n 41 项，0 fail）
- [ ] 6.3 部署：`deploy/container` 重建镜像上 91.208.197.3（构建通过后再做）
- [ ] 6.4 目标机验证：`Accept-Language: ja`→日文、`?lang=en`→记住、`hreflang` 在 DOM、旧 `zhng` 站行为不变
