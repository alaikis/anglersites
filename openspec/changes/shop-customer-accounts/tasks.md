# Tasks: shop-customer-accounts（S26）

- [x] 1. 迁移 `migrations/055_shop_customers.sql`：`shop_customers`/`shop_customer_sessions`/`shop_addresses`
- [x] 2. `Shop`：`registerCustomer`/`loginCustomer`/`logoutCustomer`/`currentCustomer`/`publicCustomer`/`myOrders`/`customers` + 地址簿 `addresses/saveAddress/deleteAddress`
- [x] 3. `Shop` 账户视图：`accountLoginHtml/accountRegisterHtml/accountPageHtml/accountOrdersHtml/accountAddressesHtml`
- [x] 4. `public/index.php`：`/account*` GET 路由 + 登录/注册/登出/地址 POST 拦截（cookie 会话鉴权）
- [x] 5. `Admin::shopCustomers` + `views/pages/shop_customers.php` + 导航「客户」+ 路由
- [x] 6. MCP：`shop_customers_list`/`shop_customer_addresses`/`shop_customer_orders`（定义 + dispatch）
- [x] 7. 测试：`tests/customer_account_test.php` 23 passed（注册/登录/去重/弱密码/我的订单/地址簿默认唯一/客户列表/账户页/登出/MCP）；`verify.sh` 纳入，PASS 156 FAIL 0
- [x] 8. 交付：主清单 S26 改「已交付」，spec 归档
