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
        $out = self::build($site, $path);
        Res::securityHeaders();
        Res::html($out['html'], $out['status']);
    }

    /**
     * 生成前台 HTML，供正常访问与模板预览共用。
     * @param ?array $template 预览时传入临时模板，覆盖站点当前生效模板
     * @return array{status:int,html:string}
     */
    public static function build(array $site, string $path, ?array $template = null): array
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
            // 根路径：后台指定过首页就用那条页面，没指定才回落到文章列表
            $home = Home::get($siteId);
            if ($home !== null) {
                $view = 'page';
                $entry = $home['entry'];
                $activeCollection = $home['collection'];
            }
            $posts = [];
            if ($home === null && isset($collectionMap['posts'])) {
                foreach (Entries::publicList($siteId, $collectionMap['posts'], 20, 0) as $p) {
                    $p['collection_slug'] = 'posts';
                    $posts[] = $p;
                }
            }
        } else {
            // 未知路径：先按 pages 集合 slug 兜底，再按各集合自己配置的 URL 模板匹配
            $slug = trim($path, '/');
            $hitAny = false;
            if (isset($collectionMap['pages']) && !str_contains($slug, '/')) {
                $found = Entries::publicFind($siteId, $collectionMap['pages'], $slug);
                if ($found) {
                    $view = 'page';
                    $entry = $found;
                    $activeCollection = $collectionMap['pages'];
                    $hitAny = true;
                }
            }
            if (!$hitAny) {
                foreach ($collectionMap as $c) {
                    $pattern = (string) ($c['url_pattern'] ?? '');
                    if ($pattern === '' || !str_contains($pattern, '{slug}')) {
                        continue;
                    }
                    $regex = '#^' . str_replace('\\{slug\\}', '([^/]+)', preg_quote($pattern, '#')) . '/?$#';
                    if (!preg_match($regex, $path, $m2)) {
                        continue;
                    }
                    $found = Entries::publicFind($siteId, $c, rawurldecode($m2[1]));
                    if ($found) {
                        $view = 'page';
                        $entry = $found;
                        $activeCollection = $c;
                        break;
                    }
                }
            }
        }

        if ($view !== 'list' && !$entry) {
            return [
                'status' => 404,
                'html' => '<!doctype html><meta charset="utf-8"><title>404</title>'
                    . '<h1>404</h1><p>这个页面不存在或还没发布。</p><p><a href="/">回首页</a></p>',
            ];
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

        $theme = $template ?? Templates::active($siteId);
        $themeCss = Templates::css($theme['tokens'] ?? [], (string) ($theme['css'] ?? ''));

        $html = Views::render('site', [
            'site' => $site,
            'view' => $view,
            'posts' => $posts,
            'entry' => $entry,
            'seo' => $seo,
            'menu' => $menu,
            'theme' => $theme,
            'theme_css' => $themeCss,
        ]);

        return ['status' => 200, 'html' => $html];
    }

    /** 前台埋点：POST /_e */
    public static function collect(array $site): void
    {
        $in = Req::body();
        Analytics::collect($in, (string) $site['id']);
        Res::json([]);
    }
}
