<?php
declare(strict_types=1);

final class AuthPages
{
    public static function show(string $mode, string $error = '', int $status = 200): void
    {
        $next = (string) (Req::query('next') ?? '');
        Res::securityHeaders();
        Res::html(Views::render('auth', [
            'mode' => $mode,
            'error' => $error,
            'next' => $next,
            'csrf' => '',
        ]), $status);
    }

    /** 登录/注册是同源表单，用 Origin/Referer 兜底防 CSRF（此时还没有会话，拿不到 csrf token） */
    private static function assertSameOrigin(): void
    {
        $origin = (string) (Req::header('origin') ?? '');
        $host = (string) (Req::header('host') ?? '');
        if ($origin !== '') {
            $oHost = parse_url($origin, PHP_URL_HOST);
            $oPort = parse_url($origin, PHP_URL_PORT);
            $target = $oHost . ($oPort ? ':' . $oPort : '');
            if ($target !== $host && $oHost !== $host) {
                throw new HttpError('请求来源校验失败', 403, 'ORIGIN_MISMATCH');
            }
            return;
        }
        $ref = (string) (Req::header('referer') ?? '');
        if ($ref !== '' && parse_url($ref, PHP_URL_HOST) !== parse_url('http://' . $host, PHP_URL_HOST)) {
            throw new HttpError('请求来源校验失败', 403, 'ORIGIN_MISMATCH');
        }
    }

    public static function login(array $args): void
    {
        self::assertSameOrigin();
        try {
            Rate::assert('login:' . Req::ipHash(), 8, 900, '尝试次数过多，请 15 分钟后再试');
            $email = (string) Req::input('email', '');
            $password = (string) Req::input('password', '');
            $user = Auth::login($email, $password);
            // 登录阶段准入：账号级规则 + 一次性解锁码（站点级规则在进入后台后由 Access::guardSite 判定）
            Access::guardLogin($user, (string) Req::input('unlock_code', ''));
            Auth::startSession((string) $user['id']);
            $next = (string) Req::input('next', '');
            if ($next !== '' && str_starts_with($next, '/')) {
                Res::redirect($next);
            }
            Res::redirect('/admin');
        } catch (HttpError $e) {
            self::show('login', $e->getMessage(), $e->status);
        }
    }

    public static function register(array $args): void
    {
        self::assertSameOrigin();
        try {
            Rate::assert('register:' . Req::ipHash(), 5, 3600, '注册过于频繁，请稍后再试');
            $email = (string) Req::input('email', '');
            $password = (string) Req::input('password', '');
            $siteName = (string) Req::input('site_name', '');
            $invite = (string) Req::input('invite_code', '');
            $res = Auth::register($email, $password, $siteName, $invite === '' ? null : $invite);
            Auth::startSession((string) $res['user_id']);
            Res::redirect('/admin/s/' . rawurlencode((string) $res['site']['slug']));
        } catch (HttpError $e) {
            self::show('register', $e->getMessage(), $e->status);
        }
    }

    /** 魔法登录：智能体接入场景，开一个签名链接即自动登录后台（单次使用 + 短 TTL）。 */
    public static function magicLogin(array $args): void
    {
        $token = (string) Req::query('token', '');
        if ($token === '') {
            self::show('login', '链接无效');
            return;
        }
        try {
            [$userId, $next] = Auth::consumeMagicLink($token);
            Auth::startSession($userId);
            if ($next !== '' && str_starts_with($next, '/')) {
                Res::redirect($next);
            }
            Res::redirect('/admin');
        } catch (HttpError $e) {
            self::show('login', $e->getMessage(), $e->status);
        }
    }

    public static function logout(array $args): void
    {
        Auth::assertCsrf();
        Access::revokePass();
        Auth::logout();
        Res::redirect('/login');
    }

    /** 建站向导：已有账号但还没站点时补建 */
    public static function onboarding(array $args): void
    {
        $user = Auth::requireUser();
        $sites = Membership::sitesOf((string) $user['id']);
        if ($sites) {
            Res::redirect('/admin/s/' . rawurlencode((string) $sites[0]['slug']));
        }
        if (Req::method() === 'POST') {
            Auth::assertCsrf();
            $name = (string) Req::input('site_name', '');
            if (trim($name) === '') {
                Res::redirect('/onboarding?err=' . rawurlencode('站点名不能为空'));
            }
            $site = Sites::create((string) $user['id'], $name);
            Res::redirect('/admin/s/' . rawurlencode((string) $site['slug']));
        }
        Res::securityHeaders();
        Res::html(Views::render('onboarding', [
            'csrf' => Auth::csrf(),
            'err' => (string) (Req::query('err') ?? ''),
        ]));
    }
}
