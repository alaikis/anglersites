<?php
/**
 * 前台页面外壳：给商城路由（/shop、/cart、/checkout）包一层与站点主题一致的壳子。
 * 独立于 PublicSite::render（后者走 entries/templates 渲染），这里只管把一段 HTML
 * 套上站点主题 CSS + 顶部导航 + 页脚，复用站点现有外观 token。
 */
final class PublicSiteShell
{
    /** 站点主题 CSS（与 PublicSite::render 同源：主题 token + 自定义 CSS） */
    public static function themeCss(array $site, array $settings = []): string
    {
        $theme = Templates::active((string) ($site['id'] ?? ''));
        $css = Templates::css($theme['tokens'] ?? [], (string) ($theme['css'] ?? ''));
        $tokens = DesignTokens::css(DesignTokens::resolve((string) ($site['id'] ?? ''), $settings, $theme['tokens'] ?? []));
        return $css . $tokens;
    }

    /**
     * 包一个完整 HTML 页：$bodyHtml 为主内容。返回字符串（调用方 Res::html 输出）。
     * 不读 DB（除站点已查好的行），避免与 PublicSite 的缓存/SEO 逻辑耦合。
     */
    public static function page(array $site, string $title, string $bodyHtml, string $activePath = '/', string $headHtml = ''): string
    {
        $siteId = (string) ($site['id'] ?? '');
        $settings = Settings::all($siteId);
        $css = self::themeCss($site, $settings);
        $name = Str::h((string) ($site['name'] ?? ''));
        $base = '/';

        // 顶部导航：站点名 + 简单菜单（全部商品 / 购物车）
        $shopActive = str_starts_with($activePath, '/shop') || str_starts_with($activePath, '/cart') || str_starts_with($activePath, '/checkout') || str_starts_with($activePath, '/order-placed');
        $cartBadge = '';
        $cart = Shop::cartOf($siteId);
        if ($cart['count'] > 0) {
            $cartBadge = ' <span class="shop-nav-badge" style="display:inline-block;min-width:18px;padding:0 5px;border-radius:999px;background:var(--t-accent);color:#fff;font-size:11px;line-height:18px;text-align:center">' . (int) $cart['count'] . '</span>';
        }
        $nav = '<header class="shop-nav" style="border-bottom:1px solid #e5e7eb">'
            . '<div style="max-width:var(--t-wrap,1040px);margin:0 auto;padding:14px 20px;display:flex;align-items:center;gap:18px">'
            . '<a href="' . $base . '" style="font-weight:700;text-decoration:none;color:inherit">' . $name . '</a>'
            . '<nav style="display:flex;gap:14px;font-size:14px">'
            . '<a href="/shop"' . ($shopActive ? ' style="color:var(--t-accent);font-weight:600"' : '') . '>全部商品</a>'
            . '<a href="/cart"' . ($activePath === '/cart' ? ' style="color:var(--t-accent);font-weight:600"' : '') . '>购物车' . $cartBadge . '</a>'
            . '</nav></div></header>';

        $footer = '<footer style="border-top:1px solid #e5e7eb;margin-top:48px;padding:20px 0;font-size:12px;color:#9aa2a8">'
            . '<div style="max-width:var(--t-wrap,1040px);margin:0 auto;padding:0 20px">' . $name . ' · 由渔夫建站提供电商能力</div></footer>';

        $titleSafe = Str::h($title);
        return '<!doctype html><html lang="zh"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . $titleSafe . ' · ' . $name . '</title>'
            . $headHtml
            . ($css !== '' ? '<style>' . $css . '</style>' : '')
            . '<style>body{margin:0;font-family:var(--t-font,-apple-system,sans-serif);color:var(--t-fg,#1b1f24);background:var(--t-bg,#fff);font-size:var(--t-font-size,16px)}'
            . 'main{max-width:var(--t-wrap,1040px);margin:0 auto;padding:24px 20px}</style></head><body>'
            . $nav
            . '<main>' . $bodyHtml . '</main>'
            . $footer
            . '</body></html>';
    }
}
