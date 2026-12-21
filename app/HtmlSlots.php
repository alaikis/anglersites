<?php
declare(strict_types=1);

/* ============================================================
 * 条目 HTML 元素化编辑（命名槽位）
 *
 * 把一段手写 HTML 里的可编辑元素提取成「命名槽位」，用户改字段后按
 * data-as-slot 锚点精准写回，其余 HTML 原样保留。
 * 纯字符串/正则，不依赖 DOM 扩展；首版只处理叶子元素 / <a> / <img>。
 *
 * 关键不变式：
 *  - 锚点 data-as-slot 幂等注入（已有同名则复用，不重复加）
 *  - apply 只做「定位锚点开标签 → 换其文字或白名单属性」，绝不全页盲替
 *  - 写回值经 Str::h 转义，link/image 的 href/src 用白名单协议过滤
 * ============================================================ */

final class HtmlSlots
{
    /** 锚点属性名（避开 Elementor 的 data-el-* 前缀） */
    public const ANCHOR_ATTR = 'data-as-slot';

    /** 可编辑白名单属性（apply 只动这些，其余属性与标签结构原样保留） */
    private const EDITABLE_ATTRS = ['href', 'src', 'alt'];

    private const TAG_RE = '/<(\/?)([a-zA-Z][a-zA-Z0-9]*)([^>]*?)>/s';

    /**
     * 默认槽位规则：命中 .h5l-hero 命名空间的整组；通用兜底另见 fallbackSlots()。
     * @return array<int,array{key:string,label:string,match:string,kind:string}>
     */
    public static function defaultRules(): array
    {
        return [
            ['key' => 'title', 'label' => '主标题', 'match' => '.h5l-title', 'kind' => 'text'],
            ['key' => 'eyebrow', 'label' => '眉标', 'match' => '.h5l-eyebrow', 'kind' => 'text'],
            ['key' => 'lead', 'label' => '副标题', 'match' => '.h5l-lead', 'kind' => 'text'],
            ['key' => 'btn1', 'label' => '主按钮', 'match' => '.h5l-btn-primary', 'kind' => 'link'],
            ['key' => 'btn2', 'label' => '次按钮', 'match' => '.h5l-btn-line', 'kind' => 'link'],
            ['key' => 'social', 'label' => '社交证明', 'match' => '.h5l-social-text', 'kind' => 'text'],
            ['key' => 'hero_cards', 'label' => '卡片区（嵌套）', 'match' => '.h5l-hero-cards', 'kind' => 'html'],
            ['key' => 'card1_tag', 'label' => '卡片1·标签', 'match' => '.h5l-card-1 .h5l-tag', 'kind' => 'text'],
            ['key' => 'card1_name', 'label' => '卡片1·名称', 'match' => '.h5l-card-1 .h5l-card-name', 'kind' => 'text'],
            ['key' => 'card1_price', 'label' => '卡片1·价格', 'match' => '.h5l-card-1 .h5l-card-price', 'kind' => 'text'],
            ['key' => 'card2_tag', 'label' => '卡片2·标签', 'match' => '.h5l-card-2 .h5l-tag', 'kind' => 'text'],
            ['key' => 'card2_name', 'label' => '卡片2·名称', 'match' => '.h5l-card-2 .h5l-card-name', 'kind' => 'text'],
            ['key' => 'card2_price', 'label' => '卡片2·价格', 'match' => '.h5l-card-2 .h5l-card-price', 'kind' => 'text'],
            ['key' => 'card3_tag', 'label' => '卡片3·标签', 'match' => '.h5l-card-3 .h5l-tag', 'kind' => 'text'],
            ['key' => 'card3_name', 'label' => '卡片3·名称', 'match' => '.h5l-card-3 .h5l-card-name', 'kind' => 'text'],
            ['key' => 'card3_price', 'label' => '卡片3·价格', 'match' => '.h5l-card-3 .h5l-card-price', 'kind' => 'text'],
        ];
    }

    /**
     * 提取可编辑槽位并幂等注入锚点。
     * 命中 .h5l-hero 用命名规则；否则用通用叶子兜底。
     * @return array{slots:array<int,array>,html_anchored:string}
     */
    public static function extract(string $html): array
    {
        $html = self::anchorAll($html);
        if ($html !== '' && str_contains($html, 'h5l-hero')) {
            $slots = self::slotsFromRules($html, self::defaultRules());
            return ['slots' => $slots, 'html_anchored' => $html];
        }
        $slots = self::fallbackSlots($html);
        return ['slots' => $slots, 'html_anchored' => $html];
    }

    /**
     * 按锚点局部写回。
     * @param array<string,mixed> $values key => 新值；text 传字符串，link 传 ['text','href']，image 传 ['src','alt']
     * @return array{html:string,changed:int,missing:string[]}
     */
    public static function apply(string $html, array $values): array
    {
        $html = self::anchorAll($html);
        $changed = 0;
        $missing = [];
        foreach ($values as $key => $val) {
            $key = (string) $key;
            $res = self::replaceAnchor($html, $key, $val);
            if ($res === null) {
                $missing[] = $key;
                continue;
            }
            $html = $res;
            $changed++;
        }
        return ['html' => $html, 'changed' => $changed, 'missing' => $missing];
    }

    /* ---------------- 提取 ---------------- */

    /** 按命名规则定位每个槽位（要求开标签已含对应 class，才认作可编辑叶子） */
    private static function slotsFromRules(string $html, array $rules): array
    {
        $out = [];
        foreach ($rules as $r) {
            $slot = self::locate($html, $r);
            if ($slot !== null) {
                $out[] = $slot;
            }
        }
        return $out;
    }

    /** 通用兜底：首个 h1/h2 → title、叶子 p → lead、叶子 a → link_N、叶子 img/picture → img_N（均跳过含嵌套的候选） */
    private static function fallbackSlots(string $html): array
    {
        $out = [];
        $linkN = 0;
        $imgN = 0;
        $title = $lead = false;
        foreach (self::walkOpenTags($html) as $t) {
            $name = strtolower((string) $t['name']);
            if (self::isVoid($name) && $name !== 'img') {
                continue;
            }
            $leaf = in_array($name, ['img', 'picture'], true) ? true : !($t['hasChild'] ?? false);
            if ($leaf && in_array($name, ['h1', 'h2'], true) && !$title) {
                $out[] = self::slot($html, $t, 'title', '标题', 'text');
                $title = true;
            } elseif ($leaf && $name === 'p' && !$lead) {
                $out[] = self::slot($html, $t, 'lead', '正文', 'text');
                $lead = true;
            } elseif ($leaf && $name === 'a') {
                $linkN++;
                $out[] = self::slot($html, $t, 'link_' . $linkN, '链接 ' . $linkN, 'link');
            } elseif (in_array($name, ['img', 'picture'], true)) {
                $imgN++;
                // picture 取内部 <img> 的 src；img 直接取 src
                $kind = $name === 'picture' ? 'image' : 'image';
                $label = ($name === 'picture' ? '响应式图片 ' : '图片 ') . $imgN;
                $out[] = self::slot($html, $t, 'img_' . $imgN, $label, $kind);
            }
        }
        return $out;
    }

    /* ---------------- 定位 ---------------- */

    /** 找含目标 class 的开标签 → 槽位（叶子才产 text；a 产 link、img 产 image，均含可编辑属性） */
    private static function locate(string $html, array $rule): ?array
    {
        $match = $rule['match'];
        $cls = self::lastClassOf($match);
        if ($cls === '') {
            return null;
        }
        $anchor = self::ANCHOR_ATTR . '="' . $rule['key'] . '"';
        // 锚点已唯一标识目标开标签：直接按锚点定位开标签，再校验其含目标 class
        if (!preg_match('/<[a-zA-Z][a-zA-Z0-9]*\b[^>]*' . preg_quote($anchor, '/') . '[^>]*>/s', $html, $m)) {
            return null;
        }
        $openTag = (string) $m[0];
        $openStart = (int) strpos($html, $openTag);
        $name = strtolower((string) preg_replace('/^<([a-zA-Z0-9]+).*/', '$1', $openTag));
        $kind = $rule['kind'];
        $attrs = self::openTagAttrs($openTag);
        if (!self::tagHasClass($attrs, $cls)) {
            return null;
        }
        if ($kind === 'text' && !self::isLeaf($html, $openStart, $name)) {
            return null; // 含嵌套标记 → 跳过（html 类型允许嵌套）
        }
        return self::slotFromOpenTag($html, $openStart, $openTag, $name, $kind, $rule['key'], $rule['label'], $match);
    }

    /** 由开标签起点构造槽位：text 取内文本；link 取 href；image 取 src；html 取原始 innerHTML */
    private static function slotFromOpenTag(string $html, int $openStart, string $openTag, string $name, string $kind, string $key, string $label, string $selector): array
    {
        $slot = ['key' => $key, 'label' => $label, 'selector' => $selector, 'kind' => $kind, 'value' => ''];
        if ($kind === 'link') {
            $attrs = self::openTagAttrs($openTag);
            $slot['value'] = (string) ($attrs['href'] ?? '');
            $slot['attrs'] = ['href'];
            $slot['text'] = self::innerText($html, $openStart, $openTag, $name);
        } elseif ($kind === 'image') {
            $attrs = self::openTagAttrs($openTag);
            $slot['value'] = (string) ($attrs['src'] ?? '');
            $slot['attrs'] = ['src', 'alt'];
            $slot['alt'] = (string) ($attrs['alt'] ?? '');
        } elseif ($kind === 'html') {
            // 嵌套块：value = 原始 innerHTML（开闭标签间的内容），供用户在 textarea 里编辑
            $openEnd = $openStart + strlen($openTag);
            $close = self::findCloseTag($html, $name, $openEnd);
            if ($close !== -1) {
                $slot['value'] = substr($html, $openEnd, $close - $openEnd);
            } else {
                $slot['value'] = '';
            }
            $slot['attrs'] = [];
        } else {
            $slot['value'] = self::innerText($html, $openStart, $openTag, $name);
        }
        return $slot;
    }

    /** 通用兜底用：由已定位的开标签信息构造槽位 */
    private static function slot(string $html, array $t, string $key, string $label, string $kind): array
    {
        $openTag = '<' . $t['name'];
        if (!empty($t['attrstr'])) {
            $openTag .= ' ' . $t['attrstr'];
        }
        $openTag .= '>';
        $slot = ['key' => $key, 'label' => $label, 'selector' => '<' . strtolower($t['name']) . '>', 'kind' => $kind, 'value' => ''];
        if ($kind === 'link') {
            $attrs = self::openTagAttrs($openTag);
            $slot['value'] = (string) ($attrs['href'] ?? '');
            $slot['attrs'] = ['href'];
            $slot['text'] = self::innerText($html, (int) $t['start'], $openTag, strtolower($t['name']));
        } elseif ($kind === 'image') {
            $attrs = self::openTagAttrs($openTag);
            $slot['value'] = (string) ($attrs['src'] ?? '');
            $slot['attrs'] = ['src', 'alt'];
            $slot['alt'] = (string) ($attrs['alt'] ?? '');
        } elseif ($kind === 'html') {
            $openEnd = (int) $t['start'] + strlen($openTag);
            $close = self::findCloseTag($html, strtolower($t['name']), $openEnd);
            $slot['value'] = $close !== -1 ? substr($html, $openEnd, $close - $openEnd) : '';
            $slot['attrs'] = [];
        } else {
            $slot['value'] = self::innerText($html, (int) $t['start'], $openTag, strtolower($t['name']));
        }
        return $slot;
    }

    /* ---------------- 锚点注入（幂等） ---------------- */

    /** 给命名规则/兜底目标开标签注入 data-as-slot（已有同名锚点则不动） */
    private static function anchorAll(string $html): string
    {
        if ($html === '' || !str_contains($html, '<')) {
            return $html;
        }
        if (str_contains($html, 'h5l-hero')) {
            return self::injectRuleAnchors($html, self::defaultRules());
        }
        return self::injectFallbackAnchors($html);
    }

    private static function injectRuleAnchors(string $html, array $rules): string
    {
        foreach ($rules as $r) {
            $html = self::ensureAnchor($html, $r['key'], self::lastClassOf($r['match']));
        }
        return $html;
    }

    private static function injectFallbackAnchors(string $html): string
    {
        $seq = [];
        return (string) preg_replace_callback(self::TAG_RE, static function (array $m) use (&$seq): string {
            // 仅处理开标签（非闭合）：group1 是 '/'（开标签为空，闭合为 '/'）
            if ((string) ($m[1] ?? '') === '/') {
                return $m[0];
            }
            $name = strtolower((string) ($m[2] ?? ''));
            if (!self::isEditableTag($name)) {
                return $m[0];
            }
            $key = self::fallbackKey($name, $seq);
            if ($key === '' || str_contains($m[0], ' data-as-slot=')) {
                return $m[0];
            }
            // 在 > 前插入锚点
            return substr($m[0], 0, -1) . ' data-as-slot="' . $key . '">';
        }, $html);
    }

    /** 在第一个含目标 class 的开标签里插入锚点（已存在同名锚点则原样返回） */
    private static function ensureAnchor(string $html, string $key, string $cls): string
    {
        if ($cls === '') {
            return $html;
        }
        $anchor = ' ' . self::ANCHOR_ATTR . '="' . $key . '"';
        // 目标开标签：含目标 class 的开标签（首个命中即注入）
        $re = '/<([a-zA-Z][a-zA-Z0-9]*)([^>]*\bclass\s*=\s*"[^"]*\b' . preg_quote($cls, '/') . '\b[^"]*"[^>]*)>/s';
        $done = false;
        $out = (string) preg_replace_callback($re, static function (array $m) use ($anchor, &$done): string {
            if ($done || str_contains($m[0], self::ANCHOR_ATTR . '="' . $m[1])) {
                return $m[0];
            }
            // 若该开标签已带任意 data-as-slot，不重复注入（保持幂等）
            if (str_contains($m[0], self::ANCHOR_ATTR)) {
                return $m[0];
            }
            $done = true;
            return '<' . $m[1] . $m[2] . $anchor . '>';
        }, $html);
        return $out;
    }

    /** 兜底 key：p→lead（首段），a→link_N，img→img_N，h1/h2→title */
    private static function fallbackKey(string $name, array &$seq): string
    {
        switch ($name) {
            case 'h1':
            case 'h2':
                if (!isset($seq['title'])) {
                    $seq['title'] = true;
                    return 'title';
                }
                return '';
            case 'p':
                if (isset($seq['lead'])) {
                    return '';
                }
                $seq['lead'] = true;
                return 'lead';
            case 'a':
                $seq['a'] = (int) ($seq['a'] ?? 0) + 1;
                return 'link_' . $seq['a'];
            case 'img':
                $seq['img'] = (int) ($seq['img'] ?? 0) + 1;
                return 'img_' . $seq['img'];
        }
        return '';
    }

    /* ---------------- 写回 ---------------- */

    /** 把 data-as-slot="key" 元素的文本/白名单属性替换为 $val；定位不到返回 null */
    private static function replaceAnchor(string $html, string $key, mixed $val): ?string
    {
        $anchor = self::ANCHOR_ATTR . '="' . $key . '"';
        // 锚点唯一标识目标开标签：按锚点定位开标签（跨行用 /s）
        if (!preg_match('/<[a-zA-Z][a-zA-Z0-9]*\b[^>]*' . preg_quote($anchor, '/') . '[^>]*>/s', $html, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $openStart = $m[0][1];
        $openTag = (string) $m[0][0];
        $openLen = strlen($openTag);
        $name = strtolower((string) preg_replace('/^<([a-zA-Z0-9]+).*/', '$1', $openTag));
        $openEnd = $openStart + $openLen;

        // 文本类：换开闭标签间的纯文本（保留原标签与属性）
        if (is_string($val)) {
            $close = self::findCloseTag($html, $name, $openEnd);
            if ($close === -1) {
                return null;
            }
            $escaped = Str::h($val);
            return substr($html, 0, $openEnd) . $escaped . substr($html, $close);
        }

        // 结构化值（link/image/html）：改白名单属性或 innerHTML
        $newOpen = $openTag;
        if (is_array($val) && isset($val['html'])) {
            // html kind：替换开闭标签间的原始 innerHTML（经 Str::h 反转义后安全注入）
            $close = self::findCloseTag($html, $name, $openEnd);
            if ($close === -1) {
                return null;
            }
            $newInner = self::sanitizeHtmlFragment((string) $val['html']);
            return substr($html, 0, $openEnd) . $newInner . substr($html, $close);
        }
        foreach (self::EDITABLE_ATTRS as $attr) {
            $newVal = is_array($val) ? (string) ($val[$attr] ?? '') : '';
            if ($newVal === '' && !isset($val[$attr])) {
                continue;
            }
            if (!self::isSafeAttrValue($attr, $newVal)) {
                return null;
            }
            $newOpen = self::setAttr($newOpen, $attr, $newVal);
        }
        // 若同时给了文字（link 的 text）：替换内文本
        if (is_array($val) && isset($val['text'])) {
            $newOpenLen = strlen($newOpen);
            $before = substr_replace($html, $newOpen, $openStart, $openLen);
            $newOpenEnd = $openStart + $newOpenLen;
            $close2 = self::findCloseTag($before, $name, $newOpenEnd);
            if ($close2 !== -1) {
                return substr($before, 0, $newOpenEnd) . Str::h((string) $val['text']) . substr($before, $close2);
            }
        }
        // 仅换开标签属性
        return substr($html, 0, $openStart) . $newOpen . substr($html, $openEnd);
    }

    /** 在开标签串里设置/移除某属性（null=移除），值经 Str::h */
    private static function setAttr(string $openTag, string $attr, ?string $value): string
    {
        if ($value === null) {
            return (string) preg_replace('/\b' . $attr . '\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $openTag);
        }
        if (preg_match('/\b' . $attr . '\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', $openTag)) {
            return (string) preg_replace('/\b' . $attr . '\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', $attr . '="' . Str::h($value) . '"', $openTag, 1);
        }
        // 无该属性：插到 > 前
        return (string) preg_replace('/\s*>\s*$/s', ' ' . $attr . '="' . Str::h($value) . '">', $openTag, 1);
    }

    /** 属性值白名单：href/src 只认站内 / 或 https?（防 javascript: 注入）；alt 原样 */
    private static function isSafeAttrValue(string $attr, string $value): bool
    {
        if ($attr === 'alt') {
            return strlen($value) <= 500;
        }
        if ($attr === 'href' || $attr === 'src') {
            $v = trim($value);
            if ($v === '' || str_starts_with($v, '/') || str_starts_with($v, '#') || str_starts_with($v, '?')) {
                return true;
            }
            return (bool) preg_match('#^https?://#i', $v);
        }
        return false;
    }

    /* ---------------- 开标签/闭标签/叶子 工具 ---------------- */

    /** 遍历所有开标签，产出 [name, attrstr, start, seq, hasChild] 供兜底用 */
    private static function walkOpenTags(string $html): array
    {
        $tags = [];
        $seq = 0;
        if (preg_match_all(self::TAG_RE, $html, $m, PREG_OFFSET_CAPTURE)) {
            $hits = $m[0];
            $slashes = $m[1];
            $names = $m[2];
            $attrs = $m[3] ?? [];
            foreach ($hits as $i => $hit) {
                $raw = (string) $hit[0];
                // 闭合标签 / 空组：跳过
                if (str_starts_with($raw, '</') || ((string) ($slashes[$i][0] ?? '') === '' && (string) ($names[$i][0] ?? '') === '')) {
                    continue;
                }
                $name = (string) ($names[$i][0] ?? '');
                $attrstr = (string) ($attrs[$i][0] ?? '');
                $start = (int) $hit[1];
                $tags[] = [
                    'name' => $name,
                    'attrstr' => $attrstr,
                    'start' => $start,
                    'seq' => $seq++,
                    'hasChild' => self::hasChildTags(['name' => $name, 'start' => $start], $html),
                ];
            }
        }
        return $tags;
    }

    /** 开标签内是否已含子标签（判断叶子）：取开标签到闭标签之间再扫 < */
    private static function hasChildTags(array $t, string $html): bool
    {
        $name = strtolower((string) $t['name']);
        if (self::isVoid($name)) {
            return false;
        }
        $openEnd = (int) ($t['start'] ?? 0);
        $gt = strpos($html, '>', $openEnd);
        if ($gt === false) {
            return false;
        }
        $gt++;
        $close = self::findCloseTag($html, $name, $gt);
        if ($close === -1) {
            return false;
        }
        $inner = substr($html, $gt, $close - $gt);
        return (bool) preg_match('/<[a-zA-Z][a-zA-Z0-9]*(\s[^>]*)?>/s', $inner);
    }

    /** 判断含目标锚点的开标签是否叶子（其内文本无子标签） */
    private static function isLeaf(string $html, int $openStart, string $name): bool
    {
        if (self::isVoid($name)) {
            return true;
        }
        $openEnd = strpos($html, '>', $openStart);
        if ($openEnd === false) {
            return false;
        }
        $openEnd++;
        $close = self::findCloseTag($html, $name, $openEnd);
        if ($close === -1) {
            return false;
        }
        $inner = substr($html, $openEnd, $close - $openEnd);
        return !preg_match('/<[a-zA-Z][a-zA-Z0-9]*(\s[^>]*)?>/s', $inner);
    }

    /** 从 $start 起找 <name> 的闭标签，返回闭标签起点（int 偏移）；找不到返回 -1 */
    private static function findCloseTag(string $html, string $name, int $start): int
    {
        if ($start < 0 || $start >= strlen($html)) {
            return -1;
        }
        $depth = 1;
        $pos = $start;
        $len = strlen($html);
        $openRe = '/<' . $name . '\b[^>]*>/is';
        $closeRe = '/<\/' . $name . '>/is';
        while ($pos < $len) {
            $open = preg_match($openRe, $html, $mo, PREG_OFFSET_CAPTURE, $pos);
            $close = preg_match($closeRe, $html, $mc, PREG_OFFSET_CAPTURE, $pos);
            $openPos = $open ? $mo[0][1] : -1;
            $closePos = $close ? $mc[0][1] : -1;
            if ($openPos !== -1 && ($closePos === -1 || $openPos < $closePos)) {
                $depth++;
                $pos = $openPos + strlen((string) $mo[0][0]);
                continue;
            }
            if ($closePos === -1) {
                return -1;
            }
            $depth--;
            if ($depth === 0) {
                return $closePos;
            }
            $pos = $closePos + strlen((string) $mc[0][0]);
        }
        return -1;
    }

    /** 开标签到闭标签之间的纯文本（剥子标签，HTML 实体解码后 trim） */
    private static function innerText(string $html, int $openStart, string $openTag, string $name): string
    {
        $openEnd = strpos($html, $openTag, $openStart);
        if ($openEnd === false) {
            return '';
        }
        $openEnd += strlen($openTag);
        $close = self::findCloseTag($html, $name, $openEnd);
        if ($close === -1) {
            // 自闭合（img/a 无内文）：取空
            return '';
        }
        $inner = substr($html, $openEnd, $close - $openEnd);
        $inner = (string) preg_replace('/<[^>]+>/', '', $inner);
        return trim(html_entity_decode($inner, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** 开标签串 → 属性名（不含前导 < 与闭合 >） */
    private static function openTagAttrs(string $openTag): array
    {
        $inner = trim((string) preg_replace('/^<|\/?>$/s', '', $openTag));
        return HtmlAssets::parseAttrs($inner);
    }

    /** 开标签的属性串里是否含目标 class */
    private static function tagHasClass(array $attrs, string $cls): bool
    {
        if ($cls === '') {
            return false;
        }
        $have = (string) ($attrs['class'] ?? '');
        return preg_match('/(^|\s)' . preg_quote($cls, '/') . '(\s|$)/', $have) === 1;
    }

    private static function lastClassOf(string $sel): string
    {
        $parts = preg_split('/\s+/', trim($sel));
        $last = (string) end($parts);
        return str_starts_with($last, '.') ? substr($last, 1) : '';
    }

    private static function isEditableTag(string $name): bool
    {
        return in_array($name, ['h1', 'h2', 'h3', 'p', 'a', 'img', 'picture', 'section', 'div', 'article', 'span', 'figure'], true);
    }

    private static function isVoid(string $name): bool
    {
        return in_array($name, ['img', 'br', 'hr', 'input', 'meta', 'link', 'source'], true);
    }

    /**
     * html kind 专用：清理用户编辑的 HTML 片段（嵌套元素槽位）。
     * 保留安全标签/属性，剥离 script/事件处理器/javascript: 协议。
     */
    private static function sanitizeHtmlFragment(string $frag): string
    {
        // 去掉 <script>…</script>
        $frag = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $frag);
        // 去掉所有 on* 事件处理器
        $frag = preg_replace('/\son\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $frag);
        // 把 javascript: 协议换成 #
        $frag = preg_replace('/(href|src)\s*=\s*(?:"|\')?\s*javascript:/i', '$1="#"', $frag);
        return $frag;
    }
}
