<?php
declare(strict_types=1);

final class Views
{
    public static function render(string $tpl, array $data = []): string
    {
        $file = APP_ROOT . '/views/' . $tpl . '.php';
        if (!is_file($file)) {
            return '<!-- missing view: ' . Str::h($tpl) . ' -->';
        }
        $vars = $data;
        unset($data);
        extract($vars, EXTR_SKIP);
        ob_start();
        include $file;
        return (string) ob_get_clean();
    }

    /** 后台外壳：标题 + 站点切换器 + 侧栏 + 页面 */
    public static function admin(string $page, array $pageData, array $ctx, string $title = ''): string
    {
        return self::render('admin_shell', [
            'title' => $title,
            'page' => 'pages/' . $page,
            'pageData' => $pageData,
            'site' => $ctx['site'],
            'sites' => $ctx['sites'],
            'user' => $ctx['user'],
            'active' => $ctx['active'] ?? '',
            'flash' => $ctx['flash'] ?? [],
        ]);
    }

    public static function orderBadge(string $status): string
    {
        return match ($status) {
            'published', 'active', 'ready' => '<span class="badge badge-success"><span class="dot"></span>已上线</span>',
            'draft', 'pending', 'uploading' => '<span class="badge badge-warn"><span class="dot"></span>草稿</span>',
            'trashed', 'error' => '<span class="badge badge-danger"><span class="dot"></span>已移除</span>',
            default => '<span class="badge badge-muted">' . Str::h($status) . '</span>',
        };
    }

    public static function bytes(int $n): string
    {
        if ($n < 1024) {
            return $n . ' B';
        }
        if ($n < 1048576) {
            return round($n / 1024, 1) . ' KB';
        }
        if ($n < 1073741824) {
            return round($n / 1048576, 1) . ' MB';
        }
        return round($n / 1073741824, 2) . ' GB';
    }

    public static function time(?string $iso): string
    {
        if (!$iso) {
            return '—';
        }
        $ts = strtotime($iso);
        return $ts ? date('Y-m-d H:i', $ts) : $iso;
    }
}
