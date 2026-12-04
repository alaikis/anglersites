<?php
declare(strict_types=1);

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
    public static function entryBody(array $entry, ?array $ctx = null): string
    {
        // 块编辑器的文档优先：有 _blocks 就用组件渲染，没有就回落到原来的 body
        $blocks = Blocks::documentOf($entry);
        if ($blocks !== []) {
            $ctx ??= Context::collect();
            $html = Blocks::renderDocument(
                $blocks,
                $ctx,
                (string) ($entry['site_id'] ?? ''),
                (string) ($entry['id'] ?? '')
            );
            if (trim($html) !== '') {
                return $html;
            }
        }
        $body = $entry['data']['body'] ?? '';
        if (!is_array($body)) {
            return self::portableToHtml($body);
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
        return self::portableToHtml($out);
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
                    || ($loose && preg_match('#^https://#i', $src) === 1);
                if ($src !== '' && !$srcOk) {
                    return '';
                }
                $attrs .= ' src="' . Str::h($src) . '"';
                if (preg_match('#alt\s*=\s*"([^"]*)"#i', $m[2], $a)) {
                    $attrs .= ' alt="' . Str::h($a[1]) . '"';
                }
                $attrs .= ' loading="lazy"';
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

    /** 站点级 SEO：站点名 / 设置里的 seo_title / 词条标题三级兜底 */
    public static function seo(array $site, array $settings, ?array $entry = null, string $collectionSlug = ''): array
    {
        $siteTitle = trim((string) ($settings['seo_title'] ?? '')) ?: (string) $site['name'];
        $desc = trim((string) ($settings['seo_description'] ?? ''));
        $title = $siteTitle;

        if ($entry !== null) {
            $t = trim((string) ($entry['data']['title'] ?? $entry['slug'] ?? ''));
            $title = $t !== '' ? $t . ' · ' . $siteTitle : $siteTitle;
            $ex = trim((string) ($entry['data']['excerpt'] ?? ''));
            $desc = $ex !== '' ? $ex : self::excerpt($entry['data']['body'] ?? '', 150);
            if ($desc === '') {
                $desc = (string) ($settings['seo_description'] ?? '');
            }
        }

        return [
            'title' => $title,
            'description' => $desc,
            'indexable' => ($settings['indexable'] ?? '1') !== '0',
            'locale' => (string) ($settings['locale'] ?? $site['locale'] ?? 'zh-CN'),
            'collection' => $collectionSlug,
        ];
    }

    /** 前台主导航：固定入口 + 已发布的独立页面 */
    public static function menu(array $site, array $pages): array
    {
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
