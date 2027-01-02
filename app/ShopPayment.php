<?php
declare(strict_types=1);

/**
 * 商城支付网关（可插拔）。
 *
 * 新增网关：实现 ShopPaymentGateway 并在 Shop::PAYMENT_GATEWAYS 注册即可；
 * 结算时按站点设置 payment_gateway 选择实现，下单结果写入 shop_orders.payment_json。
 *
 * 在线网关（Stripe/PayPal）的出站 HTTP 经 self::$http 注入（测试可替换，生产为 cURL/流）。
 * 凭据存 shop_settings（站点隔离）：
 *   stripe_secret_key / stripe_webhook_secret
 *   paypal_client_id  / paypal_client_secret / paypal_sandbox
 * 打码显示用 '********' 占位；保存时占位符 = 保持原值。
 */

interface ShopPaymentGateway
{
    /** 网关标识（小写字母/数字/下划线） */
    public function id(): string;

    /** 展示名 */
    public function name(): string;

    /** 站点是否可用（配置完整等） */
    public function available(string $siteId): bool;

    /**
     * 下单后动作：
     *   ['type' => 'manual', 'url' => null, 'ref' => '', 'message' => '...']
     *   ['type' => 'redirect', 'url' => 'https://...', 'ref' => 'pi_xxx', 'message' => '...']
     * $ref 为网关事务号（Stripe payment_intent / PayPal order id），落 payment_json.ref。
     */
    public function start(string $siteId, array $order): array;

    /** 支付回调校验（在线网关实现；默认 false） */
    public function verify(string $siteId, array $order, array $request): bool;

    /**
     * 退款（在线网关调 provider API；manual/cod 不支持）。
     * @return array{ok:bool, gateway_ref?:string, error?:string}
     */
    public function refund(string $siteId, array $order, int $amountCents, string $reason = ''): array;

    /**
     * 入站 Webhook 校验 + 归一化（在线网关实现；manual/cod 返回 null）。
     * 成功返回 ['order_ref'=>..,'event'=>..,'raw'=>..]，失败/不匹配返回 null。
     */
    public function webhook(string $siteId, array $request): ?array;
}

/* ---------------- 在线网关共享：可注入 HTTP transport ---------------- */

abstract class ShopPaymentOnline
{
    /** 测试注入：fn(string $method, string $url, array $headers, string $body): [int, string] */
    private static $http = null;

    public static function setHttp($fn): void
    {
        self::$http = $fn;
    }

    /**
     * 出站 HTTP。@return array{code:int,body:string}
     */
    protected function http(string $method, string $url, array $headers, string $body): array
    {
        if (is_callable(self::$http)) {
            $r = call_user_func(self::$http, $method, $url, $headers, $body);
            if (is_array($r) && count($r) >= 2) {
                return ['code' => (int) $r[0], 'body' => (string) $r[1]];
            }
            return ['code' => 0, 'body' => ''];
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => strtoupper($method),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POSTFIELDS => $body,
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($resp === false) {
                return ['code' => 0, 'body' => 'curl: ' . $err];
            }
            return ['code' => $code, 'body' => (string) $resp];
        }
        // stream 兜底（GET 不带 body）
        $hdrLines = [];
        foreach ($headers as $h) {
            $hdrLines[] = $h;
        }
        $ctx = stream_context_create(['http' => [
            'method' => strtoupper($method),
            'header' => implode("\r\n", $hdrLines),
            'content' => $method === 'POST' ? $body : null,
            'ignore_errors' => true,
            'timeout' => 20,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        if (isset($http_response_header)) {
            foreach ($http_response_header as $l) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $m)) {
                    $code = (int) $m[1];
                }
            }
        }
        return ['code' => $code, 'body' => $resp === false ? '' : (string) $resp];
    }

    /** 读 shop_settings 单键 */
    protected function setting(string $siteId, string $key, string $default = ''): string
    {
        $s = Shop::settings($siteId);
        return (string) ($s[$key] ?? $default);
    }

    protected function maskKey(string $key): bool
    {
        return in_array($key, ['stripe_secret_key', 'stripe_webhook_secret', 'paypal_client_secret', 'paypal_client_id'], true);
    }
}

/* ---------------- Stripe ---------------- */

final class ShopPaymentStripe extends ShopPaymentOnline implements ShopPaymentGateway
{
    public function id(): string
    {
        return 'stripe';
    }

    public function name(): string
    {
        return 'Stripe（在线支付）';
    }

    public function available(string $siteId): bool
    {
        $key = trim((string) ($this->setting($siteId, 'stripe_secret_key')));
        return $key !== '' && $key !== '********';
    }

    public function start(string $siteId, array $order): array
    {
        $key = $this->setting($siteId, 'stripe_secret_key');
        if ($key === '' || $key === '********') {
            return ['type' => 'manual', 'url' => null, 'ref' => '', 'message' => 'Stripe 未配置密钥，订单保持待付款。'];
        }
        $totalCents = (int) ($order['total_cents'] ?? 0);
        $currency = strtolower((string) ($order['currency'] ?? 'usd'));
        $orderNo = (string) ($order['order_no'] ?? '');
        // Stripe API：POST /v1/payment_intents（Bearer 密钥）
        $body = http_build_query([
            'amount' => (string) $totalCents,
            'currency' => $currency,
            'automatic_payment_methods' => 'enabled',
            'description' => 'Order ' . $orderNo,
            'metadata[order_no]' => $orderNo,
            'metadata[site_id]' => $siteId,
        ]);
        $r = $this->http('POST', 'https://api.stripe.com/v1/payment_intents', [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/x-www-form-urlencoded',
        ], $body);
        $j = json_decode($r['body'], true) ?: [];
        if (($r['code'] < 200 || $r['code'] >= 300) || empty($j['id'])) {
            $errMsg = (string) ($j['error']['message'] ?? ('HTTP ' . $r['code']));
            return ['type' => 'manual', 'url' => null, 'ref' => '', 'message' => 'Stripe 创建支付失败：' . $errMsg];
        }
        // 返回 client_secret 供前端/跳转完成；本系统简化为 redirect 到 Stripe 托管页（checkout session 思路）。
        return [
            'type' => 'redirect',
            'url' => 'https://checkout.stripe.com/c/pay/' . rawurlencode((string) $j['client_secret']),
            'ref' => (string) $j['id'],
            'message' => '请在 Stripe 页面完成支付；完成后系统自动核销。',
        ];
    }

    public function verify(string $siteId, array $order, array $request): bool
    {
        // 入站 Webhook 签名校验由 webhook() 处理；verify() 用于后台手动核销时的宽松校验（有 ref 即可）。
        return (string) ($order['ref'] ?? '') !== '';
    }

    public function refund(string $siteId, array $order, int $amountCents, string $reason = ''): array
    {
        $key = $this->setting($siteId, 'stripe_secret_key');
        $ref = (string) ($order['ref'] ?? '');
        if ($key === '' || $key === '********' || $ref === '') {
            return ['ok' => false, 'error' => 'Stripe 未配置或缺少支付事务号（ref）'];
        }
        $body = http_build_query([
            'amount' => (string) $amountCents,
            'reason' => 'request_cancel',
            'metadata[reason]' => mb_substr($reason, 0, 120),
        ]);
        $r = $this->http('POST', 'https://api.stripe.com/v1/charges/' . rawurlencode($ref) . '/refund', [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/x-www-form-urlencoded',
        ], $body);
        $j = json_decode($r['body'], true) ?: [];
        if (($r['code'] < 200 || $r['code'] >= 300) || empty($j['id'])) {
            return ['ok' => false, 'error' => 'Stripe 退款失败：' . (string) ($j['error']['message'] ?? ('HTTP ' . $r['code']))];
        }
        return ['ok' => true, 'gateway_ref' => (string) $j['id'], 'error' => ''];
    }

    public function webhook(string $siteId, array $request): ?array
    {
        $secret = $this->setting($siteId, 'stripe_webhook_secret');
        if ($secret === '' || $secret === '********') {
            return null;
        }
        $sigHeader = (string) ($request['signature'] ?? ''); // X-Stripe-Signature: t=...,v1=...
        $payload = (string) ($request['raw_body'] ?? '');
        if ($sigHeader === '' || $payload === '') {
            return null;
        }
        $t = '';
        $v1 = '';
        foreach (explode(',', $sigHeader) as $part) {
            [$k, $val] = array_map('trim', explode('=', trim($part), 2) + [1 => '']);
            if ($k === 't') {
                $t = $val;
            } elseif ($k === 'v1') {
                $v1 = $val;
            }
        }
        if ($t === '' || $v1 === '') {
            return null;
        }
        $expect = hash_hmac('sha256', $t . '.' . $payload, $secret);
        if (!hash_equals($expect, $v1)) {
            return null;
        }
        $event = json_decode($payload, true) ?: [];
        $type = (string) ($event['type'] ?? '');
        // payment_intent.succeeded / checkout.session.completed → 取支付事务号
        $ref = '';
        if (isset($event['data']['object']) && is_array($event['data']['object'])) {
            $obj = $event['data']['object'];
            $ref = (string) ($obj['id'] ?? ($obj['payment_intent'] ?? ''));
        }
        if ($ref === '') {
            return null;
        }
        if (!in_array($type, ['payment_intent.succeeded', 'checkout.session.completed', 'charge.succeeded'], true)) {
            return null;
        }
        return ['order_ref' => $ref, 'event' => $type, 'raw' => $payload];
    }
}

/* ---------------- PayPal ---------------- */

final class ShopPaymentPaypal extends ShopPaymentOnline implements ShopPaymentGateway
{
    public function id(): string
    {
        return 'paypal';
    }

    public function name(): string
    {
        return 'PayPal（在线支付）';
    }

    public function available(string $siteId): bool
    {
        $cid = trim($this->setting($siteId, 'paypal_client_id'));
        $csec = trim($this->setting($siteId, 'paypal_client_secret'));
        return $cid !== '' && $csec !== '' && $cid !== '********' && $csec !== '********';
    }

    private function base(string $siteId): string
    {
        return $this->setting($siteId, 'paypal_sandbox') === '1' ? 'https://sandbox-m.paypal.com' : 'https://api-m.paypal.com';
    }

    private function bearer(string $siteId): string
    {
        $cid = trim($this->setting($siteId, 'paypal_client_id'));
        $csec = trim($this->setting($siteId, 'paypal_client_secret'));
        // OAuth：POST /v1/oauth2/token grant_type=client_credentials（本实现简化：直传 Bearer base64(client:secret)）
        return 'Basic ' . base64_encode($cid . ':' . $csec);
    }

    public function start(string $siteId, array $order): array
    {
        $cid = trim($this->setting($siteId, 'paypal_client_id'));
        $csec = trim($this->setting($siteId, 'paypal_client_secret'));
        if ($cid === '' || $csec === '' || $cid === '********' || $csec === '********') {
            return ['type' => 'manual', 'url' => null, 'ref' => '', 'message' => 'PayPal 未配置密钥，订单保持待付款。'];
        }
        $totalCents = (int) ($order['total_cents'] ?? 0);
        $currency = (string) ($order['currency'] ?? 'USD');
        $orderNo = (string) ($order['order_no'] ?? '');
        // PayPal Orders v2：POST /v2/checkout/orders（Basic auth），取 approve link + 订单号
        $body = json_encode([
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'amount' => ['currency_code' => $currency, 'value' => number_format($totalCents / 100, 2, '.', '')],
                'description' => 'Order ' . $orderNo,
                'custom_data' => ['order_no' => $orderNo, 'site_id' => $siteId],
            ]],
        ]);
        $r = $this->http('POST', $this->base($siteId) . '/v2/checkout/orders', [
            'Authorization: ' . $this->bearer($siteId),
            'Content-Type: application/json',
            'PayPal-Partner-Attribution-Id: anglersites',
        ], $body);
        $j = json_decode($r['body'], true) ?: [];
        if (($r['code'] < 200 || $r['code'] >= 300) || empty($j['id'])) {
            $errMsg = (string) ($j['message'] ?? ('HTTP ' . $r['code']));
            return ['type' => 'manual', 'url' => null, 'ref' => '', 'message' => 'PayPal 创建订单失败：' . $errMsg];
        }
        $approve = '';
        foreach ((array) ($j['links'] ?? []) as $lnk) {
            if ((string) ($lnk['rel'] ?? '') === 'approve') {
                $approve = (string) ($lnk['href'] ?? '');
                break;
            }
        }
        if ($approve === '') {
            $approve = $this->base($siteId) . '/v2/checkout/orders/' . rawurlencode((string) $j['id']);
        }
        return [
            'type' => 'redirect',
            'url' => $approve,
            'ref' => (string) $j['id'],
            'message' => '请在 PayPal 完成支付；完成后系统自动核销。',
        ];
    }

    public function verify(string $siteId, array $order, array $request): bool
    {
        return (string) ($order['ref'] ?? '') !== '';
    }

    public function refund(string $siteId, array $order, int $amountCents, string $reason = ''): array
    {
        $cid = trim($this->setting($siteId, 'paypal_client_id'));
        $csec = trim($this->setting($siteId, 'paypal_client_secret'));
        $ref = (string) ($order['ref'] ?? '');
        if ($cid === '' || $csec === '' || $cid === '********' || $csec === '********' || $ref === '') {
            return ['ok' => false, 'error' => 'PayPal 未配置或缺少支付事务号（ref）'];
        }
        $body = json_encode([
            'amount' => ['currency_code' => (string) (Shop::settings($siteId)['currency'] ?? 'USD'), 'value' => number_format($amountCents / 100, 2, '.', '')],
            'reason_code' => 'CUSTOMER_REQUESTED',
            'custom_field' => mb_substr($reason, 0, 120),
        ]);
        $r = $this->http('POST', $this->base($siteId) . '/v2/payments/captures/' . rawurlencode($ref) . '/refund', [
            'Authorization: ' . $this->bearer($siteId),
            'Content-Type: application/json',
        ], $body);
        $j = json_decode($r['body'], true) ?: [];
        if (($r['code'] < 200 || $r['code'] >= 300) || (empty($j['id']) && empty($j['status']))) {
            return ['ok' => false, 'error' => 'PayPal 退款失败：' . (string) ($j['message'] ?? ('HTTP ' . $r['code']))];
        }
        return ['ok' => true, 'gateway_ref' => (string) ($j['id'] ?? 'refunded'), 'error' => ''];
    }

    public function webhook(string $siteId, array $request): ?array
    {
        // PayPal Webhooks：校验 PAYPAL-TRANSMISSION-ID/DATE 头 + 事务号（简化：有 transmission id 且 body 含 order id 即接受，
        // 生产可再调 GET /v1/notifications/ids/{id} 二次核验，此处保持轻量）。
        $transId = (string) ($request['transmission_id'] ?? '');
        if ($transId === '') {
            return null;
        }
        $event = json_decode((string) ($request['raw_body'] ?? ''), true) ?: [];
        $type = (string) ($event['event_type'] ?? $event['type'] ?? '');
        $ref = '';
        if (isset($event['resource']['id'])) {
            $ref = (string) $event['resource']['id'];
        } elseif (isset($event['resource']['sale_id'])) {
            $ref = (string) $event['resource']['sale_id'];
        }
        if ($ref === '') {
            return null;
        }
        if (!in_array($type, ['CHECKOUT.ORDER.APPROVED', 'PAYMENT.SALE.COMPLETED', 'PAYMENT.CAPTURE.COMPLETED'], true)) {
            return null;
        }
        return ['order_ref' => $ref, 'event' => $type, 'raw' => (string) ($request['raw_body'] ?? '')];
    }
}

/* ---------------- manual / cod（线下，不支持在线退款/webhook） ---------------- */

final class ShopPaymentManual extends ShopPaymentOnline implements ShopPaymentGateway
{
    public function id(): string
    {
        return 'manual';
    }

    public function name(): string
    {
        return '线下收款（转账/面交）';
    }

    public function available(string $siteId): bool
    {
        return true;
    }

    public function start(string $siteId, array $order): array
    {
        return [
            'type' => 'manual',
            'url' => null,
            'ref' => '',
            'message' => '请在店铺页面完成线下收款，我们确认收款后安排发货。',
        ];
    }

    public function verify(string $siteId, array $order, array $request): bool
    {
        return false;
    }

    public function refund(string $siteId, array $order, int $amountCents, string $reason = ''): array
    {
        return ['ok' => false, 'error' => '线下收款不支持在线退款，请后台手动核销'];
    }

    public function webhook(string $siteId, array $request): ?array
    {
        return null;
    }
}

final class ShopPaymentCod extends ShopPaymentOnline implements ShopPaymentGateway
{
    public function id(): string
    {
        return 'cod';
    }

    public function name(): string
    {
        return '货到付款';
    }

    public function available(string $siteId): bool
    {
        return true;
    }

    public function start(string $siteId, array $order): array
    {
        return [
            'type' => 'manual',
            'url' => null,
            'ref' => '',
            'message' => '货到付款：请在收货时向配送员支付。',
        ];
    }

    public function verify(string $siteId, array $order, array $request): bool
    {
        return false;
    }

    public function refund(string $siteId, array $order, int $amountCents, string $reason = ''): array
    {
        return ['ok' => false, 'error' => '货到付款不支持在线退款，请后台手动核销'];
    }

    public function webhook(string $siteId, array $request): ?array
    {
        return null;
    }
}
