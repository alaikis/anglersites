<?php
declare(strict_types=1);

final class Views
{
    /**
     * 渲染视图。参数名统一带 __ 前缀：旧版参数名 $tpl/$data 会被 EXTR_SKIP 跳过，
     * 导致视图里同名变量拿到的是模板路径字符串而不是页面数据。
     */
    public static function render(string $__tpl, array $__data = []): string
    {
        $file = APP_ROOT . '/views/' . $__tpl . '.php';
        if (!is_file($file)) {
            return '<!-- missing view: ' . Str::h($__tpl) . ' -->';
        }
        extract($__data, EXTR_SKIP);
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
            'immersive' => !empty($pageData['__immersive']) || $page === 'elementor_editor' || $page === 'pages/elementor_editor',
        ]);
    }

    public static function orderBadge(string $status): string
    {
        return match ($status) {
            'published', 'active', 'ready' => '<span class="badge badge-success"><span class="dot"></span>已上线</span>',
            'draft', 'pending', 'uploading' => '<span class="badge badge-warn"><span class="dot"></span>草稿</span>',
            'trashed', 'error' => '<span class="badge badge-danger"><span class="dot"></span>已移除</span>',
            'paid' => '<span class="badge badge-success"><span class="dot"></span>已收款</span>',
            'shipped' => '<span class="badge badge-success"><span class="dot"></span>已发货</span>',
            'cancelled' => '<span class="badge badge-danger"><span class="dot"></span>已取消</span>',
            'refunded' => '<span class="badge badge-muted"><span class="dot"></span>已退款</span>',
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
