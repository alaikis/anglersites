<?php
declare(strict_types=1);

require_once __DIR__ . '/ElementDocument.php';
require_once __DIR__ . '/ElementRenderer.php';

/* ============================================================
 * 渲染层：Portable Text → HTML / 摘要 / 站点 SEO 组装
 * 只做输出侧的白名单转义，不执行任何用户脚本
 * ============================================================ */

final class Render
{
    /**
     * 条目正文渲染：先过块级变体，再走 Portable Text。
     *
     * 条目级变体已经在 PublicSite::build() 里合进 $entry['data']，
     * 这里只处理「正文里留了位置、按条件换一块」的情况：
     *   {"type":"variant-slot","ref":"promo-1"}
     * 上下文没命中或者根本没有变体 → 原样输出，一个字节都不改。
     */
    public static function entryBody(array $entry, ?array $ctx = null, bool $allowTemplateLayout = true): string
    {
        // 块编辑器的文档优先：有 _blocks 就用组件渲染，没有就回落到原来的 body
        $blocks = Blocks::documentOf($entry);
        if ($blocks !== []) {
            $ctx ??= Context::collect();
            $siteId = (string) ($entry['site_id'] ?? '');
            $doc = ElementDocument::fromEntryBlocks($blocks);
            $html = ElementRenderer::render($doc, [
                'siteId' => $siteId,
                'site' => null,
                'ctx' => $ctx,
                'entry' => $entry,
                'loopItem' => null,
                'term' => null,
                'locale' => (string) ($entry['locale'] ?? ''),
                'tokens' => null,
            ], ['mode' => 'entry']);
            if (trim($html) !== '') {
                return self::applyLayout($entry, $html, $allowTemplateLayout);
            }
        }
        $body = $entry['data']['body'] ?? '';
        if (!is_array($body)) {
            return self::applyLayout($entry, self::portableToHtml($body), $allowTemplateLayout);
        }
        $siteId = (string) ($entry['site_id'] ?? '');
        $entryId = (string) ($entry['id'] ?? '');
        if ($siteId === '' || $entryId === '') {
            return self::portableToHtml($body);
        }
        $ctx ??= Context::collect();
        $out = [];
        foreach ($body as $block) {
            if (is_array($block) && (string) ($block['type'] ?? '') === 'variant-slot') {
                $ref = (string) ($block['ref'] ?? $block['id'] ?? '');
                if ($ref !== '') {
                    [$v] = Variants::forBlock($siteId, $entryId, $ref, $ctx);
                    if ($v !== null) {
                        $payload = json_decode((string) ($v['payload_json'] ?? '{}'), true);
                        $repl = is_array($payload) ? ($payload['body'] ?? ($payload['text'] ?? '')) : '';
                        if (is_array($repl)) {
                            foreach ($repl as $x) {
                                $out[] = $x;
                            }
                            continue;
                        }
                        if (is_string($repl) && trim($repl) !== '') {
                            $out[] = trim($repl);
                            continue;
                        }
                    }
                }
            }
            $out[] = $block;
        }
        return self::applyLayout($entry, self::portableToHtml($out), $allowTemplateLayout);
    }

    /**
     * 按条目/模板 layout 预设套页面骨架（分栏结构）。
     * layout 来源：条目 data.layout 优先，否则模板 layout，否则 default。
     * $allowTemplateLayout=false 时引脚只认条目自身 data.layout（非首页内容页用：
     * 政策页 / 通用页 / 文章详情不套首页的 hero-split 等骨架）。
     * default = 原样返回（兼容零回归）；其它预设包一层语义化分栏容器。
     */
    private static function applyLayout(array $entry, string $html, bool $allowTemplateLayout = true): string
    {
        $layout = (string) ($entry['data']['layout'] ?? '');
        if ($layout === '' && $allowTemplateLayout) {
            // 取当前生效模板的 layout（经 settings template.active，非 active 列）
            $siteId = (string) ($entry['site_id'] ?? '');
            if ($siteId !== '') {
                $tpl = \Templates::active($siteId);
                $layout = (string) ($tpl['layout'] ?? 'default');
            }
        }
        $layout = \Templates::normalizeLayout($layout);
        if ($layout === 'default') {
            return $html;
        }
        // 分栏骨架：把 $html 按块拆段（<section> 或 <h2> 边界——内容多为 h2 分段而非 section），套预设容器
        // hero-split：前 1/3 内容左栏 + 后 2/3 右栏（简化：前后两半）
        // feature-grid：拆成卡片网格
        // cta-band：整体套通栏横幅
        $sections = preg_split('/(<section[\s>]|<h2[\s>])/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $blocks = [];
        $buf = '';
        foreach ($sections as $seg) {
            if (preg_match('#^(<section|<h2)[\s>]#i', $seg)) {
                if (trim($buf) !== '') $blocks[] = $buf;
                $buf = $seg;
            } else {
                $buf .= $seg;
            }
        }
        if (trim($buf) !== '') $blocks[] = $buf;
        $html = implode('', $blocks);

        return match ($layout) {
            'hero-split' => '<div class="layout-hero-split"><div class="hero-copy">' . self::half($blocks, 0) . '</div><div class="hero-media">' . self::half($blocks, 1) . '</div></div>',
            'feature-grid' => '<div class="layout-feature-grid">' . implode('', array_map(static fn($b): string => '<div class="feature-card">' . $b . '</div>', $blocks)) . '</div>',
            'cta-band' => '<div class="layout-cta-band">' . $html . '</div>',
            default => $html,
        };
    }

    /** 取块数组的前半（col=0）或后半（col=1） */
    private static function half(array $blocks, int $col): string
    {
        $n = intdiv(count($blocks) + 1, 2);
        return $col === 0 ? implode('', array_slice($blocks, 0, $n)) : implode('', array_slice($blocks, $n));
    }

    /** 兼容两种写法：纯字符串（按空行分段）与块数组（可视化编辑产物） */
    public static function portableToHtml(mixed $body): string
    {
        if (is_string($body)) {
            $body = trim($body);
            if ($body === '') {
                return '';
            }
            // 已是 HTML（后台富文本 / 智能体写入）→ 走白名单，不清洗丢结构
            if (preg_match('#</?(p|h2|h3|h4|ul|ol|li|blockquote|strong|em|a|img|figure|figcaption|br|hr|code|pre)\b#i', $body)) {
                return self::sanitizeHtml($body);
            }
            $blocks = preg_split('/\n{2,}/', $body) ?: [];
            $html = '';
            foreach ($blocks as $b) {
                $b = trim($b);
                if ($b === '') {
                    continue;
                }
                if (str_starts_with($b, '## ')) {
                    $html .= '<h2>' . self::inline(substr($b, 3)) . '</h2>';
                } elseif (str_starts_with($b, '### ')) {
                    $html .= '<h3>' . self::inline(substr($b, 4)) . '</h3>';
                } elseif (str_starts_with($b, '> ')) {
                    $html .= '<blockquote>' . nl2br(self::inline(substr($b, 2))) . '</blockquote>';
                } else {
                    $html .= '<p>' . nl2br(self::inline($b)) . '</p>';
                }
            }
            return $html;
        }

        if (!is_array($body)) {
            return '';
        }

        $html = '';
        foreach ($body as $block) {
            if (is_string($block)) {
                $html .= '<p>' . self::inline($block) . '</p>';
                continue;
            }
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? 'paragraph');
            $text = (string) ($block['text'] ?? $block['value'] ?? '');
            $html .= match ($type) {
                'h1' => '<h1>' . self::inline($text) . '</h1>',
                'h2', 'heading' => '<h2>' . self::inline($text) . '</h2>',
                'h3' => '<h3>' . self::inline($text) . '</h3>',
                'quote', 'blockquote' => '<blockquote>' . nl2br(self::inline($text)) . '</blockquote>',
                'code' => '<pre><code>' . Str::h($text) . '</code></pre>',
                'hr', 'divider' => '<hr>',
                'ul', 'list' => self::listHtml((array) ($block['items'] ?? []), 'ul'),
                'ol' => self::listHtml((array) ($block['items'] ?? []), 'ol'),
                'image', 'media' => self::imageHtml($block),
                default => $text === '' ? '' : '<p>' . nl2br(self::inline($text)) . '</p>',
            };
        }
        return $html;
    }

    /**
     * 行内富文本：转义后把 **粗体**、*斜体*、`代码`、[文字](链接) 转成安全标签。
     * 只处理行内标记，块级结构由块编辑器负责。
     */
    public static function inline(string $text): string
    {
        $s = Str::h($text);
        $s = (string) preg_replace('/`([^`\n]+)`/u', '<code>$1</code>', $s);
        $s = (string) preg_replace('/\*\*([^*\n]+)\*\*/u', '<strong>$1</strong>', $s);
        $s = (string) preg_replace('/(?<![*\w])\*([^*\n]+)\*(?![*\w])/u', '<em>$1</em>', $s);
        $s = (string) preg_replace_callback(
            '/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+|\/[^\s)]*)\)/u',
            static fn(array $m): string => '<a href="' . $m[2] . '" rel="noopener">' . $m[1] . '</a>',
            $s
        );

        return $s;
    }

    private static function listHtml(array $items, string $tag): string
    {
        if (!$items) {
            return '';
        }
        $html = '<' . $tag . '>';
        foreach ($items as $it) {
            if (is_array($it)) {
                $it = (string) ($it['text'] ?? $it['value'] ?? '');
            }
            $html .= '<li>' . self::inline((string) $it) . '</li>';
        }
        return $html . '</' . $tag . '>';
    }

    private static function imageHtml(array $block): string
    {
        $id = (string) ($block['media_id'] ?? $block['id'] ?? '');
        if ($id === '' || !preg_match('/^[A-Za-z0-9]{6,40}$/', $id)) {
            return '';
        }
        $alt = Str::h((string) ($block['alt'] ?? ''));
        return '<figure><img src="/media/' . $id . '" alt="' . $alt . '" loading="lazy"></figure>';
    }

    /** HTML 白名单净化：只留结构标签，剥离脚本、事件属性与 javascript: 链接 */
    public static function sanitizeHtml(string $html, bool $loose = false): string
    {
        $allow = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'strong', 'b', 'em', 'i',
            'a', 'img', 'figure', 'figcaption', 'br', 'hr', 'code', 'pre',
            // 模板源（template-tags）需要的骨架标签：只有结构语义，没有脚本能力
            'section', 'div', 'span', 'header', 'footer', 'main', 'nav', 'aside', 'article',
            // 视频块（模板源）：只留 src/poster/controls 能力，无脚本
            'video', 'source',
            'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'dl', 'dt', 'dd', 'small'];
        $html = preg_replace('#<(script|style|iframe|object|embed|form)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace('#<(script|style|iframe|object|embed|form)\b[^>]*/?>#i', '', $html) ?? $html;
        $html = preg_replace('#\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html) ?? '';
        $html = preg_replace('#(href|src)\s*=\s*("|\')\s*javascript:[^"\']*("|\')#i', '$1="#"', $html) ?? $html;

        return (string) preg_replace_callback('#</?([a-zA-Z][a-zA-Z0-9]*)([^>]*)>#', function (array $m) use ($allow, $loose): string {
            $tag = strtolower($m[1]);
            if (!in_array($tag, $allow, true)) {
                return '';
            }
            if (str_starts_with($m[0], '</')) {
                return in_array($tag, ['br', 'hr', 'img'], true) ? '' : '</' . $tag . '>';
            }
            $attrs = '';
            // 结构标签得有 class/id/title 才排得出版；style 属性不放开，模板样式统一写模板的 css 字段
            foreach (['class', 'id', 'title'] as $attrName) {
                if (preg_match('#\b' . $attrName . '\s*=\s*"([^"]*)"#i', $m[2], $av)) {
                    $attrs .= ' ' . $attrName . '="' . Str::h($av[1]) . '"';
                }
            }
            if ($tag === 'a' && preg_match('#href\s*=\s*"([^"]*)"#i', $m[2], $h)) {
                $attrs .= ' href="' . Str::h($h[1]) . '"';
            }
            if ($tag === 'img') {
                $src = '';
                if (preg_match('#src\s*=\s*"([^"]*)"#i', $m[2], $s)) {
                    $src = $s[1];
                }
                // 站内媒体只允许走 /media/{id} 代理，杜绝直连对象存储
                // 严格模式只认 /media/{id} 代理；模板源（loose）额外放行 https 图片，别的协议一律丢弃
                $srcOk = preg_match('#^/media/[A-Za-z0-9]{6,40}$#', $src) === 1
                    || ($loose && preg_match('#^(https?://|/assets/|/media/)#i', $src) === 1);
                if ($src !== '' && !$srcOk) {
                    return '';
                }
                $attrs .= ' src="' . Str::h($src) . '"';
                if (preg_match('#alt\s*=\s*"([^"]*)"#i', $m[2], $a)) {
                    $attrs .= ' alt="' . Str::h($a[1]) . '"';
                }
                $attrs .= ' loading="lazy"';
            }
            if ($tag === 'video') {
                // 视频：src/poster 只认 /media/{id} 代理或 https（模板源），controls 等布尔属性重建
                foreach (['src', 'poster'] as $vAttr) {
                    if (preg_match('#' . $vAttr . '\s*=\s*"([^"]*)"#i', $m[2], $v)) {
                        $vVal = (string) $v[1];
                        $ok = preg_match('#^/media/[A-Za-z0-9]{6,40}$#', $vVal) === 1
                            || ($loose && preg_match('#^(https?://|/assets/|/media/)#i', $vVal) === 1);
                        if ($vVal !== '' && $ok) {
                            $attrs .= ' ' . $vAttr . '="' . Str::h($vVal) . '"';
                        }
                    }
                }
                $attrs .= ' controls preload="metadata" playsinline';
            }
            return '<' . $tag . $attrs . '>';
        }, $html);
    }

    /** 纯文本摘要：跳过代码块与图片，按字符数截断 */
    public static function excerpt(mixed $body, int $len = 120): string
    {
        $text = '';
        if (is_string($body)) {
            $text = $body;
        } elseif (is_array($body)) {
            foreach ($body as $b) {
                if (is_string($b)) {
                    $text .= $b . ' ';
                    continue;
                }
                if (!is_array($b)) {
                    continue;
                }
                $t = (string) ($b['type'] ?? '');
                if (in_array($t, ['code', 'image', 'media', 'hr', 'divider'], true)) {
                    continue;
                }
                $text .= (string) ($b['text'] ?? '') . ' ';
                foreach ((array) ($b['items'] ?? []) as $it) {
                    $text .= (is_array($it) ? (string) ($it['text'] ?? '') : (string) $it) . ' ';
                }
            }
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return mb_strlen($text) > $len ? mb_substr($text, 0, $len) . '…' : $text;
    }

    /** 站点级 SEO：站点名 / 设置里的 seo_title / 词条标题三级兜底；合并条目级覆盖（seo） */
    public static function seo(array $site, array $settings, ?array $entry = null, string $collectionSlug = '', array $entrySeo = [], string $urlPattern = '', ?string $lang = null): array
    {
        $base = self::baseUrl($site, $settings);
        $siteTitle = trim((string) ($settings['seo_title'] ?? '')) ?: (string) $site['name'];
        $desc = trim((string) ($settings['seo_description'] ?? '')) ?: trim((string) ($settings['site_description'] ?? ''));
        $title = $siteTitle;
        $type = $entry !== null ? 'article' : 'website';
        $canonical = $base !== '' ? $base . '/' : '/';

        if ($entry !== null) {
            $t = trim((string) ($entry['data']['title'] ?? $entry['slug'] ?? ''));
            $title = $t !== '' ? $t . ' · ' . $siteTitle : $siteTitle;
            $ex = trim((string) ($entry['data']['excerpt'] ?? ''));
            $desc = $ex !== '' ? $ex : self::excerpt($entry['data']['body'] ?? '', 150);
            if ($desc === '') {
                $desc = trim((string) ($settings['seo_description'] ?? ''));
            }
            $canonical = ($base !== '' ? $base : '') . self::entryPath($entry, $collectionSlug, $urlPattern);
        }

        // 条目级覆盖优先
        $o = is_array($entrySeo) ? $entrySeo : [];
        if (!empty($o['seo_title'])) {
            $title = (string) $o['seo_title'] . ($entry !== null ? ' · ' . $siteTitle : '');
        }
        if (!empty($o['seo_description'])) {
            $desc = (string) $o['seo_description'];
        }
        if (!empty($o['canonical'])) {
            $canonical = (string) $o['canonical'];
        }
        $indexable = ($settings['indexable'] ?? '1') !== '0';
        if (!empty($o['noindex'])) {
            $indexable = false;
        }
        $ogRef = trim((string) ($o['og_image_ref'] ?? '')) ?: trim((string) ($settings['default_og_image'] ?? ''));
        $ogImage = self::absolute($base, $ogRef);
        $tw = trim((string) ($settings['twitter_site'] ?? ''));
        $locale = (string) ($settings['locale'] ?? $site['locale'] ?? 'zh-CN');
        $jsonld = self::jsonld($site, $entry, $title, $desc, $canonical, $ogImage, $base, $type);

        // 多语言 hreflang：仅当指定语言且该条目有 ≥2 个语言版本时输出（含 x-default）
        $hreflang = [];
        if ($lang !== null && $entry !== null && $collectionSlug !== '') {
            $hreflang = I18n::hreflang((string) $site['id'], $collectionSlug, (string) ($entry['slug'] ?? ''), $base !== '' ? $base : '', $locale);
        }
        return [
            'title' => $title,
            'description' => $desc,
            'canonical' => $canonical,
            'og_title' => $title,
            'og_description' => $desc,
            'og_image' => $ogImage,
            'og_url' => $canonical,
            'og_type' => $type,
            'twitter_card' => $ogImage !== '' ? 'summary_large_image' : 'summary',
            'twitter_site' => $tw,
            'twitter_title' => $title,
            'twitter_description' => $desc,
            'twitter_image' => $ogImage,
            'indexable' => $indexable,
            'locale' => $locale,
            'html_lang' => $lang ?? $locale,
            'hreflang' => $hreflang,
            'jsonld' => $jsonld,
            'collection' => $collectionSlug,
        ];
    }

    /** 站点基础 URL：canonical_base 优先，否则按请求 Host 推导 */
    public static function baseUrl(array $site, array $settings = []): string
    {
        $cb = trim((string) ($settings['canonical_base'] ?? ''));
        if ($cb !== '') {
            return rtrim($cb, '/');
        }
        $host = trim((string) (Req::header('host') ?? ''));
        if ($host === '') {
            return '';
        }
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /** 条目前台路径（按集合 url_pattern 或默认 /p|/post） */
    public static function entryPath(array $entry, string $collectionSlug, string $urlPattern = ''): string
    {
        $slug = rawurlencode((string) ($entry['slug'] ?? ''));
        if ($urlPattern !== '' && str_contains($urlPattern, '{slug}')) {
            return str_replace('{slug}', $slug, $urlPattern);
        }
        if ($collectionSlug === 'pages') {
            return '/p/' . $slug;
        }
        return '/post/' . $slug;
    }

    /** 社交图 URL：绝对地址原样，相对/路径拼站点 base */
    public static function absolute(string $base, string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $ref)) {
            return $ref;
        }
        if (str_starts_with($ref, '//')) {
            return 'https:' . $ref;
        }
        return ($base !== '' ? $base : '') . '/' . ltrim($ref, '/');
    }

    /** JSON-LD：Organization + 文章页 Article + BreadcrumbList */
    public static function jsonld(array $site, ?array $entry, string $title, string $desc, string $canonical, string $image, string $base, string $type): array
    {
        $graph = [[
            '@type' => 'Organization',
            'name' => (string) $site['name'],
            'url' => $base !== '' ? $base . '/' : '/',
        ]];
        if ($entry !== null && $type === 'article') {
            $article = [
                '@type' => 'Article',
                'headline' => $title,
                'description' => $desc,
                'mainEntityOfPage' => $canonical,
            ];
            if ($image !== '') {
                $article['image'] = $image;
            }
            if (!empty($entry['published_at'])) {
                $article['datePublished'] = (string) $entry['published_at'];
            }
            if (!empty($entry['updated_at'])) {
                $article['dateModified'] = (string) $entry['updated_at'];
            }
            $graph[] = $article;
            $graph[] = [
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => (string) $site['name'], 'item' => $base !== '' ? $base . '/' : '/'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => $title, 'item' => $canonical],
                ],
            ];
        }
        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /** sitemap.xml：站点已发布条目 + 首页 */
    public static function sitemap(array $site): string
    {
        $sid = (string) $site['id'];
        $base = self::baseUrl($site, Settings::all($sid));
        $urls = [($base !== '' ? $base : '') . '/'];
        $cols = [];
        foreach (Db::all('SELECT id, slug, url_pattern FROM collections WHERE site_id = ?', [$sid]) as $c) {
            $cols[(string) $c['id']] = $c;
        }
        $rows = Db::all(
            "SELECT e.slug, e.collection_id, e.updated_at FROM entries e WHERE e.site_id = ? AND e.status = 'published' AND e.deleted_at IS NULL ORDER BY e.updated_at DESC",
            [$sid]
        );
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (array_unique($urls) as $u) {
            $out .= '  <url><loc>' . htmlspecialchars($u, ENT_XML1) . '</loc></url>' . "\n";
        }
        foreach ($rows as $r) {
            $c = $cols[(string) $r['collection_id']] ?? null;
            if ($c === null) {
                continue;
            }
            $slug = rawurlencode((string) $r['slug']);
            $pattern = (string) ($c['url_pattern'] ?? '');
            if ($pattern !== '' && str_contains($pattern, '{slug}')) {
                $p = str_replace('{slug}', $slug, $pattern);
            } else {
                $p = ((string) $c['slug'] === 'pages') ? '/p/' . $slug : '/post/' . $slug;
            }
            $loc = htmlspecialchars(($base !== '' ? $base : '') . $p, ENT_XML1);
            $lm = !empty($r['updated_at']) ? '<lastmod>' . htmlspecialchars(substr((string) $r['updated_at'], 0, 10), ENT_XML1) . '</lastmod>' : '';
            $out .= '  <url><loc>' . $loc . '</loc>' . $lm . '</url>' . "\n";
        }
        $out .= '</urlset>' . "\n";
        return $out;
    }

    /** robots.txt：依 indexable，可索引时含 Sitemap 行 */
    public static function robots(array $site): string
    {
        $s = Settings::all((string) $site['id']);
        $indexable = ($s['indexable'] ?? '1') !== '0';
        if (!$indexable) {
            return "User-agent: *\nDisallow: /\n";
        }
        $base = self::baseUrl($site, $s);
        $extra = trim((string) ($s['robots_extra'] ?? ''));
        $out = "User-agent: *\nAllow: /\n";
        if ($extra !== '') {
            $out .= $extra . "\n";
        }
        $out .= 'Sitemap: ' . ($base !== '' ? $base : '') . "/sitemap.xml\n";
        return $out;
    }

    /** 前台主导航：menus 表（有则按 sort 渲染，含外链/条件过滤）；空则回落自动取 pages 前 5（兼容） */
    public static function menu(array $site, array $pages): array
    {
        $siteId = (string) ($site['id'] ?? '');
        // 优先读 menus 表（自定义导航）
        if ($siteId !== '') {
            $menus = Menus::listOf($siteId);
            if ($menus !== []) {
                $ctx = null;
                if (class_exists('Context')) {
                    try {
                        $ctx = Context::collect();
                    } catch (Throwable) {
                        $ctx = [];
                    }
                }
                $filtered = Menus::filterByContext($menus, $ctx);
                $items = [];
                foreach ($filtered as $m) {
                    $label = (string) ($m['label'] ?? '');
                    $href = (string) ($m['href'] ?? '');
                    if ($label === '') {
                        continue;
                    }
                    $items[] = [
                        'label' => $label,
                        'href' => $href,
                        'external' => (int) ($m['external'] ?? 0) === 1,
                        'parent' => $m['parent_id'] !== null ? (string) $m['parent_id'] : null,
                    ];
                }
                if ($items !== []) {
                    // 首页固定入口（若 menus 未含根路径）
                    $hasHome = false;
                    foreach ($items as $it) {
                        if ((string) ($it['href'] ?? '') === '/') {
                            $hasHome = true;
                            break;
                        }
                    }
                    if (!$hasHome) {
                        array_unshift($items, ['label' => '首页', 'href' => '/', 'external' => false, 'parent' => null]);
                    }
                    return $items;
                }
            }
        }
        // 回落：自动取 pages 前 5
        $items = [['label' => '首页', 'href' => '/']];
        foreach (array_slice($pages, 0, 5) as $p) {
            $slug = (string) ($p['data']['slug'] ?? $p['slug'] ?? '');
            $label = (string) ($p['data']['title'] ?? $slug);
            if ($slug === '' || $label === '') {
                continue;
            }
            $items[] = ['label' => $label, 'href' => '/p/' . rawurlencode($slug)];
        }
        return $items;
    }
}
