<?php
declare(strict_types=1);

/**
 * 模板标签（template-tags）：把模板源 body 里的 [[tag:ref key=val]] 展开成真实内容。
 *
 * 和 Shortcodes 的分工：
 * - Shortcodes 面向"条目正文/HTML 响应"，只管一个标签变成什么；
 * - TemplateTags 面向"整页模板源"，除了老标签全兼容，还多了取值类标签（field/site/list/token）
 *   和两个通用参数：variant=ref（引用一个 target='tag' 的分身来覆盖结果）、when="条件"（就地做条件判断）。
 *
 * 安全底线：
 * - 模板源不执行 PHP；
 * - 输出一律过 Render::sanitizeHtml()，脚本、事件属性、外链 javascript: 都进不来；
 * - 未识别的标签原样保留（作者自己看得见），缺数据时输出空串，任何情况下不 500。
 */
final class TemplateTags
{
    /** 标签整体：[[tag:ref 参数...]] */
    public const PATTERN = '#\[\[([a-z][a-z0-9_]*):([^\[\]]{1,300})\]\]#i';

    /** 模板源体积上限（字符），跟设计文档对齐 200KB */
    public const MAX_BODY = 204800;

    /** 继续走 Shortcodes 的老标签 */
    private const LEGACY = ['slot', 'asset', 'route', 'term', 'terms'];

    /** 纯文本型标签：text 覆盖时直接换文字，不重新渲染结构 */
    private const TEXTY = ['field', 'site', 'token'];

    /**
     * 分身 attrs 允许覆盖的参数名。白名单外的键丢弃并记日志，
     * 避免有人借 payload 塞 onclick / href 之类的越界写法。
     */
    private const PAYLOAD_ATTRS = [
        'as', 'class', 'id', 'title', 'alt', 'width', 'height', 'loading',
        'limit', 'list', 'label', 'link', 'img', 'url', 'target', 'rel',
        'lang', 'dir',
    ];

    /**
     * 渲染模板源：净化 → 展开标签。
     *
     * @param array       $site   当前站点行
     * @param array       $ctx    条件上下文（Context::collect 的结果）
     * @param array|null  $entry  当前条目（有就带上，列表页为 null）
     * @param array|null  $term   当前归档分类/标签（归档页有，其它为 null）
     * @param array       $tokens 模板外观 token（token 标签用）
     */
    public static function renderBody(
        string $body,
        array $site,
        array $ctx = [],
        ?array $entry = null,
        ?array $term = null,
        array $tokens = [],
        string $locale = ''
    ): string {
        if (trim($body) === '') {
            return '';
        }
        return self::expand(Render::sanitizeHtml($body, true), $site, $ctx, $entry, $term, $tokens, $locale);
    }

    /** 在已净化的 HTML 上展开标签（正文里也能用） */
    public static function expand(
        string $html,
        array $site,
        array $ctx = [],
        ?array $entry = null,
        ?array $term = null,
        array $tokens = [],
        string $locale = ''
    ): string {
        if (!str_contains($html, '[[')) {
            return $html;
        }
        $out = preg_replace_callback(self::PATTERN, static function (array $m) use ($site, $ctx, $entry, $term, $tokens, $locale): string {
            try {
                return self::one(
                    strtolower((string) $m[1]),
                    (string) $m[2],
                    $site,
                    $ctx,
                    $entry,
                    $term,
                    $tokens,
                    (string) $m[0],
                    $locale
                );
            } catch (Throwable $e) {
                // 模板作者写错参数不该把整页打挂，留原标签自己看
                error_log('[template-tags] ' . $m[0] . ' → ' . $e->getMessage());
                return (string) $m[0];
            }
        }, $html);
        return (string) $out;
    }

    /** 后台"可用标签"面板用的清单 */
    public static function catalog(): array
    {
        return [
            ['tag' => '[[field:title]]', 'desc' => '条目标题；as="h1|h2|p|span" 可包一层标签'],
            ['tag' => '[[field:body]]', 'desc' => '条目正文（已含区块分身的替换）'],
            ['tag' => '[[field:excerpt limit=120]]', 'desc' => '正文摘要'],
            ['tag' => '[[field:date]]', 'desc' => '发布时间'],
            ['tag' => '[[field:url]]', 'desc' => '条目地址；link 出链接'],
            ['tag' => '[[site:name]]', 'desc' => '站点名；支持 url / year'],
            ['tag' => '[[token:accent]]', 'desc' => '外观 token 的值（颜色、字号等）'],
            ['tag' => '[[list:posts limit=5]]', 'desc' => '集合下的文章列表，ref 写集合 slug'],
            ['tag' => '[[media:封面ref]]', 'desc' => '图片；url 出纯地址，link 出链接'],
            ['tag' => '[[term:category/guides]]', 'desc' => '分类归档链接，list=N 出文章列表'],
            ['tag' => '[[terms:category]]', 'desc' => '全部分类/标签'],
            ['tag' => '[[slot:main label="免费下载"]]', 'desc' => '响应槽入口'],
            ['tag' => '[[asset:apk-main]]', 'desc' => '资源下载链接'],
            ['tag' => '[[route:spring-promo]]', 'desc' => 'slug 路由跳转'],
            ['tag' => '[[field:title variant=hero-title]]', 'desc' => '通用参数：用分身覆盖这个标签的结果'],
            ['tag' => '[[field:title when="device=mobile"]]', 'desc' => '通用参数：条件成立才输出（支持 soul:名称 与 ! 取反）'],
            ['tag' => '[[page:hero-fb when="soul:fb-ad-target"]]', 'desc' => '引用 pages 条目 body（发布快照，支持 when/variant/嵌套标签）'],
            ['tag' => '[[shop:products list=8]]', 'desc' => '商品列表（商城启用时渲染）；list 控制条数'],
            ['tag' => '[[shop:products category=slug]]', 'desc' => '按分类 slug 过滤商品列表（含子分类）'],
            ['tag' => '[[shop:products tag=新品 vendor=品牌 type=类型 q=关键词]]', 'desc' => '按标签/品牌/类型/关键词过滤商品列表'],
            ['tag' => '[[shop:products sort=price_asc min=10 max=100]]', 'desc' => '排序（newest/price_asc/price_desc/name）与价格区间（元）过滤'],
            ['tag' => '[[shop:categories]]', 'desc' => '分类导航（树形展平）'],
            ['tag' => '[[shop:related product=slug list=4]]', 'desc' => '相关推荐（商品详情页同款区块）'],
            ['tag' => '[[shop:product <slug>]]', 'desc' => '单个商品详情（含加购按钮）'],
            ['tag' => '[[shop:cart]]', 'desc' => '当前购物车（游客 cookie 隔离，按站点）'],
            ['tag' => '[[shop:checkout]]', 'desc' => '结算表单（收件信息 + 优惠券 + 运费）'],
        ];
    }

    // ------------------------------------------------------------ 单标签

    private static function one(
        string $tag,
        string $rest,
        array $site,
        array $ctx,
        ?array $entry,
        ?array $term,
        array $tokens,
        string $raw,
        string $locale = ''
    ): string {
        [$ref, $args] = self::parse($rest);

        // when：条件不成立直接不输出（语义和分身完全一致，机器判定字段会被拒）
        if (isset($args['when']) && $args['when'] !== '') {
            if (!self::when((string) $args['when'], $ctx, $site)) {
                return '';
            }
            unset($args['when']);
        }

        // variant：命中分身则用它覆盖结果
        $variantRef = '';
        if (isset($args['variant']) && $args['variant'] !== '' && $args['variant'] !== '1') {
            $variantRef = (string) $args['variant'];
        }
        unset($args['variant']);

        $override = ['attrs' => [], 'text' => '', 'html' => ''];
        if ($variantRef !== '') {
            $siteId = (string) ($site['id'] ?? '');
            $entryId = $entry !== null ? (string) ($entry['id'] ?? '') : null;
            if ($siteId !== '') {
                [$row] = Variants::forTag($siteId, $variantRef, $ctx, $entryId);
                if (is_array($row)) {
                    $override = Variants::tagPayload($row);
                    foreach ($override['attrs'] as $k => $v) {
                        $k = (string) $k;
                        if (!in_array($k, self::PAYLOAD_ATTRS, true)) {
                            error_log('[template-tags] invalid_payload_key: ' . $variantRef . ' → ' . $k);
                            continue;
                        }
                        if (is_scalar($v)) {
                            $args[$k] = (string) $v;
                        }
                    }
                    if ($override['text'] !== '') {
                        $args['label'] = $override['text'];
                    }
                }
            }
        }

        $out = self::base($tag, $ref, $args, $site, $ctx, $entry, $term, $tokens, $raw, $locale);

        // html 覆盖整段结果；text 对纯文本型标签直接换文字
        if ($override['html'] !== '') {
            $out = Render::sanitizeHtml($override['html']);
        } elseif ($override['text'] !== '' && in_array($tag, self::TEXTY, true) && $out !== '') {
            $out = self::textOnly($out, $override['text']);
        }

        return $out;
    }

    private static function base(
        string $tag,
        string $ref,
        array $args,
        array $site,
        array $ctx,
        ?array $entry,
        ?array $term,
        array $tokens,
        string $raw,
        string $locale = ''
    ): string {
        $cls = isset($args['class']) && $args['class'] !== '1' ? ' class="' . Str::h((string) $args['class']) . '"' : '';

        return match ($tag) {
            'field' => self::fieldTag($ref, $args, $entry, $term, $ctx, $cls),
            'site' => self::siteTag($ref, $args, $site, $cls),
            'token' => self::tokenTag($ref, $tokens, $cls),
            'list' => self::listTag($ref, $args, $site, $cls),
            'media' => self::mediaTag($ref, $args, $site, $cls, $locale),
            'page' => self::pageTag($ref, $args, $site, $ctx, $entry, $tokens, $cls, $locale),
            'shop' => self::shopTag($ref, $args, $site),
            default => in_array($tag, self::LEGACY, true)
                ? Shortcodes::render($raw, $site)
                : $raw,
        };
    }

    /** 商城标签：[[shop:products list=8]] / [[shop:product <slug>]] / [[shop:cart]] / [[shop:checkout]] */
    private static function shopTag(string $ref, array $args, array $site): string
    {
        if (!class_exists('Shop')) {
            return '';
        }
        $ref = strtolower(trim($ref));
        switch ($ref) {
            case 'products':
            case 'list':
                return Shop::productsListHtml($site, $args);
            case 'categories':
            case 'category-nav':
                return Shop::categoriesHtml($site, $args);
            case 'related':
                $slug = (string) ($args['product'] ?? '');
                if ($slug === '') {
                    foreach ($args as $k => $_v) {
                        $slug = $k;
                        break;
                    }
                }
                return $slug !== '' ? Shop::relatedHtml($site, $slug, $args) : '';
            case 'cart':
                return Shop::cartHtml($site);
            case 'checkout':
                return Shop::checkoutHtml($site);
            case 'product':
                // [[shop:product <slug>]]：slug 是 args 的第一个 key（裸 token）
                $slug = '';
                foreach ($args as $k => $_v) {
                    $slug = $k;
                    break;
                }
                return $slug !== '' ? Shop::productDetailHtml($site, $slug) : '';
            default:
                // [[shop:<slug>]]：ref 即商品 slug
                return Shop::productDetailHtml($site, $ref);
        }
    }

    private static function fieldTag(string $ref, array $args, ?array $entry, ?array $term, array $ctx, string $cls): string
    {
        $data = is_array($entry['data'] ?? null) ? $entry['data'] : [];
        $as = strtolower((string) ($args['as'] ?? ''));
        $wrap = static function (string $text, string $def = '') use ($as, $cls): string {
            $t = $def !== '' ? $def : $as;
            if ($t === '' || $t === 'text' || $t === '1') {
                return Str::h($text);
            }
            $allowed = ['h1', 'h2', 'h3', 'h4', 'p', 'span', 'div', 'strong', 'em', 'li'];
            if (!in_array($t, $allowed, true)) {
                return Str::h($text);
            }
            return '<' . $t . $cls . '>' . Str::h($text) . '</' . $t . '>';
        };

        switch ($ref) {
            case 'title':
                $v = (string) ($data['title'] ?? '');
                if ($v === '' && $term !== null) {
                    $v = (string) ($term['name'] ?? '');
                }
                if ($v === '' && $entry !== null) {
                    $v = (string) ($entry['slug'] ?? '');
                }
                return $v === '' ? '' : $wrap($v);

            case 'body':
                if ($entry === null) {
                    return $term !== null ? Str::h((string) ($term['description'] ?? '')) : '';
                }
                return Render::entryBody($entry, $ctx);

            case 'excerpt':
            case 'summary':
                $len = isset($args['limit']) ? max(20, min(600, (int) $args['limit'])) : 120;
                $src = $data['summary'] ?? ($data['body'] ?? '');
                if ($ref === 'summary' && trim((string) (is_scalar($src) ? $src : '')) !== '') {
                    return $wrap((string) $src);
                }
                $text = Render::excerpt($src, $len);
                return $text === '' ? '' : $wrap($text, (string) ($as !== '' ? $as : 'p'));

            case 'date':
                $iso = (string) ($entry['published_at'] ?? $entry['updated_at'] ?? '');
                return $iso === '' ? '' : $wrap(Views::time($iso), (string) ($as !== '' ? $as : 'span'));

            case 'slug':
                return $entry !== null ? Str::h((string) ($entry['slug'] ?? '')) : '';

            case 'url':
                $href = self::entryUrl($entry);
                if ($href === '') {
                    return '';
                }
                if (isset($args['link']) || $as === 'a' || $as === 'link') {
                    $label = (string) ($args['label'] ?? (string) ($data['title'] ?? $href));
                    return '<a href="' . Str::h($href) . '"' . $cls . '>' . Str::h($label) . '</a>';
                }
                return '<a href="' . Str::h($href) . '"' . $cls . '>' . Str::h($href) . '</a>';

            default:
                // 其它自定义字段：直接取值，纯文本输出
                $v = $data[$ref] ?? null;
                if (is_array($v)) {
                    return '';
                }
                return $v === null || $v === '' ? '' : $wrap((string) $v);
        }
    }

    private static function siteTag(string $ref, array $args, array $site, string $cls): string
    {
        $siteId = (string) ($site['id'] ?? '');
        switch ($ref) {
            case 'name':
                $v = (string) ($site['name'] ?? '');
                return $v === '' ? '' : '<span' . $cls . '>' . Str::h($v) . '</span>';
            case 'url':
                $v = $siteId !== '' ? Sites::baseUrl($siteId) : '';
                $label = (string) ($args['label'] ?? $v);
                return $v === '' ? '' : '<a href="' . Str::h($v) . '"' . $cls . '>' . Str::h($label) . '</a>';
            case 'year':
                return '<span' . $cls . '>' . date('Y') . '</span>';
            default:
                return '';
        }
    }

    private static function tokenTag(string $ref, array $tokens, string $cls): string
    {
        if (!isset(Templates::SLOTS[$ref])) {
            return '';
        }
        $v = $tokens[$ref] ?? (Templates::SLOTS[$ref]['default'] ?? '');
        if (is_array($v)) {
            return '';
        }
        return '<span' . $cls . '>' . Str::h((string) $v) . '</span>';
    }

    private static function listTag(string $ref, array $args, array $site, string $cls): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '') {
            return '';
        }
        $limit = isset($args['limit']) ? max(1, min(50, (int) $args['limit'])) : 5;
        if ($limit <= 0) {
            return '';
        }
        try {
            $collection = Collections::get($siteId, $ref !== '' && $ref !== '1' ? $ref : 'posts');
        } catch (Throwable) {
            return '';
        }
        $entries = Entries::publicList($siteId, $collection, $limit, 0);
        if ($entries === []) {
            return '';
        }
        $items = '';
        foreach ($entries as $e) {
            $data = is_array($e['data'] ?? null) ? $e['data'] : [];
            $title = (string) ($data['title'] ?? $e['slug'] ?? '');
            $href = self::entryUrl($e);
            $date = (string) ($e['published_at'] ?? '');
            $items .= '<li><a href="' . Str::h($href) . '">' . Str::h($title) . '</a>'
                . ($date !== '' ? ' <span class="tag-date">' . Str::h(Views::time($date)) . '</span>' : '')
                . '</li>';
        }
        return '<ul class="tag-list"' . $cls . '>' . $items . '</ul>';
    }

    private static function mediaTag(string $ref, array $args, array $site, string $cls, string $locale = ''): string
    {
        $siteId = (string) ($site['id'] ?? '');
        if ($siteId === '' || $ref === '') {
            return '';
        }
        try {
            // 多语言：按访客语言取媒体版（命中 locale → 回落默认 NULL → 回落任意 active）；locale 空走原 byRef
            $asset = $locale !== '' ? Asset::byRefLocale($siteId, $ref, $locale) : Asset::byRef($siteId, $ref);
        } catch (Throwable) {
            return '';
        }
        if ($asset === null || (string) ($asset['status'] ?? '') !== 'active') {
            return '';
        }
        $ttl = isset($args['ttl']) ? max(60, min(86400, (int) $args['ttl'])) : 900;
        $url = Asset::publicUrl($asset, '', $ttl);

        if (isset($args['url'])) {
            return Str::h($url);
        }
        if (isset($args['link'])) {
            $label = (string) ($args['label'] ?? (string) ($asset['name'] ?? ''));
            return '<a href="' . Str::h($url) . '"' . $cls . ' rel="nofollow">' . Str::h($label) . '</a>';
        }
        $alt = (string) ($args['alt'] ?? ($asset['alt'] ?? $asset['name'] ?? ''));
        return '<img src="' . Str::h($url) . '" alt="' . Str::h($alt) . '"' . $cls . ' loading="lazy">';
    }

    // ------------------------------------------------------------ 工具

    /** @return array{0:string,1:array<string,string>} */
    private static function parse(string $rest): array
    {
        $rest = trim($rest);
        $pos = strcspn($rest, " \t\n");
        $ref = substr($rest, 0, $pos);
        $tail = trim(substr($rest, $pos));
        return [$ref, $tail === '' ? [] : self::args($tail)];
    }

    /** 参数解析：支持 key=value、key="带 空格"、裸 key */
    private static function args(string $raw): array
    {
        $out = [];
        $len = strlen($raw);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && ctype_space($raw[$i])) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            $start = $i;
            while ($i < $len && !ctype_space($raw[$i]) && $raw[$i] !== '=') {
                $i++;
            }
            $key = strtolower(substr($raw, $start, $i - $start));
            $val = '1';
            if ($i < $len && $raw[$i] === '=') {
                $i++;
                if ($i < $len && ($raw[$i] === '"' || $raw[$i] === "'")) {
                    $q = $raw[$i];
                    $i++;
                    $s = $i;
                    while ($i < $len && $raw[$i] !== $q) {
                        $i++;
                    }
                    $val = substr($raw, $s, $i - $s);
                    $i++;
                } else {
                    $s = $i;
                    while ($i < $len && !ctype_space($raw[$i])) {
                        $i++;
                    }
                    $val = substr($raw, $s, $i - $s);
                }
            }
            if ($key !== '') {
                $out[$key] = $val;
            }
        }
        return $out;
    }

    /**
     * when="device=mobile" / when="country!=CN; language in zh-CN,en"
     * 支持每一条前加 ! 取反（如 when="!soul:fb-ad-target"），
     * 支持受众条件组引用 soul:名称（取活动组条件命中判定）。
     */
    private static function when(string $expr, array $ctx, array $site = []): bool
    {
        $siteId = (string) ($site['id'] ?? '');
        $pieces = 0;
        foreach (explode(';', $expr) as $piece) {
            $piece = trim($piece);
            if ($piece === '') {
                continue;
            }
            $pieces++;
            $negate = false;
            if (str_starts_with($piece, '!')) {
                $negate = true;
                $piece = trim(substr($piece, 1));
            }
            $hit = false;
            if (preg_match('#^soul:([A-Za-z0-9_\\-]{1,120})$#', $piece, $m)) {
                $conds = null;
                if ($siteId !== '' && class_exists('Souls')) {
                    $conds = Souls::conditionsByName($siteId, $m[1]);
                }
                $hit = $conds !== null && $conds !== [] && Conditions::matches($conds, $ctx);
            } else {
                if (!preg_match('#^([a-z_.][a-z0-9_.]*)\s*(!=|>=|<=|=|>|<|\bin\b|\bnot_in\b)\s*(.+)$#i', $piece, $m)) {
                    return false;
                }
                $field = strtolower(trim($m[1]));
                $rawOp = strtolower(trim($m[2]));
                $rawVal = trim($m[3], " \t\"'");
                $op = match ($rawOp) {
                    '=' => 'eq',
                    '!=' => 'neq',
                    '>' => 'gt',
                    '>=' => 'gte',
                    '<' => 'lt',
                    '<=' => 'lte',
                    'in' => 'in',
                    'not_in' => 'not_in',
                    default => 'eq',
                };
                $value = $op === 'in' || $op === 'not_in'
                    ? array_values(array_filter(array_map('trim', explode(',', $rawVal)), static fn (string $s): bool => $s !== ''))
                    : $rawVal;
                $one = ['all' => [['field' => $field, 'op' => $op, 'value' => $value]]];
                // 机器判定字段（is_bot/risk_score 之类）在 Conditions 里会被拒绝，这里直接当作不成立
                try {
                    Conditions::assert($one);
                    $hit = Conditions::matches($one, $ctx);
                } catch (Throwable $e) {
                    error_log('[template-tags] when 条件被拒：' . $expr . ' → ' . $e->getMessage());
                    return false;
                }
            }
            if ($negate) {
                $hit = !$hit;
            }
            if (!$hit) {
                return false;
            }
        }
        return $pieces > 0;
    }

    /**
     * [[page:slug]]：引用本站 pages 集合里某个已发布条目的 body（发布快照）。
     * 支持通用 when（含 soul: 与 !）、variant 覆盖；body 内标签按当前条目上下文再展开（深度限 3）。
     */
    private static function pageTag(
        string $ref,
        array $args,
        array $site,
        array $ctx,
        ?array $entry,
        array $tokens,
        string $cls,
        string $locale = ''
    ): string {
        static $depth = 0;
        $siteId = (string) ($site['id'] ?? '');
        $slug = trim($ref);
        if ($siteId === '' || $slug === '' || $depth >= 3) {
            return '';
        }
        try {
              $col = Db::one("SELECT * FROM collections WHERE site_id = ? AND slug = 'pages'", [$siteId]);
            if ($col === null) {
                return '';
            }
              $page = Entries::publicFind($siteId, $col, $slug);
              if ($page === null) {
                  return '';
              }
              // 条目级内容变体：[[page:x]] 引用的是「本体」，命中受众条件组时用变体内容替换
              [$variant] = Variants::forEntry($siteId, (string) ($page['id'] ?? ''), $ctx);
              if ($variant !== null) {
                  Variants::bump((string) $variant['id']);
                  $page = Variants::apply($page, $variant);
                  // 访问日志：模板里引用的页面命中了内容变体，记下是哪个变体、哪条规则
                  $vm = Analytics::variantMeta($variant, 'variant');
                  $vm['rule_text'] = trim('页面 ' . $slug . ($vm['rule_text'] !== '' ? ' · ' . $vm['rule_text'] : ''));
                  Analytics::attachDecision($siteId, $vm);
              }
              $html = Render::entryBody($page, $ctx, false);
            if (trim($html) === '') {
                return '';
            }
            $depth++;
            try {
                // 动态：用当前条目上下文展开 body 里的模板标签（如 [[field:title]]）
                $html = self::renderBody($html, $site, $ctx, $entry, null, $tokens, $locale);
            } finally {
                $depth--;
            }
            if ($cls !== '' && $html !== '') {
                return '<div' . $cls . '>' . $html . '</div>';
            }
            return $html;
        } catch (Throwable $e) {
            error_log('[template-tags] page:' . $slug . ' 渲染失败 → ' . $e->getMessage());
            return '';
        }
    }

    private static function entryUrl(?array $entry): string
    {
        if ($entry === null) {
            return '';
        }
        $slug = (string) ($entry['slug'] ?? '');
        if ($slug === '') {
            return '';
        }
        $pattern = (string) ($entry['collection_pattern'] ?? '');
        if ($pattern !== '' && str_contains($pattern, '{slug}')) {
            return str_replace('{slug}', rawurlencode($slug), $pattern);
        }
        return ((string) ($entry['collection_slug'] ?? '') === 'pages')
            ? '/p/' . rawurlencode($slug)
            : '/post/' . rawurlencode($slug);
    }

    /** 把一段渲染好的 HTML 的可见文字换掉，保留标签结构 */
    private static function textOnly(string $html, string $text): string
    {
        if (!preg_match('#^<([a-z0-9]+)([^>]*)>(.*)</\1>$#is', $html, $m)) {
            return Str::h($text);
        }
        return '<' . $m[1] . $m[2] . '>' . Str::h($text) . '</' . $m[1] . '>';
    }
}
