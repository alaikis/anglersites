<?php
declare(strict_types=1);

/**
 * 前台可视化测试面板：管理员用模拟访客身份看站点会渲染成什么样。
 *
 * 安全与合规边界：
 *   - 默认关闭，需站点管理员在后台显式开启；
 *   - 只对站点 owner / admin 生效，且必须带有效签名（HMAC + 时效）；
 *   - 预览请求不写访问统计、不消耗 A/B 真实桶、不触发限流；
 *   - 面板里只出现访客可见维度（设备 / 地区 / 语言 / 来源 / UTM / 新老访客 / 桶），
 *     不出现 is_bot / risk_score / 审核员等机器判定字段，也绝不提供任何审核规避入口。
 *
 * 诊断面板是纯只读复算：拿当前模拟上下文去跑一遍条件求值，不改变任何线上判定结果。
 */
final class Preview
{
    public const TTL = 1800;
    public const COOKIE = 'ac_preview_bucket';
    public const ROLES = ['owner', 'admin'];

    /** @var bool 本次请求是否处于预览态 */
    private static bool $active = false;
    /** @var array 本次请求的模拟覆盖 */
    private static array $overrides = [];

    public static function enabled(string $siteId): bool
    {
        return (bool) (Settings::all($siteId)['preview_enabled'] ?? false);
    }

    public static function setEnabled(string $siteId, bool $on): void
    {
        Settings::set($siteId, 'preview_enabled', $on ? 1 : 0);
        Audit::log('site.preview.toggle', $siteId, 'settings', null, ['enabled' => $on ? 1 : 0]);
    }

    public static function canPreview(string $siteId, array $user): bool
    {
        if (!self::enabled($siteId)) {
            return false;
        }
        return in_array(Access::roleOf($siteId, (string) ($user['id'] ?? '')), self::ROLES, true);
    }

    public static function isActive(): bool
    {
        return self::$active;
    }

    public static function overrides(): array
    {
        return self::$overrides;
    }

    /* ---------------- 签名 ---------------- */

    private static function secret(): string
    {
        $s = (string) (Env::get('APP_SECRET') ?? '');
        if ($s === '') {
            $s = (string) (Env::get('APP_KEY') ?? '');
        }
        return $s !== '' ? $s : 'anglersites-preview-dev-secret';
    }

    /** @return array{pv:string,sig:string} */
    public static function encode(array $overrides): array
    {
        $payload = ['o' => $overrides, 'e' => time() + self::TTL];
        $pv = rtrim(strtr(base64_encode(json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}'), '+/', '-_'), '=');
        return ['pv' => $pv, 'sig' => hash_hmac('sha256', $pv, self::secret())];
    }

    public static function decode(?string $pv, ?string $sig): ?array
    {
        $pv = (string) $pv;
        $sig = (string) $sig;
        if ($pv === '' || $sig === '') {
            return null;
        }
        if (!hash_equals(hash_hmac('sha256', $pv, self::secret()), $sig)) {
            return null;
        }
        $raw = base64_decode(strtr($pv, '-_', '+/'), true);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_array($data['o'] ?? null)) {
            return null;
        }
        if ((int) ($data['e'] ?? 0) < time()) {
            return null;
        }
        return $data['o'];
    }

    /**
     * 预览地址：走后台同源 /preview/{slug}/... 通道（登录态 + 站点归属校验），
     * 避免跨域 iframe 读不到内容，也不依赖主域名是否已解析到本机。
     */
    public static function urlFor(array $site, string $path, array $overrides): string
    {
        $path = '/' . ltrim($path, '/');
        if ($path === '/') {
            $path = '/';
        }
        $sig = self::encode($overrides);
        $sep = str_contains($path, '?') ? '&' : '?';
        return '/preview/' . rawurlencode((string) ($site['slug'] ?? $site['id'])) . $path . $sep . http_build_query([
            '__pv' => $sig['pv'],
            '__sig' => $sig['sig'],
        ]);
    }

    /** 预览页顶部提示条：让看的人一眼知道这不是真实访客视图 */
    public static function banner(string $html): string
    {
        $o = self::$overrides;
        $parts = [];
        $geo = trim(implode(' · ', array_filter([
            (string) ($o['country'] ?? ''),
            (string) ($o['region'] ?? ''),
            (string) ($o['city'] ?? ''),
        ])));
        if ($geo !== '') {
            $parts[] = '地区 ' . $geo;
        }
        if (!empty($o['variant'])) {
            $parts[] = '分身预览';
        }
        if (!empty($o['device'])) {
            $parts[] = '设备 ' . (string) $o['device'];
        }
        if (!empty($o['os'])) {
            $parts[] = (string) $o['os'];
        }
        if (!empty($o['language'])) {
            $parts[] = '语言 ' . (string) $o['language'];
        }
        if (!empty($o['referrer_host'])) {
            $parts[] = '来源 ' . (string) $o['referrer_host'];
        }
        if (!empty($o['utm_source'])) {
            $parts[] = 'UTM ' . (string) $o['utm_source'];
        }
        if (array_key_exists('is_new_visitor', $o)) {
            $parts[] = !empty($o['is_new_visitor']) ? '新访客' : '老访客';
        }
        if (isset($o['bucket']) && $o['bucket'] !== '') {
            $parts[] = '桶 ' . (int) $o['bucket'];
        }
        $text = $parts === [] ? '未设置模拟条件（等同真实访客）' : implode(' · ', $parts);
        $bar = '<div id="ac-preview-bar" style="position:fixed;left:0;right:0;bottom:0;z-index:2147483647;'
            . 'background:#111827;color:#f9fafb;font:13px/1.5 -apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;'
            . 'padding:8px 14px;display:flex;gap:10px;align-items:center;justify-content:space-between;box-shadow:0 -2px 10px rgba(0,0,0,.25)">'
            . '<span><strong style="color:#fbbf24">预览模式</strong> · 模拟访客：' . Str::h($text) . '</span>'
            . '<span style="opacity:.7">此视图不写入访问统计，不影响线上判定</span></div>';

        $probe = stripos($html, '<body');
        if ($probe !== false) {
            $gt = strpos($html, '>', $probe);
            if ($gt !== false) {
                return substr($html, 0, $gt + 1) . $bar . substr($html, $gt + 1);
            }
        }
        return $bar . $html;
    }

    /**
     * 预览态统一注入：顶部内嵌测试面板（adminbar）+ 底部合规提示条（banner）。
     * 由 PublicSite::render() 在 Preview::isActive() 时调用；非激活时原样返回。
     */
    public static function injectAll(string $html, array $site, string $path): string
    {
        if (!self::$active) {
            return $html;
        }
        $html = self::insertAfterBody($html, self::adminbar($site, $path));
        return self::banner($html);
    }

    /** 把一段块插入到 <body ...> 之后（无 body 则前置） */
    private static function insertAfterBody(string $html, string $block): string
    {
        $probe = stripos($html, '<body');
        if ($probe !== false) {
            $gt = strpos($html, '>', $probe);
            if ($gt !== false) {
                return substr($html, 0, $gt + 1) . $block . substr($html, $gt + 1);
            }
        }
        return $block . $html;
    }

    /**
     * 前台内嵌「分身分层条件测试面板」：顶部固定工具条 + 默认收起的诊断抽屉。
     * 仅预览态（attach 已激活）渲染；普通访客/未签名请求返回空串，零影响。
     * 工具条承载上下文摘要与条件切换；抽屉承载 Gate → Souls → entry/block/tag/field 诊断。
     */
    public static function adminbar(array $site, string $path): string
    {
        if (!self::$active) {
            return '';
        }
        $o = self::$overrides;
        $siteName = (string) ($site['name'] ?? $site['slug'] ?? '');
        $summary = self::summaryText($o);
        $presets = self::presets();
        // 自定义条件：复用后台测试面板（已支持任意 o_* 维度），无状态 GET，零新端点
        $customUrl = '/admin/s/' . rawurlencode((string) ($site['slug'] ?? $site['id'])) . '/preview?path=' . rawurlencode($path);

        // 顶部工具条
        $bar = '<div id="ac-adminbar" style="position:fixed;left:0;right:0;top:0;z-index:2147483647;'
            . 'background:#0b1220;color:#e5e7eb;font:13px/1.5 -apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;'
            . 'padding:8px 14px;display:flex;gap:12px;align-items:center;justify-content:space-between;'
            . 'box-shadow:0 2px 10px rgba(0,0,0,.3)">'
            . '<span><strong style="color:#fbbf24">预览模式</strong> · ' . Str::h($siteName)
            . ' · 模拟访客：' . Str::h($summary) . '</span>'
            . '<span style="display:flex;gap:8px;align-items:center">'
            . '<select id="ac-adminbar-preset" onchange="if(this.value)location.href=this.value"'
            . ' style="max-width:220px;background:#111827;color:#e5e7eb;border:1px solid #374151;border-radius:6px;padding:3px 6px">'
            . '<option value="">切换模拟条件…</option>';
        foreach ($presets as $key => $p) {
            $url = Str::h(self::urlFor($site, $path, (array) ($p['o'] ?? [])));
            $bar .= '<option value="' . $url . '">' . Str::h((string) ($p['label'] ?? $key)) . '</option>';
        }
        $bar .= '</select>'
            . '<button type="button" onclick="var d=document.getElementById(\'ac-adminbar-drawer\');'
            . 'd.hidden=!d.hidden" style="background:#374151;color:#f9fafb;border:0;border-radius:6px;'
            . 'padding:4px 10px;cursor:pointer">诊断</button>'
            . '<a href="' . Str::h($customUrl) . '" style="color:#9ca3af">自定义条件</a>'
            . '<a href="' . Str::h('/' . ltrim($path, '/')) . '" style="color:#9ca3af">退出预览</a>'
            . '</span></div>';

        // 默认收起的诊断抽屉
        $drawer = '<div id="ac-adminbar-drawer" hidden style="position:fixed;left:0;right:0;top:38px;'
            . 'z-index:2147483646;max-height:70vh;overflow:auto;background:#0b1220;color:#e5e7eb;'
            . 'font:13px/1.6 -apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;padding:14px 16px;'
            . 'box-shadow:0 8px 20px rgba(0,0,0,.35)">';

        // 编辑直达（仅 post 详情页能定位条目时）
        $edit = self::editLink($site, $path);
        if ($edit !== '') {
            $drawer .= '<div style="margin-bottom:10px"><a href="' . Str::h($edit) . '" '
                . 'style="color:#93c5fd">编辑此文章 →</a></div>';
        }

        $diag = self::diagnose($site, Context::collect(['timezone' => (string) (Settings::all((string) $site['id'])['timezone'] ?? '')]), $path);

        // Gate 决策
        $gate = (array) ($diag['gate'] ?? []);
        $drawer .= '<div style="margin-bottom:10px"><strong style="color:#fbbf24">Gate</strong> · 合规门禁：'
            . Str::h((string) ($gate['decision'] ?? 'allow'))
            . (($gate['reason'] ?? '') !== '' ? '（' . Str::h((string) $gate['reason']) . '）' : '')
            . '</div>';

        // Souls + 各类变体分组
        $groups = [
            'souls' => '分身（Souls）',
            'entry' => '整页分身（entry）',
            'block' => '块级分身（block）',
            'tag' => '模板标签分身（tag）',
            'field' => '字段变体（field）',
        ];
        foreach ($groups as $key => $label) {
            $items = (array) ($diag[$key] ?? []);
            if ($items === []) {
                continue;
            }
            $drawer .= '<div style="margin-bottom:12px"><div style="color:#9ca3af;margin-bottom:4px">' . Str::h($label) . '</div>';
            foreach ($items as $it) {
                $drawer .= self::diagRow((array) $it);
            }
            $drawer .= '</div>';
        }
        $drawer .= '<div style="color:#6b7280;margin-top:8px">此面板为只读诊断，不写入访问统计，不影响线上判定。</div></div>';

        return $bar . $drawer;
    }

    /** 模拟上下文摘要（只含访客可见维度） */
    private static function summaryText(array $o): string
    {
        $parts = [];
        $geo = trim(implode(' · ', array_filter([
            (string) ($o['country'] ?? ''),
            (string) ($o['region'] ?? ''),
            (string) ($o['city'] ?? ''),
        ])));
        if ($geo !== '') {
            $parts[] = '地区 ' . $geo;
        }
        if (!empty($o['variant'])) {
            $parts[] = '分身预览';
        }
        if (!empty($o['device'])) {
            $parts[] = '设备 ' . (string) $o['device'];
        }
        if (!empty($o['os'])) {
            $parts[] = (string) $o['os'];
        }
        if (!empty($o['language'])) {
            $parts[] = '语言 ' . (string) $o['language'];
        }
        if (!empty($o['referrer_host'])) {
            $parts[] = '来源 ' . (string) $o['referrer_host'];
        }
        if (!empty($o['utm_source'])) {
            $parts[] = 'UTM ' . (string) $o['utm_source'];
        }
        if (array_key_exists('is_new_visitor', $o)) {
            $parts[] = !empty($o['is_new_visitor']) ? '新访客' : '老访客';
        }
        if (isset($o['bucket']) && $o['bucket'] !== '') {
            $parts[] = '桶 ' . (int) $o['bucket'];
        }
        return $parts === [] ? '未设置模拟条件（等同真实访客）' : implode(' · ', $parts);
    }

    /** 诊断抽屉里的一行：命中徽标 + 条件文本 + 未命中原因 */
    private static function diagRow(array $it): string
    {
        $conditional = !empty($it['conditional']);
        $matched = !empty($it['matched']);
        $effective = !empty($it['effective']);
        $status = (string) ($it['status'] ?? '');

        if (!$conditional) {
            $tone = 'badge-muted';
            $word = '无条件生效';
        } elseif ($matched) {
            $tone = 'badge-success';
            $word = '命中';
        } else {
            $tone = 'badge-muted';
            $word = '未命中';
        }
        if ($status !== '' && $status !== 'active' && $status !== 'enabled') {
            $tone = 'badge-warn';
            $word .= ' · ' . $status;
        }
        if ($conditional && $matched && !$effective) {
            $word .= '（条件命中但已停用）';
        }

        $html = '<div style="padding:6px 0;border-bottom:1px solid #1f2937">'
            . '<div style="display:flex;justify-content:space-between;gap:8px">'
            . '<span>' . Str::h((string) ($it['label'] ?? '')) . '</span>'
            . '<span data-tone="' . Str::h($tone) . '">' . Str::h($word) . '</span></div>';
        if (!empty($it['text'])) {
            $html .= '<div style="color:#9ca3af;white-space:pre-wrap;margin-top:2px"><code>' . Str::h((string) $it['text']) . '</code></div>';
        }
        // 未命中原因：逐条件列出 field op want（实际 got）
        $fails = [];
        foreach ((array) ($it['detail'] ?? []) as $d) {
            if (empty($d['hit'])) {
                $fails[] = (string) ($d['field'] ?? '') . ' ' . (string) ($d['op'] ?? '') . ' '
                    . json_encode($d['want'] ?? null, JSON_UNESCAPED_UNICODE)
                    . '（实际 ' . (string) ($d['got'] ?? '') . '）';
            }
        }
        if ($fails !== []) {
            $html .= '<div style="color:#fca5a5;margin-top:2px">未命中：' . Str::h(implode('；', $fails)) . '</div>';
        }
        return $html . '</div>';
    }

    /** post 详情页 → 条目编辑链接；无法定位返回空串 */
    private static function editLink(array $site, string $path): string
    {
        if (!preg_match('~^/post/([^/?#]+)/?$~', '/' . ltrim($path, '/'), $m)) {
            return '';
        }
        $slug = rawurldecode((string) $m[1]);
        $siteId = (string) $site['id'];
        foreach (Collections::listOf($siteId) as $c) {
            $e = Entries::publicFind($siteId, (array) $c, $slug);
            if ($e !== null) {
                return '/admin/s/' . rawurlencode((string) ($site['slug'] ?? $siteId)) . '/entries/' . rawurlencode((string) $e['id']);
            }
        }
        return '';
    }

    /* ---------------- 上下文注入 ---------------- */

    /**
     * 在 PublicSite 渲染前调用：校验签名并把模拟上下文写进 Context 单请求缓存。
     * 未命中签名时不改变任何行为。
     */
    public static function attach(array $site): bool
    {
        $o = self::decode(Req::query('__pv') !== null ? (string) Req::query('__pv') : null, Req::query('__sig') !== null ? (string) Req::query('__sig') : null);
        if ($o === null) {
            return false;
        }
        self::$active = true;
        self::$overrides = $o;
        Context::preset(self::ctxPreview($site, $o));
        return true;
    }

    /** 在当前（或空白）上下文上叠加模拟值 */
    public static function ctxPreview(array $site, array $o, ?array $base = null): array
    {
        $ctx = $base ?? Context::collect(['timezone' => (string) (Settings::all((string) $site['id'])['timezone'] ?? '')]);
        $map = [
            'country', 'region', 'city', 'asn',
            'device', 'os', 'os_version', 'browser',
            'language',
            'referrer_host',
            'utm_source', 'utm_medium', 'utm_campaign',
            'entry_tag',
            'time', 'day_of_week',
        ];
        foreach ($map as $k) {
            if (array_key_exists($k, $o) && $o[$k] !== null && $o[$k] !== '') {
                $ctx[$k] = $o[$k];
            }
        }
        if (array_key_exists('is_new_visitor', $o)) {
            $ctx['is_new_visitor'] = (bool) $o['is_new_visitor'];
        }
        if (array_key_exists('bucket', $o) && $o['bucket'] !== '' && $o['bucket'] !== null) {
            $ctx['bucket'] = (int) $o['bucket'] % 100;
        }
        if (!empty($o['device'])) {
            $ctx['ua'] = self::uaFor((string) $o['device']);
        }
        return $ctx;
    }

    private static function uaFor(string $device): string
    {
        return match ($device) {
            'mobile' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
            'tablet' => 'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
            default => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
        };
    }

    /* ---------------- 预设 ---------------- */

    public static function presets(): array
    {
        return [
            'desktop' => ['label' => '桌面 Chrome', 'o' => ['device' => 'desktop', 'os' => 'Windows', 'browser' => 'Chrome']],
            'iphone' => ['label' => 'iPhone Safari', 'o' => ['device' => 'mobile', 'os' => 'iOS', 'browser' => 'Safari', 'os_version' => '17.5']],
            'beijing' => ['label' => '北京 · 中国', 'o' => ['country' => 'CN', 'region' => 'Beijing', 'city' => 'Beijing']],
            'newyork' => ['label' => '纽约 · 美国', 'o' => ['country' => 'US', 'region' => 'New York', 'city' => 'New York']],
            'english' => ['label' => '英文访客', 'o' => ['language' => 'en-US']],
            'google' => ['label' => 'Google 自然搜索', 'o' => ['referrer_host' => 'www.google.com']],
            'utm_ad' => ['label' => '广告投放', 'o' => ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'winter']],
            'new_visitor' => ['label' => '新访客', 'o' => ['is_new_visitor' => true]],
            'old_visitor' => ['label' => '老访客', 'o' => ['is_new_visitor' => false]],
            'bucket_low' => ['label' => '实验桶 0-49', 'o' => ['bucket' => 20]],
            'bucket_high' => ['label' => '实验桶 50-99', 'o' => ['bucket' => 80]],
        ];
    }

    /* ---------------- 只读诊断 ---------------- */

    /**
     * 用当前模拟上下文复算一遍判定，返回分层结果。
     * 纯读取，不写库、不计数、不影响任何线上决策。
     */
    public static function diagnose(array $site, array $ctx, string $path = '/'): array
    {
        $siteId = (string) $site['id'];
        $geo = [
            'country' => (string) ($ctx['country'] ?? ''),
            'region' => (string) ($ctx['region'] ?? ''),
            'city' => (string) ($ctx['city'] ?? ''),
        ];
        $gate = Gate::forSite($site, $geo);

        $out = [
            'path' => $path,
            'ctx' => [
                'device' => (string) ($ctx['device'] ?? ''),
                'os' => (string) ($ctx['os'] ?? ''),
                'browser' => (string) ($ctx['browser'] ?? ''),
                'language' => (string) ($ctx['language'] ?? ''),
                'country' => (string) ($ctx['country'] ?? ''),
                'region' => (string) ($ctx['region'] ?? ''),
                'city' => (string) ($ctx['city'] ?? ''),
                'referrer_host' => (string) ($ctx['referrer_host'] ?? ''),
                'utm_source' => (string) ($ctx['utm_source'] ?? ''),
                'utm_medium' => (string) ($ctx['utm_medium'] ?? ''),
                'utm_campaign' => (string) ($ctx['utm_campaign'] ?? ''),
                'bucket' => (int) ($ctx['bucket'] ?? 0),
                'is_new_visitor' => (bool) ($ctx['is_new_visitor'] ?? false),
                'entry_tag' => (string) ($ctx['entry_tag'] ?? ''),
            ],
            'gate' => [
                'decision' => (string) ($gate['decision'] ?? 'allow'),
                'reason' => (string) ($gate['reason'] ?? ''),
                'geo_mode' => (string) ($site['geo_mode'] ?? ''),
                'rating' => (string) ($site['rating'] ?? ''),
            ],
            'souls' => [],
            'entry' => [],
            'block' => [],
            'tag' => [],
            'field' => [],
        ];

        foreach (Souls::listOf($siteId) as $s) {
            $conds = Souls::conditionsOf($siteId, (string) $s['id']);
            $out['souls'][] = self::one('soul', (string) ($s['name'] ?? $s['id']), (string) ($s['status'] ?? ''), $conds ?? ['all' => []], $ctx);
        }

        foreach (Variants::listOf($siteId) as $v) {
            $target = (string) ($v['target'] ?? 'entry');
            $conds = method_exists('Variants', 'effectiveConditions') ? Variants::effectiveConditions($v) : Variants::conditions($v);
            $label = (string) ($v['name'] ?? $v['id']);
            if (!empty($v['target_ref'])) {
                $label .= ' @' . (string) $v['target_ref'];
            }
            $key = in_array($target, ['entry', 'block', 'tag', 'field'], true) ? $target : 'entry';
            $out[$key][] = self::one($target, $label, (string) ($v['status'] ?? ''), $conds, $ctx);
        }

        return $out;
    }

    private static function one(string $kind, string $label, string $status, array $conds, array $ctx): array
    {
        $detail = Conditions::explain($conds, $ctx);
        $hit = Conditions::matches($conds, $ctx);
        $isActive = $status === '' || $status === 'active';
        return [
            'kind' => $kind,
            'label' => $label,
            'status' => $status,
            'conditional' => ($conds['all'] ?? []) !== [],
            'matched' => $hit,
            'effective' => $isActive && $hit,
            'detail' => $detail,
            'text' => (string) (Conditions::toText($conds) ?? ''),
        ];
    }
}
