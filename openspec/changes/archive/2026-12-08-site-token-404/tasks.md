# Tasks: site-token-404

- [x] 修正 `views/pages/settings.php:332` 创建令牌表单 action：`$base}/tokens` → `$base}/settings/tokens`
- [x] 修正 `views/pages/settings.php:320` 吊销令牌表单 action：`$base}/tokens/{id}/revoke` → `$base}/settings/tokens/{id}/revoke`
- [x] `php -l views/pages/settings.php` 通过
- [x] 手工回归：设置页 → API 令牌 tab → 创建令牌 302 回 settings + 新令牌卡片可见；吊销 302 回 settings + 列表移除（路由层断言：正确路径命中，漏段路径仍 404）
- [x] 确认 `/admin/s/{slug}/tokens` 未注册路径仍 404（无路由回退）
- [x] 提交（branch `ai/administrator/site-token-404`，commits `9e1bc2d` 修复 + `d4e9f6f` 变更产物 + `364329b` 状态更新）
