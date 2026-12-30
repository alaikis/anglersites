# shop-order-admin delta spec

## Requirements

### Requirement: 订单备注 / 时间线
系统 SHALL 在 `shop_order_notes` 记录订单备注（内容/操作人/时间），后台订单详情可添加并展示；
空备注抛 `SHOP_NOTE_EMPTY`。

#### Scenario: 添加备注
- **WHEN** 后台提交备注「已电话确认」
- **THEN** 走 PRG，订单时间线新增一条记录

#### Scenario: 空备注
- **WHEN** `Shop::addOrderNote` 传入空白
- **THEN** 抛 `SHOP_NOTE_EMPTY`

### Requirement: 订单搜索与分页
系统 SHALL 支持后台订单列表按关键词（订单号/买家/邮箱）搜索与分页（`?q=` / `?page=`），
并在 `Shop::ordersPage` 返回 `items/total/page/pages`。

#### Scenario: 搜索命中
- **WHEN** 搜索买家名
- **THEN** 返回该订单

#### Scenario: 状态筛选
- **WHEN** `status=cancelled`
- **THEN** 只返回已取消订单

### Requirement: 订单编辑
系统 SHALL 支持后台修改订单收件信息（收货人/邮箱/电话/城市/邮编/地址/备注）。

#### Scenario: 保存收件信息
- **WHEN** 后台提交收件信息表单
- **THEN** 订单字段更新

### Requirement: 发票打印
系统 SHALL 提供打印友好的订单发票页 `/admin/s/{site}/shop/orders/{id}/invoice`，
含商品行、金额拆分、收货信息与物流单号。

#### Scenario: 发票页
- **WHEN** 访问发票页
- **THEN** 返回 200 且含商品名、合计与订单号
