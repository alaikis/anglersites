# Design: shop-customer-accounts（S26 客户账户）

## 决策

### 表（迁移 055_shop_customers.sql）
- `shop_customers`：站点隔离，邮箱（站点内 lower 唯一）+ 密码哈希（复用 `Auth::hashPassword`，argon2id/bcrypt）+ 姓名/手机/状态。
- `shop_customer_sessions`：独立客户会话（cookie `ac_shop_customer`），区别于平台后台 `ac_session`（`sessions` 表）；30 天 TTL，token 存 SHA-256。
- `shop_addresses`：地址簿（收件人/电话/街道/城市/邮编/备注/默认标志；默认地址唯一，设默认清同客户其他默认）。

### 领域（`app/Shop.php`）
- `registerCustomer`（邮箱唯一、密码≥6 位、大小写不敏感去重）、`loginCustomer`（校验 + 签发会话 cookie）、`logoutCustomer`（按 cookie 删会话，无 cookie 安全空操作）、`currentCustomer`（cookie→会话→客户，过期/停用返回 null）。
- `myOrders`（按客户邮箱聚合站点订单 + 商品行）、`customers`（后台列表 + 搜索）、地址簿 `addresses/saveAddress/deleteAddress`。
- 账户 HTML 视图（登录/注册/账户/我的订单/地址簿）内联在 `Shop`，走 `PublicSiteShell::page`。

### 路由（`public/index.php` 站点域）
- GET：`/account`（未登录跳登录态）/`/account/login`/`/account/register`/`/account/orders`/`/account/addresses`。
- POST 拦截：`shop_customer_login/register/logout`、`shop_address_save/delete`（CSRF 不适用——前台无后台 CSRF；按 cookie 会话鉴权，未登录 303 回登录）。
- 后台只读：`/admin/s/{site}/shop/customers`（列表 + 搜索）+ 导航「客户」。

### MCP
- `shop_customers_list`（搜索）、`shop_customer_addresses`（地址簿）、`shop_customer_orders`（我的订单）；`site:read`。

## 非目标
- 不做客户资料自助修改（仅注册时填）；不做邮箱验证/找回密码；客户会话与平台后台会话完全隔离。
