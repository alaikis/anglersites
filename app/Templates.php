<?php
declare(strict_types=1);

/**
 * 可视化模板（站点主题）：token 化的外观配置 + 自定义 CSS。
 * 模板不改模板文件结构（views/site.php），只通过 CSS 变量与布局类改变观感，
 * 这样既能可视化调，也不会让用户把前台模板改崩。
 */
final class Templates
{
    /** 可调外观项：视图按这里的定义自动渲染控件 */
    public const SLOTS = [
        'accent' => ['label' => '主色', 'type' => 'color', 'default' => '#4f46e5', 'hint' => '链接、按钮、品牌标记'],
        'bg' => ['label' => '背景色', 'type' => 'color', 'default' => '#ffffff', 'hint' => '页面底色'],
        'fg' => ['label' => '正文色', 'type' => 'color', 'default' => '#1b1f24', 'hint' => '主要文字颜色'],
        'muted' => ['label' => '辅助色', 'type' => 'color', 'default' => '#6b7280', 'hint' => '时间、说明文字'],
        'radius' => ['label' => '圆角', 'type' => 'range', 'min' => 0, 'max' => 28, 'step' => 1, 'default' => 14, 'unit' => 'px'],
        'width' => ['label' => '内容宽度', 'type' => 'range', 'min' => 600, 'max' => 1200, 'step' => 20, 'default' => 1040, 'unit' => 'px'],
        'font_size' => ['label' => '正文字号', 'type' => 'range', 'min' => 14, 'max' => 20, 'step' => 1, 'default' => 16, 'unit' => 'px'],
        'font_family' => ['label' => '字体', 'type' => 'choice', 'options' => ['sans' => '系统无衬线', 'serif' => '衬线', 'mono' => '等宽'], 'default' => 'sans'],
        'header_style' => ['label' => '页头布局', 'type' => 'choice', 'options' => ['split' => '品牌左 / 菜单右', 'center' => '居中', 'minimal' => '极简（无菜单）'], 'default' => 'split'],
        'list_style' => ['label' => '列表样式', 'type' => 'choice', 'options' => ['card' => '卡片', 'plain' => '纯文字'], 'default' => 'card'],
        'hero_title' => ['label' => '首页大标题', 'type' => 'text', 'default' => '', 'hint' => '留空则不显示'],
        'footer_text' => ['label' => '页脚文字', 'type' => 'text', 'default' => '', 'hint' => '留空用默认页脚'],
    ];

    public const ACTIVE_KEY = 'template.active';

    /** 模板源格式（目前只有 html，留着给以后 markdown / 纯文本用） */
    public const FORMAT = 'html';

    /** 模板源体积上限（字符）：跟设计文档的 200KB 对齐 */
    public const MAX_BODY = 204800;

    public static function defaults(): array
    {
        $out = [];
        foreach (self::SLOTS as $k => $s) {
            $out[$k] = $s['default'];
        }
        return $out;
    }

    /** 清洗外部传入的 token，任何非法值回落默认，防止 CSS 注入 */
    /** 内置官方 Demo 模板：渔夫建站官网（科技风，可一键启用） */
    public static function demo(): array
    {
        $body = <<<'HTML'
<section class="as-hero"><div class="as-wrap">
  <p class="as-badge">AnglerSites · AI 多站点内容云</p>
  <h1>用 AI 把官网、内容与多语言一起长出来</h1>
  <p class="as-sub">一套后台管理多站点：可视化建站、内容分层（受众→版本）、内置 SEO，开放 MCP 让智能体直接建模板、写内容、管内容。</p>
  <p class="as-cta"><a class="btn btn-primary" href="/admin">进入后台</a> <a class="btn" href="/skills.md">智能体接入</a></p>
</div></section>
<section class="as-sec"><div class="as-wrap">
  <h2>核心能力</h2>
  <div class="as-grid">
    <article class="as-card"><h3>多站点 · 多域名</h3><p>一个账号管理多个站点、绑定多域名，各自独立内容与外观。</p></article>
    <article class="as-card"><h3>可视化块编辑器</h3><p>拖拽搭页面、逐块设计样式，所见即所得。</p></article>
    <article class="as-card"><h3>受众 → 版本</h3><p>按地区/设备/来源/新老访客/AB，给不同访客不同版本。</p></article>
    <article class="as-card"><h3>内容类型</h3><p>自定义集合与字段，内容与模板解耦。</p></article>
    <article class="as-card"><h3>内置 SEO</h3><p>canonical / OG / JSON-LD / sitemap / robots 开箱即用。</p></article>
    <article class="as-card"><h3>开放 MCP</h3><p>智能体用 Token 或账号密码接入，建模板、编辑模板文件、管内容。</p></article>
  </div>
</div></section>
<section class="as-article"><div class="as-wrap">[[field:body]]</div></section>
<section class="as-sec as-alt"><div class="as-wrap">
  <h2>最新动态</h2>
  [[list:posts limit=3]]
</div></section>
<section class="as-cta-sec"><div class="as-wrap">
  <h2>开始在渔夫建站上搭建你的官网</h2>
  <p><a class="btn btn-primary" href="/admin">立即开始</a></p>
</div></section>
HTML;
        $css = <<<'CSS'
.as-wrap{max-width:var(--t-wrap);margin:0 auto;padding:0 20px}
.as-hero{padding:92px 0 64px;text-align:center}
.as-badge{display:inline-block;font-size:13px;color:var(--t-accent);border:1px solid currentColor;border-radius:999px;padding:4px 12px;margin:0 0 18px}
.as-hero h1{font-size:44px;line-height:1.15;margin:0 0 16px}
.as-sub{color:var(--t-muted);font-size:18px;max-width:720px;margin:0 auto 26px;line-height:1.7}
.as-cta a{margin:0 6px}
.as-article{padding:8px 0}
.as-sec{padding:64px 0}
.as-sec h2{font-size:26px;text-align:center;margin:0 0 6px}
.as-alt{background:#f8fafc}
.as-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:18px;margin-top:26px}
.as-card{border:1px solid #e5e7eb;border-radius:var(--t-radius);padding:22px;background:#fff}
.as-card h3{margin:0 0 8px;font-size:17px;color:var(--t-fg)}
.as-card p{margin:0;color:var(--t-muted);line-height:1.7}
.as-cta-sec{padding:72px 0;text-align:center;background:var(--t-accent);color:#fff}
.as-cta-sec h2{color:#fff;margin:0 0 18px}
.as-cta-sec .btn-primary{background:#fff;color:var(--t-accent);border-color:#fff}
@media(max-width:640px){.as-hero{padding:64px 0 40px}.as-hero h1{font-size:30px}}
CSS;
        return [
            'id' => '',
            'key' => 'official-demo',
            'name' => '渔夫建站官网 Demo（内置）',
            'tokens' => self::defaults(),
            'css' => $css,
            'body' => $body,
            'format' => self::FORMAT,
            'builtin' => true,
        ];
    }

    /** 内置常规主题 token 预设（覆盖 defaults 的子集）：tech/business/minimal/magazine */
    public static function tokenPresets(): array
    {
        return [
            'tech' => ['accent' => '#4f46e5', 'bg' => '#ffffff', 'fg' => '#0f172a', 'muted' => '#64748b', 'radius' => 14, 'width' => 1120, 'font_size' => 16, 'font_family' => 'sans', 'header_style' => 'split', 'list_style' => 'card', 'hero_title' => '用 AI 构建你的数字产品', 'footer_text' => '© 2026 你的公司'],
            'business' => ['accent' => '#0f6f5c', 'bg' => '#ffffff', 'fg' => '#111827', 'muted' => '#6b7280', 'radius' => 8, 'width' => 1080, 'font_size' => 16, 'font_family' => 'sans', 'header_style' => 'plain', 'list_style' => 'plain', 'hero_title' => '可信赖的企业级解决方案', 'footer_text' => '© 2026 你的公司'],
            'minimal' => ['accent' => '#111827', 'bg' => '#ffffff', 'fg' => '#111827', 'muted' => '#9ca3af', 'radius' => 2, 'width' => 760, 'font_size' => 17, 'font_family' => 'serif', 'header_style' => 'minimal', 'list_style' => 'plain', 'hero_title' => '少即是多', 'footer_text' => ''],
            'magazine' => ['accent' => '#c2410c', 'bg' => '#fffbf5', 'fg' => '#1c1917', 'muted' => '#78716c', 'radius' => 6, 'width' => 1000, 'font_size' => 17, 'font_family' => 'serif', 'header_style' => 'center', 'list_style' => 'card', 'hero_title' => '故事与洞察', 'footer_text' => ''],
        ];
    }

    public static function sanitize(array $in, array $base = []): array
    {
        $out = array_merge(self::defaults(), $base);
        foreach (self::SLOTS as $k => $s) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = $in[$k];
            switch ($s['type']) {
                case 'color':
                    $v = is_string($v) ? trim($v) : '';
                    if (preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $v)) {
                        $out[$k] = strtolower($v);
                    }
                    break;
                case 'range':
                    $n = (int) $v;
                    $out[$k] = max((int) $s['min'], min((int) $s['max'], $n));
                    break;
                case 'choice':
                    if (is_string($v) && isset($s['options'][$v])) {
                        $out[$k] = $v;
                    }
                    break;
                case 'text':
                default:
                    $v = is_string($v) ? $v : '';
                    $v = str_replace(['<', '>'], '', $v);
                    $out[$k] = mb_substr(trim($v), 0, 80);
                    break;
            }
        }
        return $out;
    }

    public static function all(string $siteId): array
    {
        $rows = Db::all('SELECT * FROM templates WHERE site_id = ? ORDER BY created_at ASC', [$siteId]);
        return array_map([self::class, 'decorate'], $rows);
    }

    public static function find(string $siteId, string $idOrKey): ?array
    {
        $row = Db::one('SELECT * FROM templates WHERE site_id = ? AND (id = ? OR key = ?)', [$siteId, $idOrKey, $idOrKey]);
        return $row ? self::decorate($row) : null;
    }

    public static function create(string $siteId, string $name, array $tokens, string $css = '', string $body = '', string $layout = 'default'): array
    {
        $name = trim($name) === '' ? '未命名模板' : trim($name);
        $key = self::uniqueKey($siteId, $name);
        $now = Str::now();
        $id = Str::shortuuid();
        $clean = self::sanitize($tokens);
        Db::insert('templates', [
            'id' => $id,
            'site_id' => $siteId,
            'key' => $key,
            'name' => mb_substr($name, 0, 60),
            'tokens_json' => json_encode($clean, JSON_UNESCAPED_UNICODE),
            'css' => self::guardCss($css),
            'body' => self::cleanBody($body),
            'format' => self::FORMAT,
            'layout' => self::normalizeLayout($layout),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Audit::log('template.create', $siteId, 'template', $id, ['key' => $key, 'layout' => self::normalizeLayout($layout)]);
        return self::find($siteId, $id) ?? [];
    }

    public static function update(string $siteId, string $id, array $patch): array
    {
        $cur = self::find($siteId, $id);
        if (!$cur) {
            throw new HttpError('模板不存在', 404, 'TEMPLATE_NOT_FOUND');
        }
        $set = [];
        if (isset($patch['name']) && is_string($patch['name']) && trim($patch['name']) !== '') {
            $set['name'] = mb_substr(trim($patch['name']), 0, 60);
        }
        if (isset($patch['tokens']) && is_array($patch['tokens'])) {
            $set['tokens_json'] = json_encode(self::sanitize($patch['tokens'], $cur['tokens']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('css', $patch)) {
            $set['css'] = self::guardCss((string) $patch['css']);
        }
        if (array_key_exists('body', $patch)) {
            $set['body'] = self::cleanBody((string) $patch['body']);
        }
        if (array_key_exists('layout', $patch)) {
            $set['layout'] = self::normalizeLayout((string) $patch['layout']);
        }
        if (isset($patch['format']) && is_string($patch['format']) && $patch['format'] !== '') {
            $set['format'] = self::FORMAT;
        }
        if (!$set) {
            return $cur;
        }
        $set['updated_at'] = Str::now();
        Db::update('templates', $set, 'id = :id', ['id' => $cur['id']]);
        Audit::log('template.update', $siteId, 'template', (string) $cur['id'], array_keys($set));
        return self::find($siteId, (string) $cur['id']) ?? [];
    }

    public static function remove(string $siteId, string $id): void
    {
        $cur = self::find($siteId, $id);
        if (!$cur) {
            throw new HttpError('模板不存在', 404, 'TEMPLATE_NOT_FOUND');
        }
        $wasActive = (string) (self::active($siteId)['key'] ?? '') === (string) $cur['key'];
        Db::q('DELETE FROM templates WHERE id = ? AND site_id = ?', [$cur['id'], $siteId]);
        // 删掉的是当前生效模板时，清掉生效标记，前台自动回内置默认
        if ($wasActive) {
            Settings::set($siteId, self::ACTIVE_KEY, '');
        }
        Audit::log('template.delete', $siteId, 'template', (string) $cur['id'], ['key' => $cur['key']]);
    }

    public static function apply(string $siteId, string $idOrKey): array
    {
        if ($idOrKey === 'official-demo') {
            Settings::set($siteId, self::ACTIVE_KEY, 'official-demo');
            Audit::log('template.apply', $siteId, 'template', '', ['key' => 'official-demo']);
            return self::demo();
        }
        $tpl = self::find($siteId, $idOrKey);
        if (!$tpl) {
            throw new HttpError('模板不存在', 404, 'TEMPLATE_NOT_FOUND');
        }
        Settings::set($siteId, self::ACTIVE_KEY, (string) $tpl['key']);
        Audit::log('template.apply', $siteId, 'template', (string) $tpl['id'], ['key' => $tpl['key']]);
        return $tpl;
    }

    /** 当前生效模板；没有配置时返回内置默认（id 为空） */
    public static function active(string $siteId): array
    {
        $settings = Settings::all($siteId);
        $key = (string) ($settings[self::ACTIVE_KEY] ?? '');
        if ($key === 'official-demo') {
            return self::demo();
        }
        if ($key !== '') {
            $tpl = self::find($siteId, $key);
            if ($tpl) {
                return $tpl;
            }
        }
        return [
            'id' => '',
            'key' => 'default',
            'name' => '内置默认',
            'tokens' => self::defaults(),
            'css' => '',
            'body' => '',
            'format' => self::FORMAT,
            'builtin' => true,
        ];
    }

    public static function decorate(array $row): array
    {
        $tokens = json_decode((string) ($row['tokens_json'] ?? '{}'), true);
        $row['tokens'] = self::sanitize(is_array($tokens) ? $tokens : []);
        $row['body'] = (string) ($row['body'] ?? '');
        $row['format'] = (string) ($row['format'] ?? '') !== '' ? (string) $row['format'] : self::FORMAT;
        $row['builtin'] = false;
        return $row;
    }

    /**
     * 模板源净化：先按体积截断，再过正文白名单。
     * 模板源是给"页面骨架"用的，所以这里比条目正文放得宽一点（Render 里已补 section/div 等），
     * 但脚本、iframe、事件属性一样进不来。
     */
    public static function cleanBody(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        if (mb_strlen($body) > self::MAX_BODY) {
            $body = mb_substr($body, 0, self::MAX_BODY);
        }
        $body = trim($body);
        if ($body === '') {
            return '';
        }
        return Render::sanitizeHtml($body, true);
    }

    /** 由 token 生成前台 CSS；custom 为模板作者手写的补充样式（已净化） */
    public static function css(array $tokens, string $custom = ''): string
    {
        $t = self::sanitize($tokens);
        $font = match ($t['font_family']) {
            'serif' => 'Georgia,"Times New Roman","Songti SC",serif',
            'mono' => 'ui-monospace,SFMono-Regular,Menlo,monospace',
            default => '-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif',
        };
        $lines = [];
        $lines[] = ':root{--t-accent:' . $t['accent'] . ';--t-bg:' . $t['bg'] . ';--t-fg:' . $t['fg']
            . ';--t-muted:' . $t['muted'] . ';--t-radius:' . (int) $t['radius'] . 'px;--t-wrap:' . (int) $t['width'] . 'px}';
        $lines[] = 'html,body{background:' . $t['bg'] . ';color:' . $t['fg'] . '}';
        $lines[] = 'body{font-family:' . $font . ';font-size:' . (int) $t['font_size'] . 'px}';
        $lines[] = '.site-header{background:' . $t['bg'] . '}';
        $lines[] = '.site-header .wrap,.site-body{max-width:' . (int) $t['width'] . 'px}';
        $lines[] = '.brand-mark{background:' . $t['accent'] . ';border-radius:' . (int) $t['radius'] . 'px}';
        $lines[] = '.prose a,.post-item h2 a{color:' . $t['accent'] . '}';
        $lines[] = '.post-meta,.muted,footer{color:' . $t['muted'] . '}';
        $lines[] = '.btn-primary{background:' . $t['accent'] . ';border-color:' . $t['accent'] . ';border-radius:' . (int) $t['radius'] . 'px}';
        $lines[] = '.article-title{color:' . $t['fg'] . '}';
        $lines[] = '.prose img{border-radius:' . (int) $t['radius'] . 'px}';

        if ($t['header_style'] === 'center') {
            $lines[] = '.site-header .wrap{flex-direction:column;gap:10px;text-align:center}';
        } elseif ($t['header_style'] === 'minimal') {
            $lines[] = '.site-header .wrap nav{display:none}';
        }

        if ($t['list_style'] === 'card') {
            $lines[] = '.post-list{gap:14px}';
            $lines[] = '.post-item{padding:18px 20px;border:1px solid rgba(0,0,0,.08);border-radius:' . (int) $t['radius'] . 'px;background:rgba(0,0,0,.012)}';
            $lines[] = '.post-item h2{font-size:19px;margin:0 0 6px}';
        } else {
            $lines[] = '.post-list{gap:26px}';
            $lines[] = '.post-item{border:0;padding:0;background:transparent}';
        }

        $custom = self::guardCss($custom);
        if ($custom !== '') {
            $lines[] = '/* 自定义 */';
            $lines[] = $custom;
        }
        return implode("\n", $lines) . "\n";
    }

    /** 自定义 CSS 净化：去脚本、@import、expression、外部 url() */
    public static function guardCss(string $css): string
    {
        $css = str_replace(["\r\n", "\r"], "\n", $css);
        $css = str_replace(['<', '>'], '', $css);
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? '';
        $css = preg_replace('#@import[^;]*;#i', '', $css) ?? '';
        $css = preg_replace('#expression\s*\(#i', '', $css) ?? '';
        $css = preg_replace('#javascript\s*:#i', '', $css) ?? '';
        $css = preg_replace('#behavior\s*:#i', '', $css) ?? '';
        // 只允许站内资源或 data: 小图标
        $css = preg_replace_callback('#url\(\s*([^)]*)\)#i', function (array $m): string {
            $u = trim($m[1], " \t\n\"'");
            if (str_starts_with($u, '/') || str_starts_with($u, 'data:image/')) {
                return 'url(' . $u . ')';
            }
            return 'none';
        }, $css) ?? '';
        // 自定义 CSS 上限：1MB（原 20000 会把较长的落地页样式截断，导致下半页无样式/布局错乱）
        return mb_substr(trim($css), 0, 1000000);
    }

    private static function uniqueKey(string $siteId, string $name): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'tpl';
        }
        $key = $base;
        $i = 2;
        while (Db::val('SELECT 1 FROM templates WHERE site_id = ? AND key = ?', [$siteId, $key]) !== null) {
            $key = $base . '-' . $i;
            $i++;
        }
        return $key;
    }

    /** 页面 layout 预设（分栏骨架，只管结构不管观感） */
    public const LAYOUTS = ['default', 'hero-split', 'feature-grid', 'cta-band'];

    /** layout 归一：未知值回落 default（兼容旧数据） */
    public static function normalizeLayout(string $layout): string
    {
        return in_array($layout, self::LAYOUTS, true) ? $layout : 'default';
    }

    /** layout 预设清单（含说明，供后台选择器 / MCP 文档用） */
    public static function layoutPresets(): array
    {
        return [
            ['key' => 'default', 'label' => '纵向堆叠', 'desc' => '块按顺序从上到下（默认，兼容旧数据）'],
            ['key' => 'hero-split', 'label' => '双栏 hero', 'desc' => '左文案右图（着陆页首屏常用）'],
            ['key' => 'feature-grid', 'label' => '特性网格', 'desc' => '多特性卡并排（2-4 列自适应）'],
            ['key' => 'cta-band', 'label' => '通栏 CTA', 'desc' => '底部行动召唤横幅'],
        ];
    }
}
