# Design: shop-order-email（S17 客户订单邮件）

## 决策

### 渠道类型而非独立通道
- 复用现有 `notification_channels` + `notification_deliveries` 机制（投递日志/重试/门控统一），新增 kind `shop_email` 而非另起一套邮件系统。
- `shop_email` 与 `email` 的区别：收件人**动态**解析自事件 payload 的 `order.buyer_email`，`email` 则是渠道配置里的静态收件箱（商家侧）。
- 二者共用系统级 SMTP（`settings site_id='0'` 的 `smtp_*`）与 transport 注入测试钩子。

### 门控
- 买家邮件开关放 `shop_settings.shop_email_enabled`（默认 `1`），与商家侧 `notify_on_order` 独立。
- 通过在 `dispatch` 增 `$gates` 参数（按渠道 kind 开关）实现：`Shop` 各事件点传 `['shop_email' => shop_email_enabled==='1']`；关闭时 `channelsForEvent` 命中后直接跳过该 kind，不产生投递日志。
- 商家侧 webhook/telegram/email 渠道不受 `shop_email_enabled` 影响。

### 收件人缺失
- 订单无 `buyer_email` 时，`shop_email` 投递记为 `failed`（`收件邮箱为空`），不阻塞下单/发货/退款主流程（`dispatch` 调用均包在 try/catch，通知失败只记日志）。

## 事件与 payload

| 事件 | 触发点 | payload.order 关键字段 |
|---|---|---|
| `shop.order.created` | `Shop::checkout` | `order_no, buyer, buyer_email, total_cents, currency` |
| `shop.order.paid` | `setOrderStatus`→paid | `order_no, buyer_email` |
| `shop.order.shipped` | `setOrderStatus`→shipped | `order_no, tracking, buyer_email, total_cents, currency` |
| `shop.order.refunded`（新） | `Shop::createRefund` | `order_no, buyer_email, refund_cents, reason, currency` |

## 正文（`buildShopEmailMessage`）
- 确认：站点名 + 订单号 + 金额 + 发货预告。
- 发货：订单号 + 物流单号 + 金额。
- 退款：订单号 + 退款金额 + 原因。
- 主题 = `[前缀?] 站点名 订单 {order_no} {已收到/已发货/退款}`。

## 非目标
- 不做邮件模板可视化编辑；正文为结构化文本。
- 不做多语言邮件（跟随站点默认语）。
- 不实现新 SMTP 配置页（复用系统级 `smtp_*`）。
