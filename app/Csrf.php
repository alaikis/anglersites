<?php
declare(strict_types=1);

/* ============================================================
 * CSRF：双提交 Cookie + 表单隐藏域，仅用于后台表单（PRG）
 * API / MCP 走 Bearer PAT，不需要 CSRF
 * ============================================================ */

final class Csrf
{
    public const COOKIE = 'ac_csrf';

    public static function token(): string
    {
        $t = Req::cookie(self::COOKIE);
        if (is_string($t) && preg_match('/^[A-Za-z0-9]{32,64}$/', $t)) {
            return $t;
        }
        $t = Str::rand(32);
        setcookie(self::COOKIE, $t, [
            'expires' => time() + 86400 * 7,
            'path' => '/',
            'httponly' => false,
            'samesite' => 'Lax',
            'secure' => (($_SERVER['HTTPS'] ?? '') === 'on'),
        ]);
        $_COOKIE[self::COOKIE] = $t;
        return $t;
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . Str::h(self::token()) . '">';
    }

    public static function assert(): void
    {
        $sent = (string) ($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $have = (string) (Req::cookie(self::COOKIE) ?? '');
        if ($have !== '' && $sent !== '' && hash_equals($have, $sent)) {
            return;
        }
        // 兜底：同源 Origin 校验。Cookie 已是 SameSite=Lax，跨站表单不会带 Cookie
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
            $origin = $ref !== '' ? (string) parse_url($ref, PHP_URL_SCHEME) . '://' . (string) parse_url($ref, PHP_URL_HOST)
                : '';
            if ($ref !== '' && parse_url($ref, PHP_URL_PORT)) {
                $origin .= ':' . parse_url($ref, PHP_URL_PORT);
            }
        }
        $originHost = $origin !== '' ? strtolower((string) parse_url($origin, PHP_URL_HOST)) : '';
        if ($originHost !== '' && $originHost === explode(':', $host)[0]) {
            return;
        }
        throw new HttpError('表单已过期，请刷新页面后重试', 403, 'CSRF_INVALID');
    }
}
