<?php
declare(strict_types=1);

/**
 * 联系表单（框架通用能力）。
 *
 * - 渲染：页面正文/模板里写 [[contact:form]]，Shortcodes 调 renderForm()
 * - 提交：表单 POST 回当前页面（隐藏 contact_form=1），public/index.php 拦截后调 handle()
 *        校验字段 → 蜜罐 → 每 IP 每小时限流 → 落 contact_messages → Notifications::dispatch('contact.submitted')
 * - 响应：JSON（Accept/Content-Type 为 JSON 或 XHR）或 303 回原页面 ?sent=1 / ?contact_error=<code>#contact-form
 * - 后台/MCP：messages / message / updateStatus / delete
 */
final class Contact
{
    public const RATE_LIMIT_PER_HOUR = 5;

    /** 提交入口（响应并退出） */
    public static function handle(array $site, string $path): never
    {
        $res = self::process((string) $site['id'], Req::body(), $path);
        $accept = strtolower((string) (Req::header('accept') ?? ''));
        $ctype = strtolower((string) (Req::header('content-type') ?? ''));
        $xhr = strtolower((string) (Req::header('x-requested-with') ?? '')) === 'xmlhttprequest';
        $wantsJson = str_contains($accept, 'application/json') || str_contains($ctype, 'application/json') || $xhr;
        if ($wantsJson) {
            if (!empty($res['ok'])) {
                Res::json(['ok' => true, 'id' => $res['id'] ?? null]);
            }
            $code = strtoupper('CONTACT_' . (string) ($res['error'] ?? 'ERROR'));
            Res::err($code, (string) ($res['message'] ?? '提交失败'), (int) ($res['status'] ?? 422));
        }
        $base = $path === '' ? '/' : $path;
        $url = $base
            . (!empty($res['ok']) ? '?sent=1' : '?contact_error=' . rawurlencode((string) ($res['error'] ?? 'error')))
            . '#contact-form';
        Res::redirect($url);
    }

    /**
     * 校验 + 落库 + 触发通知（不输出响应，便于单测）。
     * @return array{ok:bool,id?:?string,error?:string,message?:string,status?:int}
     */
    public static function process(string $siteId, array $in, string $path = '', array $opts = []): array
    {
        // 蜜罐命中：假装成功，不落库也不通知
        if (trim((string) ($in['_hp'] ?? '')) !== '') {
            return ['ok' => true, 'id' => null];
        }
        $name = trim((string) ($in['name'] ?? ''));
        $email = trim((string) ($in['email'] ?? ''));
        $subject = trim((string) ($in['subject'] ?? ''));
        $message = trim((string) ($in['message'] ?? ''));

        if ($name === '' || mb_strlen($name) > 100
            || $email === '' || mb_strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || mb_strlen($subject) > 200
            || mb_strlen($message) < 2 || mb_strlen($message) > 5000
        ) {
            return ['ok' => false, 'error' => 'invalid', 'message' => 'Please check your name, email and message and try again.', 'status' => 422];
        }

        $ipHash = Req::ipHash();
        $limit = max(1, (int) ($opts['rate_limit'] ?? self::RATE_LIMIT_PER_HOUR));
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
        $recent = (int) Db::val(
            'SELECT COUNT(*) FROM contact_messages WHERE site_id = ? AND ip_hash = ? AND created_at >= ?',
            [$siteId, $ipHash, $cutoff]
        );
        if ($recent >= $limit) {
            return ['ok' => false, 'error' => 'rate_limited', 'message' => 'Too many messages from this connection. Please try again later.', 'status' => 429];
        }

        $id = 'cm_' . bin2hex(random_bytes(6));
        $page = mb_substr(trim($path), 0, 200);
        Db::insert('contact_messages', [
            'id' => $id,
            'site_id' => $siteId,
            'name' => mb_substr($name, 0, 100),
            'email' => $email,
            'subject' => mb_substr($subject, 0, 200),
            'message' => $message,
            'page' => $page,
            'ip_hash' => $ipHash,
            'status' => 'new',
            'created_at' => Str::now(),
        ]);

        try {
            Notifications::dispatch($siteId, 'contact.submitted', [
                'contact' => [
                    'id' => $id,
                    'name' => mb_substr($name, 0, 100),
                    'email' => $email,
                    'subject' => mb_substr($subject, 0, 200),
                    'message' => $message,
                    'page' => $page,
                ],
            ]);
        } catch (Throwable $e) {
            if (class_exists('Log')) {
                Log::error('contact.notify 失败：' . $e->getMessage(), ['site_id' => $siteId, 'message_id' => $id]);
            }
        }

        return ['ok' => true, 'id' => $id];
    }

    public static function renderForm(array $site, array $args = []): string
    {
        $sent = (string) (Req::query('sent') ?? '') === '1';
        $err = trim((string) (Req::query('contact_error') ?? ''));
        $notice = '';
        if ($sent) {
            $notice = '<div class="contact-form__notice contact-form__notice--ok" role="status">Thank you! Your message has been sent. We’ll get back to you soon.</div>';
        } elseif ($err !== '') {
            $map = [
                'invalid' => 'Please check your name, email and message and try again.',
                'rate_limited' => 'Too many messages from this connection. Please try again later.',
            ];
            $msg = $map[$err] ?? 'Something went wrong. Please try again.';
            $notice = '<div class="contact-form__notice contact-form__notice--err" role="alert">' . Str::h($msg) . '</div>';
        }
        $action = Req::path();
        if ($action === '' || $action === '/index.php') {
            $action = '/';
        }
        $extraCls = isset($args['class']) && $args['class'] !== '' && $args['class'] !== '1'
            ? ' ' . Str::h((string) $args['class'])
            : '';
        $submit = isset($args['submit']) && $args['submit'] !== '' && $args['submit'] !== '1'
            ? Str::h((string) $args['submit'])
            : 'Send message';

        return '<form class="contact-form' . $extraCls . '" id="contact-form" method="post" action="' . Str::h($action) . '#contact-form">'
            . '<input type="hidden" name="contact_form" value="1">'
            . '<div class="contact-form__hp" aria-hidden="true"><label>Leave this empty<input type="text" name="_hp" tabindex="-1" autocomplete="off"></label></div>'
            . $notice
            . '<div class="contact-form__row">'
            . '<label class="contact-form__field"><span>Name</span><input type="text" name="name" required maxlength="100" autocomplete="name"></label>'
            . '<label class="contact-form__field"><span>Email</span><input type="email" name="email" required maxlength="200" autocomplete="email"></label>'
            . '</div>'
            . '<label class="contact-form__field"><span>Subject</span><input type="text" name="subject" maxlength="200"></label>'
            . '<label class="contact-form__field"><span>Message</span><textarea name="message" rows="6" required maxlength="5000"></textarea></label>'
            . '<button type="submit" class="contact-form__submit">' . $submit . '</button>'
            . '</form>';
    }

    /* ================= 留言管理（后台 / MCP） ================= */

    public static function messages(string $siteId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return Db::all(
            'SELECT * FROM contact_messages WHERE site_id = ? ORDER BY created_at DESC LIMIT ' . $limit,
            [$siteId]
        );
    }

    public static function message(string $siteId, string $id): ?array
    {
        return Db::one('SELECT * FROM contact_messages WHERE id = ? AND site_id = ?', [$id, $siteId]);
    }

    public static function updateStatus(string $siteId, string $id, string $status): void
    {
        if (!in_array($status, ['new', 'read', 'spam'], true)) {
            throw new HttpError('留言状态必须是 new / read / spam', 422, 'CONTACT_STATUS_INVALID');
        }
        Db::q('UPDATE contact_messages SET status = ? WHERE id = ? AND site_id = ?', [$status, $id, $siteId]);
    }

    public static function delete(string $siteId, string $id): void
    {
        Db::q('DELETE FROM contact_messages WHERE id = ? AND site_id = ?', [$id, $siteId]);
    }
}
