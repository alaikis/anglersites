# shop-customer-accounts delta spec

## Requirements

### Requirement: 客户注册与登录
系统 SHALL 提供 `shop_customers`（站点内邮箱唯一、密码强哈希）与独立客户会话（cookie `ac_shop_customer`，区别于平台后台）；`Shop::registerCustomer`（邮箱大小写不敏感去重、密码≥6 位）、`loginCustomer`（校验 + 签发会话）、`logoutCustomer`（按会话删除，无 cookie 安全空操作）。

#### Scenario: 注册去重
- **WHEN** 同站点已有 `A@x.com`，再注册 `a@x.com`
- **THEN** 抛 `SHOP_CUST_EXISTS`（409）

#### Scenario: 弱密码
- **WHEN** 密码 < 6 位
- **THEN** 抛 `SHOP_CUST_PASSWORD_WEAK`（422）

### Requirement: 我的订单
系统 SHALL 按客户邮箱聚合该站点订单（`Shop::myOrders`，含商品行），未匹配返回空数组。

#### Scenario: 按邮箱聚合
- **WHEN** 客户邮箱下有 1 笔订单
- **THEN** `myOrders` 返回该订单 + 其商品行

### Requirement: 地址簿
系统 SHALL 提供 `shop_addresses` 地址簿（增删改 + 唯一默认地址）；`saveAddress` 设默认时清同客户其他默认；收件人为空拒绝。

#### Scenario: 默认唯一
- **WHEN** 客户有 2 条地址且其中 1 条默认
- **THEN** 设默认操作后仍仅 1 条默认

### Requirement: 前台账户路由
系统 SHALL 提供前台 `/account`（已登录态）/`/account/login`/`/account/register`/`/account/orders`/`/account/addresses`（未登录 303/渲染登录）；登录/注册/登出/地址走 POST 拦截 + cookie 会话鉴权。

#### Scenario: 已登录账户页
- **WHEN** 持有效客户会话 cookie 访问 `/account`
- **THEN** 页面含「我的账户」与客户邮箱

### Requirement: 后台与 MCP
系统 SHALL 提供后台客户列表（`/admin/s/{site}/shop/customers`，只读 + 搜索）与 MCP 工具 `shop_customers_list`/`shop_customer_addresses`/`shop_customer_orders`（`site:read`）。

#### Scenario: MCP 客户订单
- **WHEN** 调 `shop_customer_orders` 传客户邮箱
- **THEN** 返回该客户订单列表
