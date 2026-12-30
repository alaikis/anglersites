# shop-order-lookup delta spec

## Requirements

### Requirement: 游客订单查询
系统 SHALL 提供 `/order-lookup`：买家凭订单号与下单邮箱查询订单详情；不匹配时统一提示「订单号或邮箱不匹配」，
不泄露订单是否存在。

#### Scenario: 订单号 + 邮箱匹配
- **WHEN** 提交订单号与下单邮箱
- **THEN** 渲染订单详情页（状态、时间、物流单号、商品行、金额拆分、收货信息）

#### Scenario: 邮箱不匹配
- **WHEN** 订单号正确但邮箱不匹配
- **THEN** 返回 null，页面提示「订单号或邮箱不匹配」

#### Scenario: 订单号不存在
- **WHEN** 订单号不存在
- **THEN** 返回 null（与不匹配同一提示）

### Requirement: 查询入口
系统 SHALL 在下单成功页提供「查询订单」链接（带订单号），并支持 `/order-lookup?order=NO&email=...` 直接查询。

#### Scenario: 下单页查询链接
- **WHEN** 渲染 `/order-placed`
- **THEN** 页面含 `/order-lookup?order={order_no}` 链接
