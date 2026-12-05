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

    public static function create(string $siteId, string $name, array $tokens, string $css = '', string $body = ''): array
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
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Audit::log('template.create', $siteId, 'template', $id, ['key' => $key]);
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
        return mb_substr(trim($css), 0, 20000);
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
}
