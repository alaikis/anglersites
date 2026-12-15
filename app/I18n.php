<?php
declare(strict_types=1);

/**
 * 多语言（i18n）：语言解析、按语言取条目版本、语言前缀路由、hreflang。
 *
 * 合规红线：语言分流只用「cookie lang_pref / Accept-Language / 站点默认」，
 * 机器判定字段（is_bot/risk_score）绝不参与，保证爬虫与真实用户同默认内容（非 cloaking）。
 */
final class I18n
{
    /** 语言 tag 白名单：^([a-z]{2,3})(-[a-z]{2,8})?$，非法返回 '' */
    public static function normalizeTag(string $tag): string
    {
        $t = strtolower(trim($tag));
        return preg_match('/^[a-z]{2,3}(-[a-z]{2,8})?$/', $t) === 1 ? $t : '';
    }

    /**
     * 解析当前请求语言（cookie lang_pref → Accept-Language 首选 → 站点默认）。
     * $queryLang 非空且合法时视为「手动选择」，返回它并标记应写 cookie。
     *
     * @return array{0:string,1:bool} [resolvedTag, shouldWriteCookie]
     */
    public static function resolveLang(array $site, ?string $cookiePref, ?string $acceptLanguage, ?string $queryLang, ?string $defaultTag = null): array
    {
        $default = I18n::normalizeTag((string) $defaultTag) !== '' ? I18n::normalizeTag((string) $defaultTag) : 'zh-CN';

        $q = I18n::normalizeTag((string) $queryLang);
        if ($q !== '') {
            return [$q, true]; // 手动选择 → 写 cookie
        }

        $c = I18n::normalizeTag((string) $cookiePref);
        if ($c !== '') {
            return [$c, false]; // cookie 优先
        }

        $a = I18n::normalizeTag(I18n::firstAccept((string) $acceptLanguage));
        if ($a !== '') {
            return [$a, true]; // 首访自动默认 → 写 cookie（记住选择）
        }

        return [$default, false];
    }

    private static function firstAccept(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        $first = explode(',', $raw)[0];
        $first = preg_split('/;\s*q=/', $first)[0];
        return trim($first);
    }

    /** 写 lang_pref cookie（白名单 tag），仿 Context::bucket 的写法规则 */
    public static function writePrefCookie(string $tag): void
    {
        $t = self::normalizeTag($tag);
        if ($t === '' || headers_sent()) {
            return;
        }
        setcookie('lang_pref', $t, [
            'expires' => time() + 31536000,
            'path' => '/',
            'samesite' => 'Lax',
            'secure' => str_starts_with((string) (Env::get('APP_URL') ?? ''), 'https://'),
            'httponly' => true,
        ]);
    }

    /** 语言前缀：/ja/… 仅当 tag ∈ $siteLangs 且剩余路径非空时消费；保留前缀永不消费 */
    public static function routeLang(array $siteLangs, string $path): ?string
    {
        $reserved = ['r', 'go', 'preview', '_e', 'dl', 'rp', 'media', 'assets', 'admin', 'api', 'mcp', 'docs', 'login', 'logout', 'register', 'onboarding', 'sitemap'];
        $parts = explode('/', trim($path, '/'));
        $tag = I18n::normalizeTag((string) ($parts[0] ?? ''));
        if ($tag === '') {
            return null;
        }
        if (in_array(strtolower($parts[0]), $reserved, true)) {
            return null;
        }
        $langs = array_map('strtolower', $siteLangs);
        if (!in_array($tag, $langs, true)) {
            return null;
        }
        $rest = array_slice($parts, 1);
        if (count($rest) === 0 || (count($rest) === 1 && $rest[0] === '')) {
            return null; // 无剩余路径不消费
        }
        return $tag;
    }

    /**
     * 按语言选条目版本：命中该 lang 版 → 回落站点默认版（locale IS NULL）→ 回落该 slug 任意已发布版。
     * 默认版约定 locale 为 NULL（见 Entries::create），语言版为对应 tag。
     */
    public static function pickEntryVersion(string $siteId, string $collectionSlug, string $slug, string $lang, ?string $defaultTag = null): ?array
    {
        $col = null;
        foreach (Collections::listOf($siteId) as $c) {
            if ((string) $c['slug'] === $collectionSlug) {
                $col = $c;
                break;
            }
        }
        if ($col === null) {
            return null;
        }
        $colId = (string) $col['id'];

        $byLocale = static function (string $locale) use ($siteId, $colId, $slug): ?array {
            $q = $locale === ''
                ? 'SELECT * FROM entries WHERE site_id=? AND collection_id=? AND slug=? AND locale IS NULL AND status=? AND deleted_at IS NULL LIMIT 1'
                : 'SELECT * FROM entries WHERE site_id=? AND collection_id=? AND slug=? AND lower(locale)=? AND status=? AND deleted_at IS NULL LIMIT 1';
            $args = $locale === '' ? [$siteId, $colId, $slug, 'published'] : [$siteId, $colId, $slug, strtolower($locale), 'published'];
            return Db::one($q, $args);
        };

        $l = I18n::normalizeTag($lang);
        $hit = $l !== '' ? $byLocale($l) : null;
        if ($hit) {
            return \Entries::decorate($hit);
        }
        $def = $byLocale('');
        if ($def) {
            return \Entries::decorate($def);
        }
        // 兜底：该 slug 任意已发布版本（最早创建者优先）
        $any = Db::one(
            'SELECT * FROM entries WHERE site_id=? AND collection_id=? AND slug=? AND status=? AND deleted_at IS NULL ORDER BY created_at ASC LIMIT 1',
            [$siteId, $colId, $slug, 'published']
        );
        return $any === null ? null : \Entries::decorate($any);
    }

    /** hreflang：该 slug 有 ≥2 个已发布语言版本时出 alternate + x-default，否则 [] */
    public static function hreflang(string $siteId, string $collectionSlug, string $slug, string $baseUrl, ?string $defaultTag = null): array
    {
        $col = null;
        foreach (Collections::listOf($siteId) as $c) {
            if ((string) $c['slug'] === $collectionSlug) {
                $col = $c;
                break;
            }
        }
        if ($col === null) {
            return [];
        }
        $rows = Db::all(
            'SELECT lower(locale) AS locale FROM entries WHERE site_id=? AND collection_id=? AND slug=? AND status=? AND deleted_at IS NULL',
            [$siteId, (string) $col['id'], $slug, 'published']
        );
        $versions = [];
        foreach ($rows as $r) {
            $k = (string) ($r['locale'] ?? '');
            $k = $k === '' ? (I18n::normalizeTag((string) $defaultTag) !== '' ? I18n::normalizeTag((string) $defaultTag) : 'default') : $k;
            if (!isset($versions[$k])) {
                $versions[$k] = true;
            }
        }
        if (count($versions) < 2) {
            return [];
        }
        $out = [];
        foreach (array_keys($versions) as $k) {
            $isDefault = $k === (string) $defaultTag || $k === 'default';
            // 默认版走裸路径，其它语言版走 /{lang}/{slug} 前缀路径（与前台路由一致）
            $url = $isDefault ? '/' . $slug : '/' . $k . '/' . $slug;
            $out[] = ['lang' => $k, 'href' => $baseUrl . $url, 'xDefault' => $isDefault];
        }
        return $out;
    }

    /**
     * 按语言选媒体版本：命中该 lang 媒体版（locale）→ 回落默认版（locale IS NULL）→ 回落该 key 任意 ready 版。
     * 与 pickEntryVersion 同构（回落链一致）。默认版约定 locale 为 NULL。
     *
     * @return array|null media 行（含 locale/filename 等），无匹配返回 null
     */
    public static function pickMediaVersion(string $siteId, string $key, string $lang, ?string $defaultTag = null): ?array
    {
        $byLocale = static function (string $locale) use ($siteId, $key): ?array {
            if ($locale === '') {
                return Db::one(
                    'SELECT * FROM media WHERE site_id=? AND key=? AND locale IS NULL AND status=? LIMIT 1',
                    [$siteId, $key, 'ready']
                );
            }
            return Db::one(
                'SELECT * FROM media WHERE site_id=? AND key=? AND lower(locale)=? AND status=? LIMIT 1',
                [$siteId, $key, strtolower($locale), 'ready']
            );
        };

        $l = self::normalizeTag($lang);
        $hit = $l !== '' ? $byLocale($l) : null;
        if ($hit) {
            return $hit;
        }
        $def = $byLocale('');
        if ($def) {
            return $def;
        }
        // 兜底：该 key 任意 ready 版（最早创建优先）
        return Db::one(
            'SELECT * FROM media WHERE site_id=? AND key=? AND status=? ORDER BY created_at ASC LIMIT 1',
            [$siteId, $key, 'ready']
        );
    }
}
