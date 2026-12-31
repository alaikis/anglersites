# Proposal: shop-customer-accounts（S26 客户账户）

## Problem

S8 只交付游客订单查询；无前台客户账户（注册/登录、地址簿、我的订单）。

## Goals

1. 客户表 `shop_customers`（站点隔离，邮箱+密码哈希）+ 独立客户会话 `shop_customer_sessions`（区别于平台后台 `ac_session`）。
2. 前台 `/login` `/register` `/logout` `/account`（注册/登录/登出/账户页）。
3. 「我的订单」：按客户邮箱聚合该站点订单（状态/金额/商品行）。
4. 地址簿 `shop_addresses`（增删改 + 默认地址），下单可拉取。
5. MCP 客户工具 + 后台客户列表（只读）。

## Non-Goals

- 不做客户资料自助修改（本期仅注册/登录/订单/地址）。
- 不做邮箱验证/找回密码（本期仅注册 + 密码）。
- 客户会话与平台后台会话完全隔离。

## Scope

- `migrations/055_shop_customers.sql`：`shop_customers`/`shop_customer_sessions`/`shop_addresses`。
- `app/Shop.php`：客户注册/登录/登出/会话解析、`myOrders`、地址簿 CRUD、`customerFromSession`。
- `app/Controllers/Admin.php` + 视图：后台客户列表（只读）。
- `public/index.php`：前台路由 `/account/*` `/login` `/register`（站点域）+ 后台客户路由。
- `app/Controllers/Mcp.php`：客户/地址 MCP 工具。
- 测试：`tests/customer_account_test.php`。
