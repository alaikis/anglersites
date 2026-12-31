# Tasks: shop-multicurrency（S21）

- [x] 1. `Shop::settings` 默认 `market_currencies`/`fx_rates`；新增 `marketCurrencies`/`fxRate`/`convertCents`（主币基准换算，无汇率不换算）
- [x] 2. `Admin::shopSettings` 传 `market_currencies_list`/`fx_rates_arr`；`shopSettingsSave` 持久化 `market_currencies`/`fx_rates`
- [x] 3. `views/pages/shop_settings.php`：市场货币逗号输入 + 按外币逐行汇率输入
- [x] 4. MCP `shop_settings_get`/`set` 暴露/更新 `market_currencies`/`fx_rates`
- [x] 5. 测试：`shop_products_test` 211 passed（+10：marketCurrencies/fxRate/convertCents 三向/报表币/设置页/持久化）；`verify.sh` PASS 156 FAIL 0
- [x] 6. 交付：主清单 S21 改「已交付」，spec 归档
