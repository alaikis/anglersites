# Design: shop-payment-gateway（S9 支付网关接口与实现）

## 接口（`app/ShopPayment.php`）

```php
interface ShopPaymentGateway {
    public function id(): string;
    public function name(): string;
    public function available(string $siteId): bool;
    public function start(string $siteId, array $order): array; // ['type' => 'manual'|'redirect', 'url' => ?string, 'message' => string]
    public function verify(string $siteId, array $order, array $request): bool;
}
```

- `ShopPaymentManual`：线下收款（转账/面交），`start` 返回 manual 提示。
- `ShopPaymentCod`：货到付款，`start` 返回货到付款提示。

## 注册与选择（`app/Shop.php`）

- `const PAYMENT_GATEWAYS = ['manual' => ShopPaymentManual::class, 'cod' => ShopPaymentCod::class]`。
- `gateways($siteId)`：遍历注册表，`available()` 为真的实现。
- `currentGateway($siteId)`：取 `settings.payment_gateway`，不可用回落 manual。
- `settings()` 默认 `payment_gateway = 'manual'`。

## 结算

- `checkout()`：`$gw = currentGateway()`；`$gwStart = $gw->start(...)`；
  `payment_json = {gateway, gateway_name, type, status(pending|redirect), message, url}`。
- `checkoutHtml()`：显示「支付方式：{name}」。
- `orderPlacedHtml()`：显示网关名与提示文案。

## 后台 / MCP

- 商城设置：网关下拉（来自 `Shop::gateways()`），保存时校验必须是已注册网关。
- 订单详情：显示支付方式（`payment_json.gateway_name`）。
- MCP `shop_settings_get/set`：`payment_gateway`；`shapeShopOrder`：`gateway`。

## 测试

- `shop_products_test`：内置网关注册、非法回落 manual、currentGateway、COD 下单写 payment_json、下单页/结算页提示、后台保存网关。
- `elementor_mcp_test`：设置读写网关、订单出参含 gateway。
