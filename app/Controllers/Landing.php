<?php
declare(strict_types=1);

/**
 * 主域名根路径落地页。
 * 只在“未绑定任何站点的域名 / 主域名根路径”这一种情况下渲染：
 *  - 已登录访问本站主域名：入口处直接 302 到 /admin，这里不参与；
 *  - 其余访客（含任意第三方域名）：给一页产品说明，不把人弹去登录框。
 */
final class Landing
{
    public static function show(): never
    {
        Res::securityHeaders();
        // 落地页只讲产品，不含任何与 Host / 登录态相关的信息，但保持与根路径原有响应一致
        Res::header('Cache-Control', 'no-store');
        Res::html(Views::render('landing'), 200);
    }
}
