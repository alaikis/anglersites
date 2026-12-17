<?php
declare(strict_types=1);

/**
 * 模板标签（短代码）：条目正文、HTML 型响应里都可以直接调用，渲染时展开成真实链接或列表。
 *
 *   [[slot:main]]                         → 指向响应槽的链接（走完整条件决策）
 *   [[slot:main label="免费下载"]]          → 带文案
 *   [[asset:apk-main]]                    → 带签名的下载链接
 *   [[asset:cover img]]                   → 图片标签
 *   [[route:spring-promo]]                → 指向 slug 路由
 *   [[term:category/guides]]              → 分类归档链接
 *   [[term:category/guides list=5]]       → 分类下的文章列表
 *   [[terms:category]]                    → 全部分类名列表
 *   [[contact:form]]                      → 联系表单（提交后落库并按通知渠道推送）
 *
 * 认不出的标签原样留着，不报错、不留半截 HTML。
 *
 * 分工（2026-12 起）：
 *   模板骨架、模板标签的统一展开入口是 TemplateTags::renderBody()，
 *   它先处理 field/site/token/list/media 和 variant=/when= 参数，
 *   剩下它不认识的才委托本类单标签展开（slot/asset/route/term/terms）。
 *   所以新增标签时：模板里用的写 TemplateTags，正文里用的写这里；
 *   两边都要用的在 TemplateTags 里做分发，别在两边各写一份。
 */
final class Shortcodes
{
    public const PATTERN = '#\[\[([a-z]+):([^\[\]]{1,240})\]\]#i';

    public static function render(string $html, array $site): string
    {
        if (!str_contains($html, '[[')) {
            return $html;
        }
        $siteId = (string) $site['id'];
        $out = preg_replace_callback(self::PATTERN, static function (array $m) use ($siteId): string {
            $tag = strtolower((string) $m[1]);
            [$ref, $args] = self::split((string) $m[2]);
            try {
                return match ($tag) {
                    'slot' => self::slot($siteId, $ref, $args),
                    'asset' => self::asset($siteId, $ref, $args),
                    'route' => self::route($siteId, $ref, $args),
                    'term' => self::term($siteId, $ref, $args),
                    'terms' => self::terms($siteId, $ref, $args),
                    'contact' => self::contact($siteId, $ref, $args),
                    default => $m[0],
                };
            } catch (Throwable) {
                return (string) $m[0];
            }
        }, $html);
        return (string) $out;
    }

    /** 供后台"标签说明"页使用 */
    public static function catalog(): array
    {
        return [
            ['tag' => '[[slot:槽ref]]', 'desc' => '链接到响应槽，点进去按条件池/兜底池出内容'],
            ['tag' => '[[asset:资产ref]]', 'desc' => '带签名的下载链接，真实地址不落页面'],
            ['tag' => '[[asset:资产ref img]]', 'desc' => '图片资产直接内联成 img'],
            ['tag' => '[[route:slug]]', 'desc' => '链接到 slug 路由'],
            ['tag' => '[[term:category/分类slug]]', 'desc' => '分类归档链接'],
            ['tag' => '[[term:category/分类slug list=5]]', 'desc' => '分类下最新 N 篇文章列表'],
            ['tag' => '[[terms:category]]', 'desc' => '全部分类名列表'],
            ['tag' => '[[terms:tag]]', 'desc' => '全部标签名列表'],
            ['tag' => '[[contact:form]]', 'desc' => '联系表单（提交后落库并按通知渠道推送）'],
        ];
    }

    private static function contact(string $siteId, string $ref, array $args): string
    {
        $ref = strtolower(trim($ref));
        if ($ref !== 'form' && $ref !== 'contact') {
            return '';
        }
        $site = Db::one('SELECT * FROM sites WHERE id = ?', [$siteId]) ?: ['id' => $siteId, 'name' => ''];
        return Contact::renderForm($site, $args);
    }

    private static function slot(string $siteId, string $ref, array $args): string
    {
        $slot = ResponsePool::slot($siteId, $ref);
        if ($slot === null) {
            return '';
        }
        $label = $args['label'] ?? (string) $slot['name'];
        $cls = isset($args['class']) ? ' class="' . Str::h((string) $args['class']) . '"' : '';
        return '<a' . $cls . ' href="/r/' . rawurlencode((string) $slot['ref']) . '" rel="nofollow">'
            . Str::h($label) . '</a>';
    }

    private static function asset(string $siteId, string $ref, array $args): string
    {
        $asset = Asset::byRef($siteId, $ref);
        if ($asset === null || (string) $asset['status'] !== 'active') {
            return '';
        }
        $ttl = isset($args['ttl']) ? (int) $args['ttl'] : 900;
        $url = Asset::publicUrl($asset, '', $ttl);
        $kind = (string) $asset['kind'];
        if (($kind === 'image' || $kind === 'video') && (isset($args['img']) || $kind === 'image')) {
            $alt = Str::h((string) ($args['alt'] ?? $asset['name']));
            $cls = isset($args['class']) ? ' class="' . Str::h((string) $args['class']) . '"' : '';
            return '<img src="' . Str::h($url) . '" alt="' . $alt . '"' . $cls . ' style="max-width:100%;height:auto">';
        }
        $label = $args['label'] ?? (string) $asset['name'];
        $cls = isset($args['class']) ? ' class="' . Str::h((string) $args['class']) . '"' : '';
        return '<a' . $cls . ' href="' . Str::h($url) . '" rel="nofollow">' . Str::h($label) . '</a>';
    }

    private static function route(string $siteId, string $ref, array $args): string
    {
        $route = Routes::bySlug($siteId, $ref);
        if ($route === null) {
            return '';
        }
        $label = $args['label'] ?? (string) $route['slug'];
        return '<a href="/go/' . rawurlencode((string) $route['slug']) . '" rel="nofollow">' . Str::h($label) . '</a>';
    }

    private static function term(string $siteId, string $ref, array $args): string
    {
        [$tax, $slug] = self::splitTerm($ref);
        $term = Taxonomy::bySlug($siteId, $tax, $slug);
        if ($term === null) {
            return '';
        }
        $label = $args['label'] ?? (string) $term['name'];
        $href = '/t/' . rawurlencode($tax) . '/' . rawurlencode((string) $term['slug']);
        $link = '<a href="' . $href . '">' . Str::h($label) . '</a>';
        $list = isset($args['list']) ? max(1, min(20, (int) $args['list'])) : 0;
        if ($list <= 0) {
            return $link;
        }
        $entries = Taxonomy::entriesOf($siteId, (string) $term['id'], $list, 0);
        $items = '';
        foreach ($entries as $e) {
            $pattern = (string) ($e['collection_pattern'] ?? '');
            $eslug = (string) $e['slug'];
            $hrefE = ($pattern !== '' && str_contains($pattern, '{slug}'))
                ? str_replace('{slug}', rawurlencode($eslug), $pattern)
                : (($e['collection_slug'] ?? '') === 'pages' ? '/p/' . rawurlencode($eslug) : '/post/' . rawurlencode($eslug));
            $items .= '<li><a href="' . Str::h($hrefE) . '">'
                . Str::h((string) (json_decode((string) $e['data_json'], true)['title'] ?? $eslug)) . '</a></li>';
        }
        return '<ul class="term-list">' . $items . '</ul>';
    }

    private static function terms(string $siteId, string $ref, array $args): string
    {
        $tax = Taxonomy::taxonomy($ref);
        $items = '';
        foreach (Taxonomy::listOf($siteId, $tax, false) as $t) {
            $items .= '<li><a href="/t/' . rawurlencode($tax) . '/' . rawurlencode((string) $t['slug']) . '">'
                . Str::h((string) $t['name']) . '</a></li>';
        }
        return '<ul class="terms">' . $items . '</ul>';
    }

    /** @return array{0:string,1:string} */
    private static function splitTerm(string $ref): array
    {
        $ref = trim($ref);
        if (str_contains($ref, '/')) {
            [$tax, $slug] = explode('/', $ref, 2);
            return [Taxonomy::taxonomy($tax), trim($slug)];
        }
        return ['category', $ref];
    }

    /** @return array{0:string,1:array<string,string>} */
    private static function split(string $raw): array
    {
        $parts = preg_split('#\s+#u', trim($raw)) ?: [];
        $ref = (string) array_shift($parts);
        $args = [];
        foreach ($parts as $p) {
            if ($p === '') {
                continue;
            }
            if (str_contains($p, '=')) {
                [$k, $v] = explode('=', $p, 2);
                $args[strtolower(trim($k))] = trim($v, " \t\n\r\0\x0B\"'");
            } else {
                $args[strtolower($p)] = '1';
            }
        }
        return [$ref, $args];
    }
}
