---
change: i18n-multilingual
design-doc: docs/superpowers/specs/2026-12-07-i18n-multilingual-design.md
base-ref: a37c36c006ed572f633b924f89667ea388b8c71e
archived-with: 2026-12-16-i18n-multilingual
---

# i18n-multilingual Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement task-by-task. Steps use checkbox (`- [ ]`). **Impetus commit policy**: no per-task commits — one final build commit after the Implementation Review Window, per `impetus/reference/commit-convention.md`.

**Goal:** Add first-class multilingual support to the CMS — visitor language preference (cookie) + auto-default by language + per-language content/route/SEO + admin panel.

**Architecture:** Reuse the reserved `entries.locale` column for per-language entry versions; add a `languages` registry table; make `Context::language()` cookie-first; add `I18n` helper for resolve/version-pick/route/hreflang; wire language prefix+query routing in the front-door `index.php`; emit `hreflang` in `Render::seo`; add a System→多语言 admin panel. Old sites (no languages / no locale versions) keep identical behavior.

**Tech Stack:** PHP 8.4, SQLite, vanilla HTML (no JS), Caddy+PHP-FPM.

**Spec:** `openspec/changes/i18n-multilingual/specs/i18n-multilingual/spec.md` · Design Doc: `docs/superpowers/specs/2026-12-07-i18n-multilingual-design.md`

## Global Constraints

- No frontend JS. Language switch is server-side (`?lang` writes cookie, 303 back).
- Machine-judgement fields (`is_bot`, `risk_score`) MUST NOT drive language routing (anti-cloaking).
- Sites without a `languages` row or locale entry versions behave exactly as before (zero-change gate).
- `languages.is_default` overrides `sites.locale`; default fallback order: is_default → sites.locale → 'zh-CN'.
- Cookie `lang_pref`: whitelist `^[a-z]{2,3}(-[a-z]{2,8})?$`, `SameSite=Lax`, `httponly`, `secure` follows `APP_URL`, 1-year.
- All new SQL migrations idempotent. New code comments/tests in Chinese (project language).
- Do NOT touch uncommitted `block-editor` files; commit only i18n files at the final build commit.

## Review Focus (uncovered-by-tests risk, pinned to owning task)

- Unknown/illegal `?lang` or cookie value → falls back silently, no cookie written (Task 2 test `testIllegalLangFallsBack`).
- Language prefix `/xx/` not registered for site → not consumed as language, falls to normal routing (Task 4 `testUnknownPrefixNotConsumed`).
- Reserved prefixes (`/r/`,`/go/`,`/_e`,`/preview/`) must never be shadowed by a language tag (Task 4 `testReservedPrefixesWin`).
- Single-language page emits no `hreflang`; ≥2 versions emit alternates + x-default (Task 5 `testHreflangOnlyWhenMulti`).
- Site with zero language setup renders identically to pre-change output (Task 6 `testZeroChangeForUnconfiguredSite`).

archived-with: 2026-12-16-i18n-multilingual
---

### Task 1: languages table migration + Sites::languages

**Files:** Create `migrations/018_languages.sql`; Modify `app/Repo.php` (Sites) · Test `tests/i18n_test.php`
**Interfaces:** Produces `Sites::languages(string $siteId): array` (rows id,tag,label,is_default,deleted_at), `Sites::upsertLanguage($siteId,$tag,$label,$isDefault): array`, `Sites::deleteLanguage($siteId,$tag): void`, `Sites::setDefaultLanguage($siteId,$tag): void`, `Sites::defaultTag($siteId): string`.
- [ ] **1.1** Write `018_languages.sql` (idempotent `CREATE TABLE IF NOT EXISTS languages(...)` + `CREATE UNIQUE INDEX ... WHERE deleted_at IS NULL` + `entries` partial unique index on `(site_id,collection_id,slug, COALESCE(locale,'')) WHERE deleted_at IS NULL`). Confirm `php bin/migrate.php --if-pending` applies it cleanly.
- [ ] **1.2** Implement `Sites::languages/upsertLanguage/deleteLanguage/setDefaultLanguage/defaultTag` in `app/Repo.php` (defaultTag = `languages.is_default` tag else `sites.locale`).
- [ ] **1.3** Test: create site → upsert 2 languages → set default → `defaultTag` returns default; deleteLanguage soft-deletes; `languages()` excludes deleted. Run `php tests/i18n_test.php` (or project runner) → PASS.

### Task 2: Context::language cookie-first + ?lang write

**Files:** Modify `app/Context.php:136-145` · Test `tests/i18n_test.php`
**Interfaces:** Consumes `Sites::defaultTag` (Task 1). Produces `I18n::normalizeTag(string): string` (whitelist or `''`), `I18n::writePrefCookie(string $tag): void`.
- [ ] **2.1** Add `app/I18n.php` with `normalizeTag`, `writePrefCookie` (mimic `Context::bucket` `:184-202`), `resolveLang(array $site, array $reqHeaders, array $reqCookies, ?string $queryLang): string` (cookie lang_pref → Accept-Language first tag → Sites::defaultTag; only write cookie when queryLang valid or first-visit).
- [ ] **2.2** Wire `Context::language()` to use `I18n::resolveLang` (pass current request inputs) so cookie beats Accept-Language beats default.
- [ ] **2.3** Test: cookie `ja` + Accept-Language `en` → `ja`; no cookie + `ja-JP` → `ja` + cookie written; illegal cookie/value → fall back, no cookie. Run tests → PASS.

### Task 3: ?lang + /lang prefix routing in front-door

**Files:** Modify `public/index.php` front-door branch `:375-398` · Test `tests/i18n_test.php`
**Interfaces:** Consumes `I18n::routeLang(array $site, string $path): ?string`, `I18n::resolveLang`. Produces `I18n::routeLang` (returns tag when path starts with `/{tag}/` and tag ∈ site languages and rest non-empty; else null).
- [ ] **3.1** Implement `I18n::routeLang` (reserved prefixes `r`,`go`,`preview`,`_e`,`dl`,`rp`,`media`,`admin`,... never consumed).
- [ ] **3.2** In `index.php`: after `byHost`, compute `$langTag = I18n::routeLang($site,$path) ?: (valid ?lang)`; if present → `I18n::writePrefCookie`, strip prefix, `PublicSite::render($site,$rest,$langTag)`; else original path flow.
- [ ] **3.3** Test: `/ja/p/x` consumes prefix for a site with `ja`; `/zz/p/x` not consumed; `/r/…`,`/go/…` reserved win. Run tests → PASS.

### Task 4: per-language entry version resolution

**Files:** Modify `app/I18n.php` (add `pickEntryVersion`), `app/Controllers/PublicSite.php` · Test `tests/i18n_test.php`
**Interfaces:** Produces `I18n::pickEntryVersion(string $siteId, string $collectionSlug, string $slug, string $lang, ?string $defaultTag): ?array` (hit lang version → default version → sole version).
- [ ] **4.1** Implement `pickEntryVersion` (locale match → NULL/default → single row).
- [ ] **4.2** In `PublicSite::render`, when a language is resolved and site has language versions, select the entry version via `pickEntryVersion`; set `<html lang>` to the resolved tag.
- [ ] **4.3** Test: ja version present → ja; no ru version + default present → default; single version → that. Run tests → PASS.

### Task 5: hreflang SEO

**Files:** Modify `app/Render.php:262-306` (+ seo array), `views/site.php` (render `<link rel=alternate>`) · Test `tests/i18n_test.php`
**Interfaces:** Produces `I18n::hreflang(array $site, ?array $entry, string $urlPattern): array` (list of {lang,href,xDefault} for a slug's ≥2 versions, else `[]`).
- [ ] **5.1** Implement `I18n::hreflang` (collect same-slug versions; ≥2 → alternates incl. x-default).
- [ ] **5.2** `Render::seo` adds `hreflang` (only when non-empty); `views/site.php` outputs the links.
- [ ] **5.3** Test: 2 versions → links incl x-default; 1 version → empty. Run tests → PASS.

### Task 6: admin 多语言 panel

**Files:** Modify `app/Controllers/Admin.php` (new handlers + ctx), `views/pages/languages.php` (new), `views/_sidebar.php` (System group item), `public/index.php` (routes) · Test `tests/i18n_test.php`
**Interfaces:** Consumes `Sites::upsertLanguage/deleteLanguage/setDefaultLanguage/languages`. Produces handlers `languages`,`languageCreate`,`languageDelete`,`languageDefault` (CSRF + owner/admin via `self::ctx(...,'languages')`).
- [ ] **6.1** Add routes + handlers + view; sidebar「系统」加「多语言」.
- [ ] **6.2** Test: create/delete/default language via handler updates `languages`; non-owner → 403. Run tests → PASS.

### Task 7: zero-change regression + full suite

**Files:** Test `tests/i18n_test.php` · verify `scripts/verify.sh`
**Interfaces:** Consumes all above.
- [ ] **7.1** Test `testZeroChangeForUnconfiguredSite`: a site with no `languages` rows and no locale versions renders byte-identical front + SEO as before.
- [ ] **7.2** Run build command (`find app views public bin tests -name '*.php' -print0 | xargs -0 -n1 php -l`) → no lint errors.
- [ ] **7.3** Run `bash scripts/verify.sh 8100` → PASS (all green).

**Final build commit** (after all tasks + Review Window): one commit of i18n files only (do not include block-editor uncommitted files).
