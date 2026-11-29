<?php
declare(strict_types=1);

/**
 * 前台站点渲染：按 Host 定位站点，走 Astro 侧同构的 SSR 模板（views/site.php）。
 * 后端地址、对象存储 endpoint 一律不出现在 HTML 里。
 */
final class PublicSite
{
    /** @param array $site 由 SiteContext::byHost 解析出的站点 */
    public static function render(array $site, string $path): void
    {
        $siteId = (string) $site['id'];
        $settings = Settings::all($siteId);
        $collectionMap = [];
        foreach (Collections::listOf($siteId) as $c) {
            $collectionMap[(string) $c['slug']] = $c;
        }

        $view = 'list';
        $entry = null;
        $posts = [];
        $activeCollection = null;

        if (preg_match('#^/post/([^/]+)/?$#', $path, $m)) {
            $view = 'post';
            $activeCollection = $collectionMap['posts'] ?? null;
            if ($activeCollection) {
                $entry = Entries::publicFind($siteId, $activeCollection, rawurldecode($m[1]));
            }
        } elseif (preg_match('#^/p/([^/]+)/?$#', $path, $m)) {
            $view = 'page';
            $activeCollection = $collectionMap['pages'] ?? null;
            if ($activeCollection) {
                $entry = Entries::publicFind($siteId, $activeCollection, rawurldecode($m[1]));
            }
        } elseif ($path === '/' || $path === '') {
            $posts = [];
            if (isset($collectionMap['posts'])) {
                foreach (Entries::publicList($siteId, $collectionMap['posts'], 20, 0) as $p) {
                    $p['collection_slug'] = 'posts';
                    $posts[] = $p;
                }
            }
        } else {
            // 未知路径：尝试把第一段当页面 slug 找
            $slug = trim($path, '/');
            if (isset($collectionMap['pages']) && !str_contains($slug, '/')) {
                $found = Entries::publicFind($siteId, $collectionMap['pages'], $slug);
                if ($found) {
                    $view = 'page';
                    $entry = $found;
                    $activeCollection = $collectionMap['pages'];
                }
            }
        }

        if ($view !== 'list' && !$entry) {
            http_response_code(404);
            Res::securityHeaders();
            Res::html('<h1>404</h1><p>这个页面不存在或还没发布。</p><p><a href="/">回首页</a></p>', 404);
        }

        if ($view === 'list' && !isset($collectionMap['posts'])) {
            // 站点还没有 posts 集合，主页仍可渲染空态
            $posts = [];
        }

        $pages = [];
        if (isset($collectionMap['pages'])) {
            $pages = array_map(function (array $p): array {
                $p['collection_slug'] = 'pages';
                return $p;
            }, Entries::publicList($siteId, $collectionMap['pages'], 9, 0));
        }

        $seo = Render::seo($site, $settings, $entry, (string) ($activeCollection['slug'] ?? ''));
        $menu = Render::menu($site, $pages);

        $html = Views::render('site', [
            'site' => $site,
            'view' => $view,
            'posts' => $posts,
            'entry' => $entry,
            'seo' => $seo,
            'menu' => $menu,
        ]);

        Res::securityHeaders();
        Res::html($html, 200);
    }

    /** 前台埋点：POST /_e */
    public static function collect(array $site): void
    {
        $in = Req::body();
        Analytics::collect($in, (string) $site['id']);
        Res::json([]);
    }
}
