<?php
declare(strict_types=1);

/**
 * 商城支付网关（可插拔）。
 *
 * 新增网关：实现 ShopPaymentGateway 并在 Shop::PAYMENT_GATEWAYS 注册即可；
 * 结算时按站点设置 payment_gateway 选择实现，下单结果写入 shop_orders.payment_json。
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
     *   ['type' => 'manual', 'url' => null, 'message' => '...']    线下收款（订单保持 pending，等后台核销）
     *   ['type' => 'redirect', 'url' => 'https://...', 'message' => '...']  在线支付（跳转）
     */
    public function start(string $siteId, array $order): array;

    /** 支付回调校验（在线网关实现；默认 false） */
    public function verify(string $siteId, array $order, array $request): bool;
}

/** 线下收款（转账 / 面交）：下单后待付款，由后台核销 */
final class ShopPaymentManual implements ShopPaymentGateway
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
            'message' => '请在店铺页面完成线下收款，我们确认收款后安排发货。',
        ];
    }

    public function verify(string $siteId, array $order, array $request): bool
    {
        return false;
    }
}

/** 货到付款：下单确认后发货，收货时收款 */
final class ShopPaymentCod implements ShopPaymentGateway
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
            'message' => '货到付款：请在收货时向配送员支付。',
        ];
    }

    public function verify(string $siteId, array $order, array $request): bool
    {
        return false;
    }
}
