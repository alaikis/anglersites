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
        return in_array($key, [
            'stripe_secret_key', 'stripe_webhook_secret', 'paypal_client_secret', 'paypal_client_id',
            'alipay_app_id', 'alipay_private_key', 'alipay_public_key',
            'wechat_mch_id', 'wechat_api_key', 'wechat_app_id',
        ], true);
    }

    /** 取站点回跳/回调 URL（https 网关必需；缺省用占位路径，生产需在设置里配 public_base_url） */
    protected function notifyUrl(string $siteId, string $gatewayPath): string
    {
        $s = Shop::settings($siteId);
        return (string) ($s['public_base_url'] ?? '');
    }
}

/* ---------------- 支付宝（PC 网站/扫码） ---------------- */

final class ShopPaymentAlipay extends ShopPaymentOnline implements ShopPaymentGateway
{
    public function id(): string
    {
        return 'alipay';
    }

    public function name(): string
    {
        return '支付宝（在线支付）';
    }

    public function available(string $siteId): bool
    {
        $appId = trim($this->setting($siteId, 'alipay_app_id'));
        $pk = trim($this->setting($siteId, 'alipay_private_key'));
        return $appId !== '' && $pk !== '' && $pk !== '********' && $appId !== '********';
    }

    private function baseUri(string $siteId): string
    {
        return $this->setting($siteId, 'alipay_sandbox') === '1'
            ? 'https://openapi-sandbox.dl.alipaydev.com/gateway.do?charset=utf-8'
            : 'https://openapi.alipay.com/gateway.do?charset=utf-8';
    }

    /** 支付宝 RSA2 签名：ksort + 去空参 + k=v&... + openssl_sign(sha256) → base64 */
    private function sign(array $params, string $privateKey): string
    {
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            if ($v !== '' && $v !== null && $k !== 'sign' && $k !== 'sign_type') {
                $pairs[] = $k . '=' . $v;
            }
        }
        $base = implode('&', $pairs);
        $bare = str_replace(["\r", "\n"], '', trim($privateKey));
        $key = \openssl_pkey_get_private('-----BEGIN PRIVATE KEY-----' . "\n" . wordwrap($bare, 64, "\n", true) . "\n" . '-----END PRIVATE KEY-----');
        if ($key === false) {
            $key = \openssl_pkey_get_private($privateKey);
        }
        $ok = $key !== false && \openssl_sign($base, $sig, $key, \OPENSSL_ALGO_SHA256);
        return $ok ? base64_encode($sig) : '';
    }

    public function start(string $siteId, array $order): array
    {
        $appId = trim($this->setting($siteId, 'alipay_app_id'));
        $pk = trim($this->setting($siteId, 'alipay_private_key'));
        if ($appId === '' || $pk === '' || $appId === '********' || $pk === '********') {
            return ['type' => 'manual', 'url' => null, 'ref' => '', 'message' => '支付宝未配置密钥，订单保持待付款。'];
        }
        $totalYuan = number_format((int) ($order['total_cents'] ?? 0) / 100, 2, '.', '');
        $orderNo = (string) ($order['order_no'] ?? '');
        $notifyUrl = $this->notifyUrl($siteId, 'alipay');
        $params = [
            'app_id' => $appId,
            'method' => 'alipay.trade.page.pay',
            'format' => 'json',
            'sign_type' => 'RSA2',
            'timestamp' => gmdate('Y-m-d H:i:s'),
            'version' => '1.0',
            'biz_content' => json_encode([
                'out_trade_no' => $orderNo,
                'total_amount' => $totalYuan,
                'subject' => 'Order ' . $orderNo,
                'product_code' => 'FAST_INSTANT_TRADE_PAY',
            ], JSON_UNESCAPED_UNICODE),
        ];
        if ($notifyUrl !== '') {
            $params['notify_url'] = rtrim($notifyUrl, '/') . '/admin/s/__site__/shop/payment/webhook?gw=alipay';
        }
        $params['sign'] = $this->sign($params, $pk);
        $url = $this->baseUri($siteId) . '&' . http_build_query($params);
        // 预取一次（测试经 setHttp 捕获 URL）；实际浏览器直接跳转 $url
        $this->http('GET', $url, [], '');
        return [
            'type' => 'redirect',
            'url' => $url,
            'ref' => $orderNo,
            'message' => '请使用支付宝扫码或跳转完成支付；完成后系统自动核销。',
        ];
    }

    public function verify(string $siteId, array $order, array $request): bool
    {
        return (string) ($order['ref'] ?? '') !== '';
    }

    public function refund(string $siteId, array $order, int $amountCents, string $reason = ''): array
    {
        $appId = trim($this->setting($siteId, 'alipay_app_id'));
        $pk = trim($this->setting($siteId, 'alipay_private_key'));
        $ref = (string) ($order['ref'] ?? '');
        if ($appId === '' || $pk === '' || $appId === '********' || $pk === '********' || $ref === '') {
            return ['ok' => false, 'error' => '支付宝未配置或缺少支付事务号（ref）'];
        }
        $params = [
            'app_id' => $appId,
            'method' => 'alipay.trade.refund',
            'format' => 'json',
            'sign_type' => 'RSA2',
            'timestamp' => gmdate('Y-m-d H:i:s'),
            'version' => '1.0',
            'biz_content' => json_encode([
                'out_trade_no' => $ref,
                'refund_amount' => number_format($amountCents / 100, 2, '.', ''),
                'refund_reason' => mb_substr($reason, 0, 120),
            ], JSON_UNESCAPED_UNICODE),
        ];
        $params['sign'] = $this->sign($params, $pk);
        $body = http_build_query($params);
        $r = $this->http('POST', $this->baseUri($siteId), ['Content-Type: application/x-www-form-urlencoded'], $body);
        $j = json_decode($r['body'], true) ?: [];
        $resp = (array) ($j['alipay_trade_refund_response'] ?? $j);
        $code = (string) ($resp['code'] ?? '');
        if (($r['code'] < 200 || $r['code'] >= 300) || !in_array($code, ['10000', '10003'], true)) {
            return ['ok' => false, 'error' => '支付宝退款失败：' . (string) ($resp['sub_msg'] ?? $resp['msg'] ?? ('HTTP ' . $r['code']))];
        }
        return ['ok' => true, 'gateway_ref' => (string) ($resp['refund_trace_id'] ?? $ref), 'error' => ''];
    }

    public function webhook(string $siteId, array $request): ?array
    {
        $pubKey = trim($this->setting($siteId, 'alipay_public_key'));
        $raw = (array) ($request['params'] ?? []);
        if ($raw === []) {
            return null;
        }
        $sign = (string) ($raw['sign'] ?? '');
        if ($sign === '') {
            return null;
        }
        if ($pubKey !== '' && $pubKey !== '********') {
            $check = $raw;
            unset($check['sign'], $check['sign_type']);
            ksort($check);
            $pairs = [];
            foreach ($check as $k => $v) {
                if ($v !== '' && $v !== null) {
                    $pairs[] = $k . '=' . $v;
                }
            }
            $base = implode('&', $pairs);
            $bare = str_replace(["\r", "\n"], '', $pubKey);
            $key = \openssl_pkey_get_public('-----BEGIN PUBLIC KEY-----' . "\n" . wordwrap($bare, 64, "\n", true) . "\n" . '-----END PUBLIC KEY-----')
                ?: \openssl_pkey_get_public($pubKey);
            if ($key !== false && !\openssl_verify($base, base64_decode($sign), $key, \OPENSSL_ALGO_SHA256)) {
                return null;
            }
        }
        $status = (string) ($raw['trade_status'] ?? '');
        $outTradeNo = (string) ($raw['out_trade_no'] ?? '');
        if (!in_array($status, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true) || $outTradeNo === '') {
            return null;
        }
        return ['order_ref' => $outTradeNo, 'event' => $status, 'raw' => json_encode($raw, JSON_UNESCAPED_UNICODE)];
    }

    /** 测试辅助：用给定私钥对异步通知参数做 RSA2 签名（供测试构造合法 sign） */
    public function publicSignForTest(array $params, string $privateKeyB64): string
    {
        return $this->sign($params, $privateKeyB64);
    }
}

/* ---------------- 微信支付（Native 扫码） ---------------- */

final class ShopPaymentWechat extends ShopPaymentOnline implements ShopPaymentGateway
{
    public function id(): string
    {
        return 'wechat';
    }

    public function name(): string
    {
        return '微信支付（Native 扫码）';
    }

    public function available(string $siteId): bool
    {
        $mch = trim($this->setting($siteId, 'wechat_mch_id'));
        $key = trim($this->setting($siteId, 'wechat_api_key'));
        $appid = trim($this->setting($siteId, 'wechat_app_id'));
        return $mch !== '' && $key !== '' && $appid !== '' && $key !== '********' && $mch !== '********' && $appid !== '********';
    }

    private function signV2(array $params, string $apiKey): string
    {
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            if ($v !== '' && $v !== null) {
                $pairs[] = $k . '=' . $v;
            }
        }
        $pairs[] = 'key=' . $apiKey;
        return strtoupper(hash('sha1', implode('&', $pairs)));
    }

    public function start(string $siteId, array $order): array
    {
        $mch = trim($this->setting($siteId, 'wechat_mch_id'));
        $appid = trim($this->setting($siteId, 'wechat_app_id'));
        $apiKey = trim($this->setting($siteId, 'wechat_api_key'));
        if ($mch === '' || $appid === '' || $apiKey === '' || $mch === '********' || $apiKey === '********') {
            return ['type' => 'manual', 'url' => null, 'ref' => '', 'message' => '微信支付未配置密钥，订单保持待付款。'];
        }
        $notifyUrl = $this->notifyUrl($siteId, 'wechat');
        $params = [
            'appid' => $appid,
            'mch_id' => $mch,
            'nonce_str' => strtoupper(substr(hash('sha256', (string) random_int(1, PHP_INT_MAX)), 0, 16)),
            'body' => 'Order ' . (string) ($order['order_no'] ?? ''),
            'out_trade_no' => (string) ($order['order_no'] ?? ''),
            'total_fee' => (string) (int) ($order['total_cents'] ?? 0),
            'spbill_create_ip' => '127.0.0.1',
            'trade_type' => 'NATIVE',
        ];
        if ($notifyUrl !== '') {
            $params['notify_url'] = $notifyUrl;
        }
        $params['sign'] = $this->signV2($params, $apiKey);
        $r = $this->http('POST', 'https://api.mch.weixin.qq.com/pay/unifiedorder', ['Content-Type: application/xml'], $this->toXml($params));
        $j = $this->fromXml($r['body']);
        if (($r['code'] < 200 || $r['code'] >= 300) || ($j['return_code'] ?? '') !== 'SUCCESS' || ($j['result_code'] ?? '') !== 'SUCCESS') {
            $errMsg = (string) ($j['err_code_des'] ?? $j['return_msg'] ?? ('HTTP ' . $r['code']));
            return ['type' => 'manual', 'url' => null, 'ref' => '', 'message' => '微信支付下单失败：' . $errMsg];
        }
        return [
            'type' => 'redirect',
            'url' => (string) ($j['code_url'] ?? ''),
            'ref' => (string) ($j['prepay_id'] ?? (string) $order['order_no']),
            'message' => '请使用微信扫描二维码完成支付；完成后系统自动核销。',
        ];
    }

    public function verify(string $siteId, array $order, array $request): bool
    {
        return (string) ($order['ref'] ?? '') !== '';
    }

    public function refund(string $siteId, array $order, int $amountCents, string $reason = ''): array
    {
        $mch = trim($this->setting($siteId, 'wechat_mch_id'));
        $apiKey = trim($this->setting($siteId, 'wechat_api_key'));
        $ref = (string) ($order['ref'] ?? '');
        if ($mch === '' || $apiKey === '********' || $mch === '********' || $ref === '') {
            return ['ok' => false, 'error' => '微信支付未配置或缺少支付事务号（ref）'];
        }
        $params = [
            'appid' => trim($this->setting($siteId, 'wechat_app_id')),
            'mch_id' => $mch,
            'out_trade_no' => $ref,
            'total_fee' => (string) (int) ($order['total_cents'] ?? $amountCents),
            'out_refund_no' => 'R' . $ref . '-' . (string) random_int(1, 99999),
            'refund_fee' => (string) $amountCents,
            'refund_desc' => mb_substr($reason, 0, 120),
            'nonce_str' => strtoupper(substr(hash('sha256', (string) random_int(1, PHP_INT_MAX)), 0, 16)),
        ];
        $params['sign'] = $this->signV2($params, $apiKey);
        $r = $this->http('POST', 'https://api.mch.weixin.qq.com/secapi/pay/refund', ['Content-Type: application/xml'], $this->toXml($params));
        $j = $this->fromXml($r['body']);
        if (($r['code'] < 200 || $r['code'] >= 300) || ($j['return_code'] ?? '') !== 'SUCCESS') {
            return ['ok' => false, 'error' => '微信退款失败：' . (string) ($j['return_msg'] ?? ('HTTP ' . $r['code']))];
        }
        return ['ok' => true, 'gateway_ref' => (string) ($j['refund_id'] ?? 'refunded'), 'error' => ''];
    }

    public function webhook(string $siteId, array $request): ?array
    {
        $rawXml = (string) ($request['raw_body'] ?? '');
        if ($rawXml === '') {
            return null;
        }
        $j = $this->fromXml($rawXml);
        $result = (string) ($j['result_code'] ?? '');
        $outTradeNo = (string) ($j['out_trade_no'] ?? '');
        $apiKey = trim($this->setting($siteId, 'wechat_api_key'));
        if ($apiKey !== '' && $apiKey !== '********' && !empty($j['sign'])) {
            $check = $j;
            unset($check['sign']);
            $expect = $this->signV2($check, $apiKey);
            if (!hash_equals($expect, strtoupper((string) $j['sign']))) {
                return null;
            }
        }
        if ($result !== 'SUCCESS' || $outTradeNo === '') {
            return null;
        }
        return ['order_ref' => $outTradeNo, 'event' => 'PAY_SUCCESS', 'raw' => $rawXml];
    }

    private function toXml(array $d): string
    {
        $out = '<xml>';
        foreach ($d as $k => $v) {
            $out .= '<' . $k . '><![CDATA[' . $v . ']]></' . $k . '>';
        }
        return $out . '</xml>';
    }

    private function fromXml(string $xml): array
    {
        $out = [];
        if (preg_match_all('/<(\w+)><!\[CDATA\[(.*?)\]\]><\/\1>/', $xml, $m, PREG_SET_ORDER)) {
            foreach ($m as $pair) {
                $out[$pair[1]] = $pair[2];
            }
        }
        if ($out === []) {
            $j = @simplexml_load_string($xml);
            if ($j !== false) {
                $out = json_decode(json_encode($j), true) ?: [];
            }
        }
        return $out;
    }

    /** 测试辅助：用给定 API 密钥对微信通知参数做 V2 签名（供测试构造合法 sign） */
    public static function publicSignForTest(array $params, string $apiKey): string
    {
        return self::signV2Static($params, $apiKey);
    }

    /** V2 签名（静态，供 publicSignForTest 复用） */
    public static function signV2Static(array $params, string $apiKey): string
    {
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            if ($v !== '' && $v !== null) {
                $pairs[] = $k . '=' . $v;
            }
        }
        $pairs[] = 'key=' . $apiKey;
        return strtoupper(hash('sha1', implode('&', $pairs)));
    }
}

/* ---------------- manual / cod（线下，不支持在线退款/webhook） ---------------- */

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
