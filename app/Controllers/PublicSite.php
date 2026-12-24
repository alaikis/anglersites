<?php
declare(strict_types=1);

require_once __DIR__ . '/../ElementTemplates.php';
require_once __DIR__ . '/../ElementRenderer.php';

/**
 * 前台站点渲染：按 Host 定位站点，走 Astro 侧同构的 SSR 模板（views/site.php）。
 * 后端地址、对象存储 endpoint 一律不出现在 HTML 里。
 */
final class PublicSite
{
    /** @param array $site 由 SiteContext::byHost 解析出的站点 */
    private static bool $previewBuild = false;

    public static function render(array $site, string $path, bool $preview = false, ?string $lang = null): void
    {
        // SEO 站点维度：sitemap.xml / robots.txt（免登录，按 Host 定位站点）
        if (!$preview && ($path === '/sitemap.xml' || $path === '/robots.txt')) {
            if ($path === '/sitemap.xml') {
                header('Content-Type: application/xml; charset=utf-8');
                echo Render::sitemap($site);
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                echo Render::robots($site);
            }
            exit;
        }
        if ($preview) {
            // 管理员测试面板：带签名时按模拟访客覆盖上下文（未带签名则等同本人真实上下文）
            Preview::attach($site);
            self::$previewBuild = true;
        }
        if (!$preview) {
            // 站点级合规门禁：分级 × 部署模式 × 地理规则，先于任何内容渲染
            $d = Gate::forSite($site);
            if ($d['decision'] !== 'allow' && !Gate::hasPass($site, $d)) {
                Res::securityHeaders();
                Gate::respond($site, $d, $path);
            }
            // 真实访客访问计一次；预览与后台不记，避免脏数据
            self::track($site, $path);
        }
        // 分类归档页：/t/{taxonomy}/{slug}
        if (preg_match('#^/t/([a-z]+)/([^/]+)/?$#', $path, $tm)) {
            $out = self::archive($site, (string) $tm[1], rawurldecode((string) $tm[2]));
            Res::securityHeaders();
            Res::html($out['html'], $out['status']);
        }
        // 合规页面：/privacy /terms /cookies（站点级，正文存 settings.privacy_page / terms_page / cookie_page）
        // settings 未配置时回落到已发布的 pages 条目（slug=privacy/terms/cookies），让智能体经 MCP 建的政策页可用
        $compPath = rtrim($path, '/');
        if (!$preview && in_array($compPath, ['/privacy', '/terms', '/cookies'], true)) {
            $siteId = (string) $site['id'];
            $settings = Settings::all($siteId);
            $key = $compPath === '/privacy' ? 'privacy_page' : 'terms_page';
            if (trim((string) ($settings[$key] ?? '')) !== '') {
                self::compliancePage($site, $compPath);
                return;
            }
            $pagesCol = null;
            foreach (Collections::listOf($siteId) as $c) {
                if ((string) $c['slug'] === 'pages') {
                    $pagesCol = $c;
                    break;
                }
            }
            $entry = $pagesCol !== null ? Entries::publicFind($siteId, $pagesCol, trim($compPath, '/')) : null;
            if ($entry !== null) {
                $out = self::build($site, $compPath, null, $lang);
                $out['html'] = Shortcodes::render($out['html'], $site);
                Res::securityHeaders();
                Res::html($out['html'], $out['status']);
                return;
            }
            Res::securityHeaders();
            Res::html('该站点尚未设置' . ($compPath === '/privacy' ? '隐私政策' : '服务条款') . '。', 404);
            return;
        }
        // 站内搜索：/search?q=keyword
        if ($path === '/search' && !$preview) {
            $q = trim((string) (Req::query('q') ?? ''));
            $siteId = (string) $site['id'];
            $entries = \Search::entries($siteId, $q, 30);
            $media = \Search::media($siteId, $q, 20);
            $html = Views::render('search', [
                'site' => $site,
                'q' => $q,
                'entries' => $entries,
                'media' => $media,
                'fts' => \Search::ftsAvailable(),
            ]);
            Res::securityHeaders();
            Res::html($html, 200);
            return;
        }
        $out = self::build($site, $path, null, $lang);
        self::$previewBuild = false;
        $out['html'] = Shortcodes::render($out['html'], $site);
        if ($preview && Preview::isActive()) {
            $out['html'] = Preview::injectAll($out['html'], $site, $path);
        }
        Res::securityHeaders();
        Res::html($out['html'], $out['status']);
    }

    public static function renderInTenant(array $tenant, string $path): void
    {
        $tenantId = (string) $tenant['id'];
        $sites = Tenants::sitesOf($tenantId);
        if ($sites === []) {
            Res::securityHeaders();
            Res::html('该租户下暂无可用站点', 404);
            return;
        }
        // path 形如 /p/{slug} 或 /t/{taxonomy}/{slug} 或 /{site_slug}/...
        // 简化：取租户下第一个 active 站点渲染（多站点租户需站点 slug 前缀，后续可扩展）
        $site = $sites[0];
        // 把租户内的 path（已含 /admin 之外的部分）交给 render（path 不含 /tenant/ 前缀）
        self::render($site, $path === '' ? '/' : $path);
    }

    /** 合规页面：/privacy / /terms（正文存 settings.privacy_page / terms_page，portableText） */
    public static function compliancePage(array $site, string $path): void
    {
        $siteId = (string) $site['id'];
        $settings = Settings::all($siteId);
        $key = match ($path) {
            '/privacy' => 'privacy_page',
            '/terms' => 'terms_page',
            default => 'cookie_page',
        };
        $raw = (string) ($settings[$key] ?? '');
        if (trim($raw) === '') {
            Res::securityHeaders();
            Res::html('该站点尚未设置' . match ($path) {
                '/privacy' => '隐私政策',
                '/terms' => '服务条款',
                default => 'Cookie 政策',
            } . '。', 404);
            return;
        }
        $title = match ($path) {
            '/privacy' => '隐私政策',
            '/terms' => '服务条款',
            default => 'Cookie 政策',
        };
        // 与首页共享 header/footer（views/site.php），内容区只渲染政策标题+正文：
        // 构造合成条目走 page 兜底分支（不套模板 body，不套模板 layout）
        $entry = [
            'site_id' => $siteId,
            'id' => '',
            'slug' => ltrim($path, '/'),
            'data' => ['title' => $title, 'body' => $raw],
        ];
        $pages = [];
        foreach (Collections::listOf($siteId) as $c) {
            if ((string) $c['slug'] === 'pages') {
                $pages = array_map(static function (array $p): array {
                    $p['collection_slug'] = 'pages';
                    return $p;
                }, Entries::publicList($siteId, $c, 9, 0));
                break;
            }
        }
        $theme = Templates::active($siteId);
        $themeCss = Templates::css($theme['tokens'] ?? [], (string) ($theme['css'] ?? ''));
        $seo = Render::seo($site, $settings, $entry, '', [], '', null);
        if (((string) ($settings['indexable'] ?? '1')) === '0') {
            $seo['indexable'] = false;
        }
        $menu = Render::menu($site, $pages);
        $html = Views::render('site', [
            'site' => $site,
            'view' => 'page',
            'posts' => [],
            'entry' => $entry,
            'seo' => $seo,
            'menu' => $menu,
            'theme' => $theme,
            'theme_css' => $themeCss,
            'theme_body' => '',
            'langs' => [],
            'lang' => null,
            'path' => $path,
        ]);
        Res::securityHeaders();
        Res::html($html, 200);
    }

    /**
     * 生成前台 HTML，供正常访问与模板预览共用。
     * @param ?array $template 预览时传入临时模板，覆盖站点当前生效模板
     * @return array{status:int,html:string}
     */
    public static function build(array $site, string $path, ?array $template = null, ?string $lang = null): array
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

        // 首页设计（page_designs.slug=home，已发布）：首页的新模型，不再依赖模板 body / 首页条目
        $homeDesign = ($template === null && ($path === '' || $path === '/')) ? PageDesign::home($siteId) : null;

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
        } elseif (preg_match('#^/design/([^/]+)/?$#', $path, $m)) {
            $slug = rawurldecode($m[1]);
            $design = $slug === PageDesign::HOME_SLUG ? null : PageDesign::getBySlug($siteId, $slug);
            if ($design) {
                $doc = json_decode((string) $design['blocks_json'], true) ?: ['sections' => []];
                $designSettings = json_decode((string) $design['settings_json'], true) ?: [];
                $ctx = Context::collect($site);
                $bodyHtml = PageDesign::render($doc, $siteId, $ctx);
                $tokenCss = PageDesign::css($designSettings);
                $noindex = !empty($designSettings['noindex']);
                $title = Str::h($design['name'] ?: $design['slug']);
                $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
                    . ($noindex ? '<meta name="robots" content="noindex">' : '')
                    . '<title>' . $title . '</title>'
                    . ($tokenCss !== '' ? '<style>' . $tokenCss . '</style>' : '')
                    . '<link rel="stylesheet" href="' . Str::asset('/assets/app.css') . '">'
                    . '</head><body>' . $bodyHtml . '</body></html>';
                // 扩展点：整页 HTML（最后一个参数里的 site/entry/path 供扩展判断）
        $html = (string) Hooks::filter('page.html', $html, ['site' => $site, 'entry' => $entry ?? null, 'path' => $path]);

        return ['status' => 200, 'html' => $html];
            }
            return self::notFoundResponse($site, $lang, '页面不存在。', null, true, $template === null);
        } elseif ($path === '/' || $path === '') {
            if ($homeDesign !== null) {
                // 首页设计接管首页：不读首页条目、不列文章
                $posts = [];
            } else {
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

        // 还没命中任何页面/集合：试试 slug 路由（可绑定响应槽、媒体资产、跳转或内联 HTML）。
        // 页面与集合优先，保证老链接和存档不受影响；模板预览模式下不接管。
        if ($template === null && $view === 'list' && $entry === null && $path !== '/' && $path !== '') {
            $maybeSlug = trim($path, '/');
            if ($maybeSlug !== '' && !str_contains($maybeSlug, '/') && Routes::bySlug($siteId, $maybeSlug) !== null) {
                Routes::dispatch($site, $maybeSlug);
            }
        }

        $ctx = self::context($settings, $template !== null);

        if ($view !== 'list' && !$entry) {
            return self::notFoundResponse($site, $lang, '这个页面不存在或还没发布。', $ctx, true, $template === null);
        }

        // 多语言：指定语言时按 slug 重选该语言版本的条目（命中→默认(NULL)→唯一兜底）。
        // 未配置语言 / $lang 为空时不触发，旧站点零变化。
        if ($lang !== null && $entry !== null && $activeCollection !== null) {
            $colSlug = (string) ($activeCollection['slug'] ?? '');
            $entrySlug = (string) ($entry['slug'] ?? '');
            $picked = I18n::pickEntryVersion($siteId, $colSlug, $entrySlug, $lang, Sites::defaultTag($siteId));
            if ($picked !== null) {
                $entry = $picked;
            }
        }

        // 条目级草稿预览：编辑器的 iframe 预览会带 ?entry_preview={id}，
        // 让 /preview/{site}/{path} 读到正在编辑的草稿（而非 404），所见即所得。
        // 仅预览模式生效（render() 走 /preview/ 路由时置位）；条目不存在时静默回落到正常解析。
        $evId = trim((string) (Req::query('entry_preview') ?? ''));
        if (self::$previewBuild && $evId !== '') {
            $draft = null;
            try {
                $draft = Entries::get($siteId, $evId);
            } catch (Throwable) {
                $draft = null;
            }
            if ($draft !== null && (string) ($draft['site_id'] ?? '') === $siteId) {
                // 草稿态优先：draft 有改动用 draft，否则用已发布 data，保证编辑器「所见即所得」
                $draftData = is_array($draft['draft'] ?? null) ? $draft['draft'] : [];
                $pubData = is_array($draft['data'] ?? null) ? $draft['data'] : [];
                if (json_encode($draftData) !== json_encode($pubData) && $draftData !== []) {
                    $draft['data'] = $draftData;
                }
                $dc = $activeCollection !== null ? $activeCollection : null;
                if ($dc === null) {
                    foreach ($collectionMap as $cc) {
                        if ((string) $cc['id'] === (string) ($draft['collection_id'] ?? '')) {
                            $dc = $cc;
                            break;
                        }
                    }
                }
                $view = 'page';
                $activeCollection = $dc;
                $entry = $draft;
            }
        }

        // 条目级合规门禁：条目评级（继承站点）+ 条目级地理规则。预览（$template !== null）不拦。
        if ($template === null && $entry) {
            $d = Gate::forEntry($site, $entry);
            if ($d['decision'] !== 'allow' && !Gate::hasPass($site, $d)) {
                ComplianceLog::record($site, $d, (string) $entry['id'], $path);
                return ['status' => $d['status'], 'html' => Gate::page($site, $d)];
            }
        }

        if ($view === 'list' && !isset($collectionMap['posts'])) {
            // 站点还没有 posts 集合，主页仍可渲染空态
            $posts = [];
        }

        // 条件变体（合规门禁之后）：命中就用变体内容，没命中一个字节都不改。
        // 模板预览 / 后台预览不带 __ctx 时也走真实上下文，但不会写 debug 头。
        // $ctx 已在 404 判定前计算（上下文一次只算一次）。
        if ($entry) {
            [$variant, $from] = Variants::forEntry($siteId, (string) $entry['id'], $ctx);
            // 预览模式：签名里指定了 variant 就强制用这个分身（不看条件），方便看分身效果
            if (self::$previewBuild) {
                $forcedVid = trim((string) (Preview::overrides()['variant'] ?? ''));
                if ($forcedVid !== '') {
                    $forced = Variants::get($siteId, $forcedVid);
                    if ($forced !== null && (string) ($forced['entry_id'] ?? '') === (string) $entry['id']) {
                        $variant = $forced;
                        $from = 'variant';
                    }
                }
            }
            if ($variant !== null) {
                Variants::bump((string) $variant['id']);
                $entry = Variants::apply($entry, $variant);
            }
            // 访问日志：这次访客拿到的是本体还是内容变体、命中哪个受众条件组
            Analytics::attachDecision($siteId, $variant !== null
                ? Analytics::variantMeta($variant, 'variant')
                : ['variant_role' => 'origin', 'variant_source' => 'none', 'rule_text' => '未命中内容变体，用本体']);
            if ($template === null && !headers_sent()) {
                header('X-Variant: ' . ($variant !== null ? (string) $variant['id'] : 'none'));
                header('X-Variant-Source: ' . $from);
            }
        }

        $pages = [];
        if (isset($collectionMap['pages'])) {
            $pages = array_map(function (array $p): array {
                $p['collection_slug'] = 'pages';
                return $p;
            }, Entries::publicList($siteId, $collectionMap['pages'], 9, 0));
        }

            $seo = Render::seo($site, $settings, $entry, (string) ($activeCollection['slug'] ?? ''), (array) ($entry['seo'] ?? []), (string) ($activeCollection['url_pattern'] ?? ''), $lang);
        $menu = Render::menu($site, $pages);

        $theme = $template ?? Templates::active($siteId);
        $themeCss = Templates::css($theme['tokens'] ?? [], (string) ($theme['css'] ?? ''));
        $siteTokensCss = DesignTokens::css(DesignTokens::resolve($siteId, [], $theme['tokens'] ?? []));
        if ($siteTokensCss !== '') {
            $themeCss .= "\n" . $siteTokensCss;
        }

        // 主题模板（element_templates kind=theme）上下文：页面类型/集合/条目/语言/访客条件
        $language = self::themeLanguage($lang, $ctx);
        $entrySlug = $entry !== null ? (string) ($entry['slug'] ?? '') : '';
        $collectionSlug = $activeCollection !== null ? (string) ($activeCollection['slug'] ?? '') : '';
        if ($path === '' || $path === '/') {
            $pageType = 'front';
        } elseif ($view === 'post') {
            $pageType = 'post';
        } elseif ($view === 'page') {
            $pageType = 'page';
        } else {
            $pageType = 'archive';
        }
        $themeBase = [
            'siteId' => $siteId,
            'page_type' => $pageType,
            'collection_slug' => $collectionSlug,
            'entry_slug' => $entrySlug,
            'language' => $language,
            'ctx' => $ctx,
        ];
        $headerHtml = '';
        $footerHtml = '';
        if ($template === null) {
            $headerTpl = self::resolveThemePart($siteId, 'header', $themeBase);
            if ($headerTpl !== null) {
                $headerHtml = self::renderElementTemplate($site, $headerTpl, [
                    'ctx' => $ctx,
                    'entry' => null,
                    'term' => null,
                    'language' => $language,
                ], $theme, 'header');
            }
            $footerTpl = self::resolveThemePart($siteId, 'footer', $themeBase);
            if ($footerTpl !== null) {
                $footerHtml = self::renderElementTemplate($site, $footerTpl, [
                    'ctx' => $ctx,
                    'entry' => null,
                    'term' => null,
                    'language' => $language,
                ], $theme, 'footer');
            }
        }

        // ── 首页（新模型）：独立的整页设计文档（page_designs.slug=home）优先 ──
        // 渲染 section > columns > blocks（16 组件 + when 条件 + 自由画布），全出血铺在
        // 共享的 header/footer 框架里；未配置首页设计时回退旧路径（首页条目 + 模板 body）。
        $bodyFull = false;
        $homeDesignDoc = null;
        $homeDesignSettings = [];
        if ($homeDesign !== null) {
            $homeDesignDoc = json_decode((string) $homeDesign['blocks_json'], true);
            $homeDesignDoc = is_array($homeDesignDoc) ? $homeDesignDoc : ['sections' => []];
            $homeDesignSettings = json_decode((string) $homeDesign['settings_json'], true);
            $homeDesignSettings = is_array($homeDesignSettings) ? $homeDesignSettings : [];
        }

        // 分身的合并顺序是固定的：entry → block → tag。
        // entry / block 上面已经合进 $entry 了；tag 分身在这里展开标签时现场解析，互不打架。
        // 模板 body 是首页落地页骨架（hero/features/CTA 等），只属于首页和模板预览；
        // 其他页面（政策页 / 通用页 / 文章详情）只渲染条目内容，与首页共享 site.php 的 header/footer。
        $themeBody = '';
        if ($homeDesignDoc !== null) {
            $themeBody = PageDesign::render($homeDesignDoc, $siteId, $ctx);
            $bodyFull = $themeBody !== '';
            $designCss = PageDesign::css($homeDesignSettings);
            if ($designCss !== '') {
                $themeCss .= "\n" . $designCss;
            }
            // 首页设计：SEO 按站点级首页（canonical /）计算，noindex 由设计设置控制
            $seo = Render::seo($site, $settings, null, '', [], '', $lang);
            if (!empty($homeDesignSettings['noindex'])) {
                $seo['indexable'] = false;
            }
        } else {
            $themeBodyTpl = null;
            $bodyPart = $view === 'post' ? 'single' : (($view === 'page' || $path === '' || $path === '/') ? 'page' : 'archive');
            if ($template === null) {
                $themeBodyTpl = self::resolveThemePart($siteId, $bodyPart, $themeBase);
            }
            if ($themeBodyTpl !== null) {
                $themeBody = self::renderElementTemplate($site, $themeBodyTpl, [
                    'ctx' => $ctx,
                    'entry' => $entry,
                    'term' => null,
                    'language' => $language,
                ], $theme, $bodyPart);
                $bodyFull = trim($themeBody) !== '';
                if (!empty($themeBodyTpl['settings']['noindex'])) {
                    $seo['indexable'] = false;
                }
            }
            if (trim($themeBody) === '') {
                $bodySource = trim((string) ($theme['body'] ?? ''));
                $isHome = ($path === '' || $path === '/');
                if ($bodySource !== '' && ($isHome || $template !== null)) {
                    $viewerLocale = (string) ($ctx['language'] ?? '');
                    $themeBody = TemplateTags::renderBody(
                        $bodySource,
                        $site,
                        $ctx,
                        $entry,
                        null,
                        $theme['tokens'] ?? [],
                        $viewerLocale
                    );
                }
            }
        }

        // 多语言切换器数据源：站点注册语言优先；未注册时回落到页面条目的实际语言集合
        $langs = array_map(static fn(array $r): string => (string) $r['tag'], Sites::languages($siteId));
        if (count($langs) < 2) {
            $pagesCol = null;
            foreach (Collections::listOf($siteId) as $c) {
                if ((string) $c['slug'] === 'pages') {
                    $pagesCol = $c;
                    break;
                }
            }
            if ($pagesCol !== null) {
                $rows = Db::all(
                    'SELECT DISTINCT lower(locale) AS locale FROM entries WHERE site_id = ? AND collection_id = ? AND status = ? AND deleted_at IS NULL AND locale IS NOT NULL AND locale != ?',
                    [$siteId, (string) $pagesCol['id'], 'published', '']
                );
                $langs = array_values(array_unique(array_merge($langs, array_map(static fn(array $r): string => (string) $r['locale'], $rows))));
            }
        }

        $html = Views::render('site', [
            'site' => $site,
            'view' => $view,
            'posts' => $posts,
            'entry' => $entry,
            'seo' => $seo,
            'menu' => $menu,
            'theme' => $theme,
            'theme_css' => $themeCss,
            'theme_body' => $themeBody,
            'body_full' => $bodyFull,
            'header_html' => $headerHtml,
            'footer_html' => $footerHtml,
            'langs' => $langs,
            'lang' => $lang,
            'path' => $path,
        ]);

        // 扩展点：整页 HTML（最后一个参数里的 site/entry/path 供扩展判断）
        $html = (string) Hooks::filter('page.html', $html, ['site' => $site, 'entry' => $entry ?? null, 'path' => $path]);

        return ['status' => 200, 'html' => $html];
    }

    /** 前台埋点：POST /_e */
    public static function collect(array $site): void
    {
        $in = Req::body();
        Analytics::collect($in, (string) $site['id']);
        Res::json([]);
    }

    /**
     * 交互信标：POST /_c（点击 / 滚动 / 停留）
     *
     * 无 PII：只有归一化坐标、元素 id/类型、路径、会话哈希；30 天保留。
     * 门控：站点 heat_tracking_enabled 默认开；显式置 0 关闭。
     */
    public static function collectInteraction(array $site): void
    {
        $siteId = (string) $site['id'];
        if ((string) (Settings::all($siteId)['heat_tracking_enabled'] ?? '1') === '0') {
            Res::json(['ok' => false, 'error' => 'heat_tracking_disabled']);
            return;
        }
        $in = Req::body();
        Analytics::recordInteraction($in, $siteId);
        Res::json(['ok' => true]);
    }

    /**
     * 服务端埋点：真实请求直接记账，不依赖前端 JS 是否被拦。
     *
     * 只做统计，不参与任何内容判定（合规红线：机器判定不出现在分流条件里）。
     * 后台预览、静态资源、健康检查一律不记。
     */
    private static function track(array $site, string $path): void
    {
        if ((string) (Env::get('ANALYTICS_TRACK') ?? '1') === '0') {
            return;
        }
        if (preg_match('#^/(assets|healthz|favicon\.ico)#', $path) === 1) {
            return;
        }
        try {
            Analytics::collect([
                'path' => $path,
                'status' => 200,
                'referrer' => (string) ($_SERVER['HTTP_REFERER'] ?? ''),
                'utm_source' => (string) ($_GET['utm_source'] ?? ''),
            ], (string) $site['id']);
        } catch (Throwable $e) {
            Log::error('analytics_track_failed', ['msg' => $e->getMessage()]);
        }
    }

    /**
     * 请求上下文。用真实请求算，一次算一次。
     * 后台预览可以带 ?__ctx=device=mobile&country=ES 做沙箱覆盖——只在前台之外生效，
     * 外面的人改 URL 也改不了真实上下文。
     */
    private static function context(array $settings, bool $sandbox): array
    {
        $ctx = Context::collect(['timezone' => (string) ($settings['timezone'] ?? '')]);
        if (!$sandbox) {
            return $ctx;
        }
        $raw = $_GET['__ctx'] ?? '';
        if (!is_string($raw) || trim($raw) === '') {
            return $ctx;
        }
        $allowed = Context::FIELDS;
        foreach (preg_split('/[&,;]+/', $raw) ?: [] as $pair) {
            $pair = trim($pair);
            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $pair, 2);
            $k = trim($k);
            $v = substr(trim($v), 0, 100);
            if (!in_array($k, $allowed, true)) {
                continue;
            }
            $ctx[$k] = $k === 'day_of_week' ? (int) $v : $v;
        }
        Context::preset($ctx);
        return $ctx;
    }

    /** 分类归档页：极简干净，够用就行 */
    public static function archive(array $site, string $tax, string $slug): array
    {
        $siteId = (string) $site['id'];
        $term = Taxonomy::bySlug($siteId, $tax, $slug);
        if ($term === null || (string) $term['status'] !== 'active') {
            return self::notFoundResponse($site, null, '这个分类不存在或还没公开。', null, false, true);
        }

        // 主题归档模板（element_templates kind=theme type=archive）：命中即替换归档主体；未命中回落旧逻辑
        $archCtx = self::context([], false);
        $archLanguage = self::themeLanguage(null, $archCtx);
        $theme = Templates::active($siteId);
        $archTpl = self::resolveThemePart($siteId, 'archive', [
            'siteId' => $siteId,
            'page_type' => 'archive',
            'collection_slug' => '',
            'entry_slug' => '',
            'language' => $archLanguage,
            'ctx' => $archCtx,
        ]);
        if ($archTpl !== null) {
            $inner = self::renderElementTemplate($site, $archTpl, [
                'ctx' => $archCtx,
                'entry' => null,
                'term' => $term,
                'language' => $archLanguage,
            ], $theme, 'archive');
            if (trim($inner) !== '') {
                $archThemeCss = Templates::css($theme['tokens'] ?? [], (string) ($theme['css'] ?? ''));
                $archTokensCss = DesignTokens::css(DesignTokens::resolve($siteId, $archTpl['settings'] ?? [], $theme['tokens'] ?? []));
                $siteName = Str::h((string) ($site['name'] ?? ''));
                $termName = Str::h((string) $term['name']);
                $desc = (string) ($term['description'] ?? '');
                $html = '<!doctype html><html lang="' . Str::h($archLanguage !== '' ? $archLanguage : 'zh') . '"><head><meta charset="utf-8">'
                    . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                    . '<title>' . $termName . ($siteName !== '' ? ' · ' . $siteName : '') . '</title>'
                    . '<meta name="description" content="' . Str::h($desc !== '' ? $desc : $termName) . '">'
                    . '<link rel="canonical" href="/t/' . rawurlencode(Taxonomy::taxonomy($tax)) . '/' . rawurlencode((string) $term['slug']) . '">'
                    . ($archThemeCss !== '' ? '<style id="theme-css">' . $archThemeCss . '</style>' : '')
                    . ($archTokensCss !== '' ? '<style>' . $archTokensCss . '</style>' : '')
                    . '<link rel="stylesheet" href="' . Str::asset('/assets/app.css') . '">'
                    . '</head><body>' . $inner . '</body></html>';
                // 扩展点：整页 HTML（最后一个参数里的 site/entry/path 供扩展判断）
        $html = (string) Hooks::filter('page.html', $html, ['site' => $site, 'entry' => $entry ?? null, 'path' => $path]);

        return ['status' => 200, 'html' => $html];
            }
        }

        // 归档页也吃自定义模板：模板源有 body 就整块用它，term 上下文让 [[field:title]] 落在分类名上
        $bodySource = trim((string) ($theme['body'] ?? ''));
        if ($bodySource !== '') {
            $archCtx = self::context([], false);
            $inner = TemplateTags::renderBody(
                $bodySource,
                $site,
                $archCtx,
                null,
                $term,
                $theme['tokens'] ?? [],
                (string) ($archCtx['language'] ?? '')
            );
            $siteName = Str::h((string) ($site['name'] ?? ''));
            $termName = Str::h((string) $term['name']);
            $desc = (string) ($term['description'] ?? '');
            return [
                'status' => 200,
                'html' => '<!doctype html><html lang="zh"><head><meta charset="utf-8">'
                    . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                    . '<title>' . $termName . ($siteName !== '' ? ' · ' . $siteName : '') . '</title>'
                    . '<meta name="description" content="' . Str::h($desc !== '' ? $desc : $termName) . '">'
                    . '<link rel="canonical" href="/t/' . rawurlencode(Taxonomy::taxonomy($tax)) . '/' . rawurlencode((string) $term['slug']) . '">'
                    . '<style id="theme-css">' . Templates::css($theme['tokens'] ?? [], (string) ($theme['css'] ?? '')) . '</style>'
                    . '<style>body{margin:0;font:16px/1.7 -apple-system,Segoe UI,Helvetica,Arial,sans-serif}.site-body{max-width:760px;margin:40px auto;padding:0 24px}</style>'
                    . '</head><body><main class="site-body">' . $inner . '</main></body></html>',
            ];
        }
        $entries = Taxonomy::entriesOf($siteId, (string) $term['id'], 50, 0);
        $items = '';
        foreach ($entries as $e) {
            $data = json_decode((string) $e['data_json'], true);
            $title = (string) (is_array($data) ? ($data['title'] ?? '') : '');
            $title = $title !== '' ? $title : (string) $e['slug'];
            $pattern = (string) ($e['collection_pattern'] ?? '');
            $eslug = (string) $e['slug'];
            $href = ($pattern !== '' && str_contains($pattern, '{slug}'))
                ? str_replace('{slug}', rawurlencode($eslug), $pattern)
                : (($e['collection_slug'] ?? '') === 'pages' ? '/p/' . rawurlencode($eslug) : '/post/' . rawurlencode($eslug));
            $sum = (string) (is_array($data) ? ($data['summary'] ?? '') : '');
            $items .= '<li style="margin:0 0 14px"><a href="' . Str::h($href) . '" style="font-size:17px">'
                . Str::h($title) . '</a>'
                . ($sum !== '' ? '<div style="color:#555;font-size:14px;margin-top:4px">' . Str::h($sum) . '</div>' : '')
                . '</li>';
        }
        if ($items === '') {
            $items = '<li style="color:#666">这个分类下还没有公开内容。</li>';
        }
        $siteName = Str::h((string) ($site['name'] ?? ''));
        $termName = Str::h((string) $term['name']);
        $desc = (string) ($term['description'] ?? '');
        $html = '<!doctype html><html lang="zh"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $termName . ($siteName !== '' ? ' · ' . $siteName : '') . '</title>'
            . '<meta name="description" content="' . Str::h($desc !== '' ? $desc : $termName) . '">'
            . '<link rel="canonical" href="/t/' . rawurlencode(Taxonomy::taxonomy($tax)) . '/' . rawurlencode((string) $term['slug']) . '">'
            . '<style>body{font:16px/1.7 -apple-system,Segoe UI,Helvetica,Arial,sans-serif;max-width:760px;margin:40px auto;padding:0 18px;color:#111}a{color:#0a58ca;text-decoration:none}a:hover{text-decoration:underline}</style>'
            . '</head><body><h1 style="font-size:22px">' . Str::h($termName) . '</h1>'
            . ($desc !== '' ? '<p style="color:#555">' . Str::h($desc) . '</p>' : '')
            . '<ul style="list-style:none;padding:0">' . $items . '</ul>'
            . '<p style="margin-top:32px"><a href="/">回首页</a></p></body></html>';
        return ['status' => 200, 'html' => Shortcodes::render($html, $site)];
    }

    /* ---------------- Element 主题模板（header/footer/single/archive/page/404） ---------------- */

    private static function themeLanguage(?string $lang, array $ctx): string
    {
        $language = $lang !== null ? trim($lang) : '';
        if ($language === '') {
            $language = (string) ($ctx['language'] ?? '');
        }
        return strtolower(trim($language));
    }

    private static function resolveThemePart(string $siteId, string $part, array $context): ?array
    {
        try {
            return ElementTemplates::resolveTheme($siteId, $part, $context);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * 用统一渲染器渲染主题模板文档（模板文档不包 .pd-doc，作为页面部件/主体输出）。
     */
    private static function renderElementTemplate(
        array $site,
        array $tpl,
        array $context,
        array $theme,
        string $part = 'page'
    ): string {
        try {
            $siteId = (string) ($site['id'] ?? '');
            $themeTokens = is_array($theme['tokens'] ?? null) ? $theme['tokens'] : [];
            $settings = is_array($tpl['settings'] ?? null) ? $tpl['settings'] : [];
            $renderCtx = [
                'site' => $site,
                'siteId' => $siteId,
                'ctx' => is_array($context['ctx'] ?? null) ? $context['ctx'] : [],
                'entry' => is_array($context['entry'] ?? null) ? $context['entry'] : null,
                'loopItem' => null,
                'term' => is_array($context['term'] ?? null) ? $context['term'] : null,
                'locale' => (string) ($context['language'] ?? ''),
                'tokens' => $themeTokens,
                'docSettings' => $settings,
            ];
            $opts = ['mode' => 'template'];
            if (!empty($settings['tokens'])) {
                $opts['include_tokens_css'] = true;
            }
            return ElementRenderer::render(is_array($tpl['doc'] ?? null) ? $tpl['doc'] : [], $renderCtx, $opts);
        } catch (Throwable $e) {
            Log::error('theme_template_render_failed', ['msg' => $e->getMessage()]);
            return '';
        }
    }

    /**
     * 统一 404 响应：命中已发布的 404 主题模板时输出模板文档（status=404），
     * 未命中/模板不可用时回退旧内置 404 HTML。
     */
    private static function notFoundResponse(
        array $site,
        ?string $lang = null,
        string $message = '这个页面不存在或还没发布。',
        ?array $ctx = null,
        bool $withHomeLink = true,
        bool $useTheme = true
    ): array {
        $siteId = (string) ($site['id'] ?? '');
        $fallback = '<!doctype html><meta charset="utf-8"><title>404</title><h1>404</h1><p>'
            . Str::h($message) . '</p>'
            . ($withHomeLink ? '<p><a href="/">回首页</a></p>' : '');
        if (!$useTheme || $siteId === '') {
            return ['status' => 404, 'html' => $fallback];
        }
        try {
            if ($ctx === null) {
                $settings = Settings::all($siteId);
                $ctx = self::context($settings, false);
            }
            $language = self::themeLanguage($lang, $ctx);
            $theme = Templates::active($siteId);
            $tpl = self::resolveThemePart($siteId, '404', [
                'siteId' => $siteId,
                'page_type' => '404',
                'collection_slug' => '',
                'entry_slug' => '',
                'language' => $language,
                'ctx' => $ctx,
            ]);
            if ($tpl === null) {
                return ['status' => 404, 'html' => $fallback];
            }
            $inner = self::renderElementTemplate($site, $tpl, [
                'ctx' => $ctx,
                'entry' => null,
                'term' => null,
                'language' => $language,
            ], $theme, '404');
            if (trim($inner) === '') {
                return ['status' => 404, 'html' => $fallback];
            }
            $themeCss = Templates::css($theme['tokens'] ?? [], (string) ($theme['css'] ?? ''));
            $tokensCss = DesignTokens::css(DesignTokens::resolve($siteId, $tpl['settings'] ?? [], $theme['tokens'] ?? []));
            $html = '<!doctype html><html lang="' . Str::h($language !== '' ? $language : 'zh') . '"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>404</title>'
                . ($themeCss !== '' ? '<style id="theme-css">' . $themeCss . '</style>' : '')
                . ($tokensCss !== '' ? '<style>' . $tokensCss . '</style>' : '')
                . '<link rel="stylesheet" href="' . Str::asset('/assets/app.css') . '">'
                . '</head><body>' . $inner . '</body></html>';
            return ['status' => 404, 'html' => $html];
        } catch (Throwable $e) {
            return ['status' => 404, 'html' => $fallback];
        }
    }
}
